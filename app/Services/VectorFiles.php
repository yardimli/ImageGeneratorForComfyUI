<?php

namespace App\Services;

use App\Models\VectorProject;
use App\Models\VectorRun;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class VectorFiles
{
    public function stem(VectorProject $project): string
    {
        $slug = trim(substr(\Illuminate\Support\Str::slug($project->name), 0, 72), '-');
        if ($slug === '' || preg_match('/^(con|prn|aux|nul|com[1-9]|lpt[1-9])$/i', $slug)) {
            return 'vector-'.$project->id;
        }

        return $slug;
    }

    // One stem for every format. Include cloud-only versions after local cleanup.
    private function nextStem(VectorProject $project, string $suffix = ''): string
    {
        $base = $this->stem($project).$suffix;
        $used = [];
        $keys = Storage::disk('local')->files($project->folder());
        try {
            $keys = array_merge($keys, Storage::disk('s3')->files($project->folder()));
        } catch (Throwable $e) {
            report($e);
        }
        foreach ($project->versions()->select('vector_versions.files')->cursor() as $version) {
            $keys[] = $version->files['svg']['key'];
        }
        foreach ($project->runs()->select('images')->cursor() as $run) {
            foreach ($run->images ?? [] as $image) {
                $keys[] = $image['key'];
            }
        }
        foreach ($keys as $key) {
            $used[strtolower(explode('.', basename($key), 2)[0])] = true;
        }
        $name = $base;
        for ($n = 1; isset($used[$name]); $n++) {
            $name = $base.'-'.$n;
        }

        return $name;
    }

    public function saveVersion(VectorProject $project, array $contents): array
    {
        $stem = $this->nextStem($project);
        $files = [];
        foreach (['svg' => 'svg', 'eps' => 'eps', 'png' => 'png', 'proof' => 'eps.svg', 'py' => 'py', 'scene' => 'scene.json'] as $type => $extension) {
            $files[$type] = $this->save($project, "$stem.$extension", $contents[$type]);
        }

        return $files;
    }

    public function reference(VectorProject $project, string $jpeg): array
    {
        return $this->save($project, $this->nextStem($project, '-reference').'.jpg', $jpeg);
    }

    // Debug traces can contain full prompts, base64 images and unapproved code.
    // Keep these off S3, out of the downloads and outside the public disk.
    public function logCall(VectorRun $run, string $kind, array $data): void
    {
        try {
            $project = $run->project;
            $name = $this->stem($project)."-run-{$run->id}-call-{$run->calls}.$kind.json";
            $path = $project->folder().'/llm/'.$name;
            $options = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;
            $json = json_encode([
                'timestamp_utc' => now('UTC')->toISOString(),
                'project_id' => $project->id,
                'run_id' => $run->id,
                'call' => $run->calls,
                'budget' => $run->budget,
                'base_version_id' => $run->base_id,
            ] + $data, $options | JSON_PRETTY_PRINT);
            // An upstream error may echo the configured token. Never log HTTP headers.
            $token = (string) config('services.openrouter.key');
            if ($token !== '') {
                $json = str_replace(substr(json_encode($token, $options), 1, -1), '[REDACTED]', $json);
            }
            if (! Storage::disk('local')->put($path, $json."\n", 'private')) {
                throw new RuntimeException('Cannot write LLM trace');
            }
        } catch (Throwable $error) {
            // Losing a trace must not trigger another paid call or discard a response.
            logger()->warning('Vector LLM log write failed', [
                'run' => $run->id, 'call' => $run->calls, 'kind' => $kind, 'error' => get_class($error),
            ]);
        }
    }

    public function draft(VectorRun $run, string $code): array
    {
        $key = $run->project->folder().'/review/'.$this->stem($run->project)."-{$run->id}-{$run->calls}.py";
        if (! Storage::disk('local')->put($key, $code)) {
            throw new RuntimeException('Cannot save script for review.');
        }

        return ['key' => $key, 'sha' => hash('sha256', $code)];
    }

    public function discardDraft(VectorRun $run, array $file): void
    {
        if (str_starts_with($file['key'], $run->project->folder().'/review/')) {
            Storage::disk('local')->delete($file['key']);
        }
    }

    private function save(VectorProject $project, string $name, string $bytes): array
    {
        $key = $project->folder().'/'.$name;
        if (! Storage::disk('local')->put($key, $bytes)) {
            throw new RuntimeException('Unable to save local vector file.');
        }

        return ['key' => $key, 'sha' => hash('sha256', $bytes), 'cloud' => $this->upload($key, $bytes)];
    }

    private function upload(string $key, string $bytes): bool
    {
        try {
            return Storage::disk('s3')->put($key, $bytes, ['ContentType' => match (pathinfo($key, PATHINFO_EXTENSION)) {
                'png' => 'image/png', 'svg' => 'image/svg+xml', 'eps' => 'application/postscript', 'json' => 'application/json', 'py' => 'text/plain', default => 'image/jpeg',
            }]);
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    public function read(array $file, bool $remoteOnly = false): string
    {
        foreach ($remoteOnly ? ['s3'] : (isset($file['cloud']) ? ['local', 's3'] : ['local']) as $disk) {
            $bytes = Storage::disk($disk)->get($file['key']);
            if (is_string($bytes) && hash_equals($file['sha'], hash('sha256', $bytes))) {
                return $bytes;
            }
        }
        throw new RuntimeException('File missing or checksum mismatch.');
    }

    public function sync(VectorProject $project, bool $clean): void
    {
        $keys = [];
        foreach (['images' => $project->runs(), 'files' => $project->versions()] as $column => $query) {
            foreach ($query->cursor() as $record) {
                $files = $record->$column ?? [];
                foreach ($files as &$file) {
                    if (! str_starts_with($file['key'], $project->folder().'/')) {
                        throw new RuntimeException('Invalid project file.');
                    }
                    if (! $file['cloud'] || (! $clean && Storage::disk('local')->exists($file['key']))) {
                        $file['cloud'] = $this->upload($file['key'], $this->read($file));
                    }
                    if (! $file['cloud']) {
                        throw new RuntimeException('Backup failed.');
                    }
                    if ($clean) {
                        $this->read($file, true);
                        $keys[] = $file['key'];
                    }
                }
                unset($file);
                if ($files && $files !== $record->$column) {
                    $record->update([$column => $files]);
                }
            }
        }
        if ($clean) {
            foreach (Storage::disk('local')->files($project->folder().'/llm') as $path) {
                if (preg_match('/-run-\d+-call-\d+\.(request|response)\.json$/D', basename($path))) {
                    $keys[] = $path;
                }
            }
        }
        if ($clean) {
            foreach ($project->runs()->where('status', 'failed')->whereNotNull('pending_file')->get() as $failed) {
                $this->discardDraft($failed, $failed->pending_file);
                $failed->update(['pending_file' => null]);
            }
        }
        if ($clean && $keys && ! Storage::disk('local')->delete(array_unique($keys))) {
            throw new RuntimeException('Local cleanup incomplete.');
        }
    }

    public function thumbnail(string $bytes): string
    {
        $image = imagecreatefromstring($bytes);
        if (! $image) {
            throw new RuntimeException('Invalid image.');
        }
        $scale = min(1, 1536 / max(imagesx($image), imagesy($image)));
        $small = imagecreatetruecolor(max(1, round(imagesx($image) * $scale)), max(1, round(imagesy($image) * $scale)));
        imagefill($small, 0, 0, 0xFFFFFF);
        imagecopyresampled($small, $image, 0, 0, 0, 0, imagesx($small), imagesy($small), imagesx($image), imagesy($image));
        ob_start();
        imagejpeg($small, null, 91);

        return ob_get_clean();
    }
}
