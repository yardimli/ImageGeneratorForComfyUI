<?php

namespace App\Http\Controllers;

use App\Jobs\SyncLocalStudio;
use App\Models\LocalStudioGeneration as Generation;
use App\Models\LocalStudioProject as Project;
use App\Models\User;
use App\Services\LocalStudioFiles;
use App\Services\LocalStudioHub;
use App\Services\LocalStudioPrompts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class LocalStudioController extends Controller
{
    public function __construct()
    {
        $this->middleware(function ($request, $next) {
            abort_unless(config('local-studio.enabled'), 404);
            $project = $request->route('project');
            if ($project !== null) {
                abort_unless($project instanceof Project && $project->user_id == auth()->id(), 404);
            }

            return $next($request);
        });
    }

    public function index()
    {
        $projects = Project::where('user_id', auth()->id())->latest('updated_at')->latest('id')
            ->withMax(['assets as preview_id' => fn ($q) => $q->where('mime', 'like', 'image/%')], 'id')->get();

        return view('local-studio.index', compact('projects'));
    }

    public function catalog(LocalStudioHub $hub)
    {
        return $hub->catalog();
    }

    public function models(LocalStudioPrompts $service)
    {
        return collect($service->models())
            ->filter(fn ($model) => stripos($model['name'], 'latest') !== false)
            ->values()->all();
    }

    public function prompts(Project $project, Request $request, LocalStudioPrompts $service)
    {
        return $service->generate($project, $request);
    }

    public function create(Request $request)
    {
        return Project::create(['user_id' => auth()->id()] + $request->validate(['name' => 'required|string|max:120']));
    }

    public function show(Project $project)
    {
        return ['project' => $project, 'runs' => $project->generations()->latest('id')->get(),
            'assets' => $project->assets()->latest('id')->get(), 'videoBusy' => $this->videoBusy()];
    }

    public function rename(Project $project, Request $request)
    {
        $project->update($request->validate(['name' => 'required|string|max:120']));

        return $project;
    }

    public function destroy(Project $project)
    {
        DB::transaction(function () use ($project) {
            Project::lockForUpdate()->findOrFail($project->id);
            abort_if($project->generations()->active()->exists(), 409, 'Finish or cancel active jobs first.');
            $project->delete();
        });
        Storage::disk('local')->deleteDirectory($project->folder());

        return response()->noContent();
    }

    public function upload(Project $project, Request $request, LocalStudioFiles $files)
    {
        $file = $request->validate(['image' => 'required|image|mimes:png,jpg,jpeg,webp|max:20480'])['image'];

        return $files->store($project, $file->getRealPath(), 'upload', $file->getClientOriginalName());
    }

    public function usage(Project $project, LocalStudioFiles $files)
    {
        return response()->json($files->usage($project))->header('Cache-Control', 'private, no-store');
    }

    public function thumbnail(Project $project, int $id, LocalStudioFiles $files)
    {
        $asset = $project->assets()->findOrFail($id);

        return response()->file($files->thumbnail($asset), ['Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, max-age=86400', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function file(Project $project, int $id, Request $request)
    {
        $asset = $project->assets()->findOrFail($id);
        $headers = ['Content-Type' => $asset->mime, 'Cache-Control' => 'private', 'X-Content-Type-Options' => 'nosniff'];

        return $request->boolean('download') ? response()->download($asset->file(), $asset->kind === 'video' ? 'studio-'.$id.'.mp4' : basename($asset->path), $headers)
            : response()->file($asset->file(), $headers);
    }

    public function source(Generation $run)
    {
        // The signed route controls expiry even after a prediction finishes or fails.
        abort_unless($run->kind === 'upscaled', 404);
        $asset = $run->project->assets()->findOrFail($run->inputs['source']);

        return response()->file($asset->file(), ['Content-Type' => $asset->mime, 'Cache-Control' => 'private, no-store']);
    }

    public function remove(Project $project, int $id, LocalStudioFiles $files)
    {
        $path = DB::transaction(function () use ($project, $id) {
            Project::lockForUpdate()->findOrFail($project->id);
            $asset = $project->assets()->findOrFail($id);
            foreach ($project->generations()->active()->get() as $run) {
                abort_if(in_array($id, collect($run->inputs)->flatten()->all()), 409, 'An active job uses this image.');
            }
            $asset->delete();

            return $asset->path;
        });
        Storage::disk('local')->delete([$path, $files->thumbnailPath($path), $path.'.thumb-400.png']);

        return response()->noContent();
    }

    public function archive(Project $project)
    {
        $assets = $project->assets()->get();
        abort_if($assets->isEmpty(), 422, 'This project is empty.');
        $path = tempnam(sys_get_temp_dir(), 'studio-');
        $zip = new \ZipArchive;
        abort_unless($zip->open($path, \ZipArchive::OVERWRITE) === true, 500);
        foreach ($assets as $asset) {
            $zip->addFile($asset->file(), $asset->kind === 'video' ? 'video-'.$asset->id.'.mp4' : basename($asset->path));
        }
        $zip->addFromString('history.json', $project->generations()->get()->toJson(JSON_PRETTY_PRINT));
        $zip->close();

        return response()->download($path, 'project-'.$project->id.'.zip')->deleteFileAfterSend();
    }

    private function videoBusy(): bool
    {
        return Generation::active()->where('kind', 'video')->whereHas('project', fn ($q) => $q->where('user_id', auth()->id()))->exists();
    }

    public function generate(Project $project, Request $request, LocalStudioHub $hub)
    {
        $data = $request->validate([
            'request_id' => 'required|uuid', 'engine' => 'required|string|max:100', 'version' => 'required|integer',
            'parameters' => 'required|array', 'seed' => 'nullable|integer|min:0|max:9007199254740988',
            'prompts' => 'required|array|min:1|max:4', 'prompts.*' => 'required|string|max:10000',
            'references' => 'present|array|max:9', 'references.*' => 'required|integer|min:1|distinct',
            'first' => 'nullable|integer|min:1', 'last' => 'nullable|integer|min:1',
        ]);
        $hub->catalog();

        return DB::transaction(function () use ($project, $data, $hub) {
            User::lockForUpdate()->findOrFail(auth()->id());
            Project::lockForUpdate()->findOrFail($project->id);
            $existing = $project->batches()->where('request_id', $data['request_id'])->first();
            if ($existing) {
                return $existing;
            }
            abort_if(\App\Models\LocalStudioBatch::where('request_id', $data['request_id'])->exists(), 409, 'Request already used.');
            $fields = $hub->validate($project, $data);
            abort_if($fields['kind'] === 'video' && $this->videoBusy(), 409, 'Only one video can be active at a time.');
            $batch = $project->batches()->create(['request_id' => $data['request_id']]);
            foreach (array_values($data['prompts']) as $i => $prompt) {
                $this->queue($project, $batch->id, $fields + ['prompt' => $prompt,
                    'seed' => isset($data['seed']) ? (int) $data['seed'] + $i : random_int(1, 9007199254740988)]);
            }

            return $batch;
        });
    }

    private function queue(Project $project, int $batch, array $fields): Generation
    {
        $run = $project->generations()->create($fields + ['batch_id' => $batch, 'status' => 'queued', 'request_id' => (string) Str::uuid()]);
        $project->touch();
        SyncLocalStudio::dispatch($run->id);

        return $run;
    }

    public function upscale(Project $project, int $id)
    {
        return DB::transaction(function () use ($project, $id) {
            Project::lockForUpdate()->findOrFail($project->id);
            $asset = $project->assets()->where('mime', 'like', 'image/%')->where('kind', 'image')->findOrFail($id);
            abort_if($project->generations()->active()->where('kind', 'upscaled')->get()->contains(fn ($r) => $r->inputs['source'] == $id), 409, 'Already upscaling.');
            $batch = $project->batches()->create(['request_id' => (string) Str::uuid()]);

            return $this->queue($project, $batch->id, ['kind' => 'upscaled', 'engine' => 'Replicate', 'version' => 1,
                'inputs' => ['source' => $asset->id], 'parameters' => [], 'seed' => 0, 'prompt' => 'Upscale '.$asset->name]);
        });
    }

    public function action(Project $project, int $id, string $action)
    {
        return DB::transaction(function () use ($project, $id, $action) {
            User::lockForUpdate()->findOrFail(auth()->id());
            Project::lockForUpdate()->findOrFail($project->id);
            $run = $project->generations()->lockForUpdate()->findOrFail($id);
            if ($action === 'retry') {
                abort_unless(in_array($run->status, ['failed', 'cancelled']) && $run->kind !== 'upscaled', 409);
                abort_if($run->kind === 'video' && $this->videoBusy(), 409, 'A video is already active.');
                $ids = collect($run->inputs)->flatten()->filter()->unique();
                abort_if($project->assets()->whereIn('id', $ids)->count() !== $ids->count(), 422, 'Replace deleted references before retrying.');

                return $this->queue($project, $run->batch_id, $run->only(['kind', 'engine', 'version', 'prompt', 'parameters', 'inputs', 'seed']));
            }
            abort_if(in_array($run->status, Generation::FINISHED), 409);
            if ($action === 'cancel') {
                abort_if($run->kind === 'upscaled', 409);
                $run->update(['cancel_requested' => true]);
            } else {
                abort_unless($run->status === 'paused', 409);
            }
            if ($run->status === 'paused') {
                $run->update(['status' => 'forwarding', 'error' => null]);
                SyncLocalStudio::dispatch($run->id);
            }

            return $run;
        });
    }
}
