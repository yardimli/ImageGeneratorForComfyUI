<?php

namespace App\Http\Controllers;

use App\Models\VectorProject;
use App\Models\VectorRun;
use App\Services\OpenRouterModels;
use App\Services\VectorEngine;
use App\Services\VectorFiles;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Throwable;

class VectorController extends Controller
{
    public function __construct(private VectorFiles $files, private OpenRouterModels $models)
    {
        $this->middleware(function ($request, $next) {
            $project = $request->route('project');
            if ($project) {
                abort_unless($project instanceof VectorProject && $project->user_id == auth()->id(), 404);
            }

            return $next($request);
        });
    }

    public function index()
    {
        $projects = VectorProject::where('user_id', auth()->id())->latest('updated_at')->latest('id')->get(['id', 'name']);
        $recent = $projects->take(8);
        $recent->loadMax('versions as preview_id', 'vector_versions.id');

        $models = $this->models->vectorOptions();

        return view('vector.index', compact('projects', 'recent', 'models'));
    }

    public function create(Request $r)
    {
        $data = $r->validate(['name' => 'required|string|max:120']);

        return VectorProject::create($data + ['user_id' => auth()->id()]);
    }

    public function show(VectorProject $project)
    {
        $runs = $project->runs()->orderBy('id')->with('versions:id,run_id,step,files')->get();
        $cloud = true;
        $costs = [];
        foreach ($runs as $run) {
            if ($run->status === 'review') {
                $run->review = ['code' => $this->files->read($run->pending_file), 'digest' => $run->reviewDigest()];
            }
            $run->can_repair = $run->canRepair() && Storage::disk('local')->exists($run->pending_file['key']);
            $run->call_tokens = $run->callTokens();
            $run->call_costs = $run->callCosts();
            $run->cost = VectorRun::summarizeCosts($run->call_costs);
            array_push($costs, ...$run->call_costs);
            foreach ($run->images ?? [] as $item) {
                $cloud = $cloud && $item['cloud'];
            }
            foreach ($run->versions as $version) {
                foreach ($version->files as $item) {
                    $cloud = $cloud && $item['cloud'];
                }
                $version->makeHidden('files');
            }
            $run->images = count($run->images ?? []);
        }

        return ['project' => $project, 'cost' => VectorRun::summarizeCosts($costs), 'runs' => $runs, 'cloud' => $cloud,
            'local' => count(Storage::disk('local')->allFiles($project->folder())) > 0];
    }

    private function locked(VectorProject $project, callable $fn)
    {
        return DB::transaction(function () use ($project, $fn) {
            VectorProject::lockForUpdate()->findOrFail($project->id);
            abort_if($project->busy(), 409, 'This project already has a generation in progress.');

            return $fn();
        });
    }

    public function review(VectorProject $project, $run, Request $r)
    {
        $data = $r->validate(['decision' => 'required|in:approve,reject', 'digest' => 'required|string|size:64']);
        $approve = $data['decision'] === 'approve';
        abort_if($approve && ! VectorRun::canRunAs(auth()->id()), 403, 'Native Python execution is disabled for this account.');

        return DB::transaction(function () use ($project, $run, $data, $approve) {
            $record = $project->runs()->lockForUpdate()->findOrFail($run);
            abort_unless($record->status === 'review' && $record->pending_file !== null &&
                hash_equals($record->reviewDigest(), $data['digest']), 409, 'This script is no longer awaiting approval.');
            if (! $approve) {
                $draft = $record->pending_file;
                DB::afterCommit(fn () => $this->files->discardDraft($record, $draft));
            }
            $record->update($approve
                ? ['status' => 'queued', 'approved_digest' => $data['digest']]
                : ['status' => 'rejected', 'pending_file' => null, 'approved_digest' => null]);

            return ['status' => $record->status];
        });
    }

    public function repair(VectorProject $project, $run, Request $r)
    {
        abort_unless(VectorRun::canRunAs(auth()->id()), 403, 'Native Python execution is disabled for this account.');
        $settings = $r->validate([
            'model' => ['required', Rule::in(array_keys($this->models->vectorOptions()))],
            'effort' => 'required|in:low,medium',
        ]);
        $id = $this->locked($project, function () use ($project, $run, $settings) {
            $source = $project->runs()->findOrFail($run);
            abort_unless($source->canRepair(), 409, 'This attempt has no failed script available.');
            try {
                $this->files->read($source->pending_file);
            } catch (Throwable $e) {
                abort(409, 'The failed script is missing or has changed. Reuse the prompt instead.');
            }
            $repair = $project->runs()->create($settings + [
                'repair_of' => $source->id, 'base_id' => $source->base_id,
                'prompt' => $source->prompt, 'images' => $source->images,
                'status' => 'queued', 'budget' => 1,
            ]);
            $project->touch();

            return $repair->id;
        });

        return response()->json(['id' => $id], 202);
    }

