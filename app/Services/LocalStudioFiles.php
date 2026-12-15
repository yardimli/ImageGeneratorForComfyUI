<?php

namespace App\Services;

use App\Models\LocalStudioAsset;
use App\Models\LocalStudioGeneration;
use App\Models\LocalStudioProject;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class LocalStudioFiles
{
    public function store(LocalStudioProject $project, string $source, string $kind, string $name, ?LocalStudioGeneration $run = null): LocalStudioAsset
    {
        $info = [];
        if ($kind === 'video') {
            abort_unless(substr(file_get_contents($source, false, null, 0, 12), 4, 4) === 'ftyp', 422, 'Invalid MP4.');
            $mime = 'video/mp4';
        } else {
            $info = @getimagesize($source);
            $mime = $info['mime'] ?? '';
            abort_unless(in_array($mime, ['image/png', 'image/jpeg', 'image/webp']) && $info[0] * $info[1] <= 64000000, 422, 'Invalid or oversized image.');
        }
        $ext = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', 'video/mp4' => 'mp4'][$mime];
        $path = $project->folder().'/'.Str::uuid().'.'.$ext;
        $handle = fopen($source, 'rb');
        try {
            throw_unless(Storage::disk('local')->put($path, $handle), new \RuntimeException('Cannot store project file.'));
        } finally {
            fclose($handle);
        }
        try {
            return DB::transaction(function () use ($run, $project, $path, $kind, $name, $info, $mime) {
                if ($run) {
                    $current = $project->generations()->lockForUpdate()->findOrFail($run->id);
                    abort_if(in_array($current->status, LocalStudioGeneration::FINISHED), 409);
                    $current->update(['status' => 'completed', 'progress' => 100, 'position' => null, 'error' => null]);
                }
                $asset = $project->assets()->create(['kind' => $kind, 'name' => mb_substr($name, 0, 160), 'path' => $path,
                    'generation_id' => $run?->id, 'width' => $info[0] ?? null, 'height' => $info[1] ?? null, 'mime' => $mime]);
                $project->touch();

                return $asset;
            });
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($path);
            throw $e;
        }
    }

    public function reference(LocalStudioAsset $asset, int $mp, int $edge = 2048)
    {
        $ratio = min(1, $edge / max($asset->width, $asset->height), sqrt($mp * 1048576 / ($asset->width * $asset->height)));
        if ($ratio === 1 && filesize($asset->file()) <= 20 * 1048576) {
            return fopen($asset->file(), 'rb');
        }
        $source = imagecreatefromstring(file_get_contents($asset->file()));
        $target = imagescale($source, max(1, (int) ($asset->width * $ratio)), max(1, (int) ($asset->height * $ratio)), IMG_BICUBIC);
        imagesavealpha($target, true);
        $stream = fopen('php://temp', 'w+b');
        imagepng($target, $stream);
        rewind($stream);

        return $stream;
    }

    public function download(LocalStudioGeneration $run, string $url, ?string $hash): void
    {
        $max = ($run->kind === 'video' ? 512 : 96) * 1048576;
        $temp = tempnam(sys_get_temp_dir(), 'local-studio-');
        try {
            $response = Http::withoutRedirecting()->connectTimeout(10)->timeout(135)
                ->withOptions(['sink' => $temp, 'progress' => static function ($total, $bytes) use ($max) {
                    if (max($total, $bytes) > $max) {
                        throw new \RuntimeException('Result too large.');
                    }
                }])->get($url);
            throw_unless($response->ok() && filesize($temp) <= $max && (! $hash || hash_equals($hash, hash_file('sha256', $temp))),
                new \RuntimeException('Result verification failed.'));
            $this->store($run->project, $temp, $run->kind, $run->engine.' '.$run->id, $run);
        } finally {
            @unlink($temp);
        }
    }
}
