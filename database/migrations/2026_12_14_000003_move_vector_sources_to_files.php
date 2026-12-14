<?php

use App\Models\VectorProject;
use App\Services\VectorFiles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('vector_runs')->whereIn('status', ['running', 'queued', 'review'])->exists()) {
            throw new RuntimeException('Finish outstanding Vector jobs and reviews before migrating.');
        }
        if (! Schema::hasColumn('vector_runs', 'pending_file')) {
            Schema::table('vector_runs', fn (Blueprint $t) => $t->json('pending_file')->nullable());
        }

        $storage = app(VectorFiles::class);
        foreach (VectorProject::lazyById() as $project) {
            foreach ($project->runs()->orderBy('id')->get() as $run) {
                $images = $run->images ?? [];
                foreach ($images as $i => $old) {
                    if (dirname($old['key']) === $project->folder()) {
                        continue;
                    }
                    $new = $storage->reference($project, $storage->read($old));
                    $this->verify($storage, [$new]);
                    $images[$i] = $new;
                    DB::table('vector_runs')->where('id', $run->id)->update(['images' => json_encode($images, JSON_THROW_ON_ERROR)]);
                    $this->retire($project, [$old]);
                }
                foreach ($run->versions()->orderBy('id')->cursor() as $version) {
                    $old = $version->files;
                    if (isset($old['scene'],$old['py'])) {
                        $this->verify($storage, $old);

                        continue;
                    }
                    $contents = array_map(fn ($file) => $storage->read($file), $old);
                    $contents['scene'] = $version->getRawOriginal('scene');
                    $contents['py'] = $version->getRawOriginal('program') ?? '';
                    $new = $storage->saveVersion($project, $contents);
                    $this->verify($storage, $new);
                    DB::table('vector_versions')->where('id', $version->id)->update(['files' => json_encode($new, JSON_THROW_ON_ERROR)]);
                    $this->retire($project, $old);
                }
            }
        }

        if (Schema::hasColumn('vector_versions', 'scene')) {
            Schema::table('vector_versions', fn (Blueprint $t) => $t->dropColumn(['scene', 'program']));
        }
        if (Schema::hasColumn('vector_runs', 'pending_program')) {
            Schema::table('vector_runs', fn (Blueprint $t) => $t->dropColumn('pending_program'));
        }
    }

    private function verify(VectorFiles $storage, array $files): void
    {
        foreach ($files as $file) {
            if (! $file['cloud'] || hash('sha256', Storage::disk('local')->get($file['key']) ?? '') !== $file['sha']) {
                throw new RuntimeException('Vector copy incomplete. Original data retained.');
            }
            $storage->read($file, true);
        }
    }

    private function retire(VectorProject $project, array $files): void
    {
        foreach ($files as $file) {
            $key = $file['key'];
            if (! preg_match('~^'.preg_quote($project->folder(), '~').'/[0-9]+/[A-Za-z0-9._-]+$~D', $key)) {
                continue;
            }
            foreach (['local', 's3'] as $disk) {
                $store = Storage::disk($disk);
                $bytes = $store->get($key);
                if (is_string($bytes) && hash_equals($file['sha'], hash('sha256', $bytes))) {
                    $store->delete($key);
                }
            }
        }
    }

    public function down(): void
    {
        throw new RuntimeException('File-backed Vector versions require the updated application. Restore a matching backup for downgrade.');
    }
};