    public function generate(VectorProject $project, Request $r)
    {
        abort_unless(VectorRun::canRunAs(auth()->id()), 403, 'Native Python execution is disabled for this account.');
        $input = $r->validate([
            'prompt' => 'required|string|max:6000', 'model' => ['required', Rule::in(array_keys($this->models->vectorOptions()))],
            'effort' => 'required|in:low,medium', 'budget' => 'sometimes|integer|in:1',
            'images' => 'sometimes|array|max:4', 'images.*' => 'required|file|mimes:jpeg,jpg,png,webp|max:8192|dimensions:max_width=4096,max_height=4096',
            'base_id' => 'nullable|integer|min:1',
        ]);
        unset($input['images']);
        $id = $this->locked($project, function () use ($project, $input, $r) {
            if (isset($input['base_id'])) {
                $project->versions()->findOrFail($input['base_id']);
            }
            $run = $project->runs()->create($input + ['status' => 'queued', 'budget' => 1]);
            $images = $run->previousFailure()?->images ?? [];
            foreach (array_values($r->file('images', [])) as $image) {
                $images[] = $this->files->reference($project, $this->files->thumbnail($image->get()));
            }
            $run->update(['images' => array_slice($images, -6)]);
            $project->touch();

            return $run->id;
        });

        return response()->json(['id' => $id], 202);
    }

    public function edit(VectorProject $project, Request $r, VectorEngine $engine)
    {
        $r->validate(['base_id' => 'nullable|integer|min:1', 'scene' => 'required|array:width,height,layers', 'scene.layers' => 'required|array|max:1000',
            'scene.width' => 'required|integer|between:32,4096', 'scene.height' => 'required|integer|between:32,4096']);
        abort_if(strlen(json_encode($r->scene)) > 3 * 1024 * 1024, 422, 'Editable scene exceeds 3 MiB.');
        try {
            $result = $engine->render($r->scene);
        } catch (\InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }

        return $this->locked($project, function () use ($project, $r, $engine, $result) {
            if ($r->filled('base_id')) {
                $project->versions()->findOrFail($r->base_id);
            }
            $run = $project->runs()->create(['base_id' => $r->base_id, 'model' => 'manual', 'effort' => 'none',
                'calls' => 0, 'budget' => 0, 'status' => 'complete', 'prompt' => 'Manual edit']);

            return ['id' => $engine->publish($run, $result)->id];
        });
    }

    public function version(VectorProject $project, $version)
    {
        $record = $project->versions()->findOrFail($version);

        return ['id' => $record->id, 'scene' => json_decode($this->files->read($record->files['scene']), true, 512, JSON_THROW_ON_ERROR)];
    }

    public function file(VectorProject $project, $version, $type)
    {
        $record = $project->versions()->findOrFail($version);
        $files = $record->files;
        abort_unless(isset($files[$type]), 404);
        $mime = match ($type) {
            'svg','proof' => 'image/svg+xml','png' => 'image/png','eps' => 'application/postscript','py' => 'text/plain; charset=utf-8','scene' => 'application/json',
        };
        $mode = request()->boolean('download') || in_array($type, ['eps', 'py', 'scene'], true) ? 'attachment' : 'inline';
        $filename = basename($files[$type]['key']);

        return response($this->files->read($files[$type]), 200, [
            'Content-Type' => $mime, 'Content-Disposition' => "$mode; filename=\"$filename\"",
            'Content-Security-Policy' => "default-src 'none'; sandbox", 'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function image(VectorProject $project, $run, $number)
    {
        $images = $project->runs()->findOrFail($run)->images;
        abort_unless(isset($images[$number]), 404);

        return response($this->files->read($images[$number]), 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private']);
    }

    public function archive(VectorProject $project)
    {
        abort_if(! $project->versions()->exists(), 404);
        $path = tempnam(sys_get_temp_dir(), 'vec');
        try {
            $zip = new \ZipArchive;
            if ($zip->open($path, \ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('Cannot create archive');
            }
            foreach ($project->versions()->select('vector_versions.id', 'vector_versions.files')->cursor() as $version) {
                foreach (['svg', 'eps', 'png', 'py', 'scene'] as $ext) {
                    $zip->addFromString(basename($version->files[$ext]['key']), $this->files->read($version->files[$ext]));
                }
            }
            $zip->close();

            return response()->download($path, $this->files->stem($project).'.zip')->deleteFileAfterSend();
        } catch (Throwable $e) {
            if (is_file($path)) {
                unlink($path);
            }
            throw $e;
        }
    }

    public function sync(VectorProject $project)
    {
        return $this->backup($project, false);
    }

    public function clean(VectorProject $project)
    {
        return $this->backup($project, true);
    }

    private function backup(VectorProject $project, bool $clean)
    {
        try {
            $this->locked($project, fn () => $this->files->sync($project, $clean));
        } catch (\RuntimeException $e) {
            if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpException) {
                throw $e;
            }
            report($e);
            abort(503, 'Could not verify the S3 backup. Check storage settings and retry.');
        }

        return ['ok' => true];
    }
}
