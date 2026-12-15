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
        if ($kind === 'video') {
            $this->directory($project);
            $path = $project->folder().'/'.Str::uuid().'.mp4';
            $handle = fopen($source, 'rb');
            try {
                throw_unless(Storage::disk('local')->put($path, $handle), new \RuntimeException('Cannot store project file.'));
            } finally {
                fclose($handle);
            }
        } else {
            $stem = $this->imageStem($project, $run, $name, $info[0], $info[1]);
            $path = $this->writeImage($project, $source, $stem, $ext);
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

    private function imageStem(LocalStudioProject $project, ?LocalStudioGeneration $run, string $name, int $w, int $h): string
    {
        $prefix = substr(Str::slug($project->name), 0, 65) ?: 'project-'.$project->id;
        $params = $run?->parameters ?? [];
        $model = $run?->engine ?? 'upload-'.pathinfo($name, PATHINFO_FILENAME);
        if ($run?->kind === 'upscaled') {
            $source = $project->assets()->find($run->inputs['source'] ?? null);
            $original = $source?->generation_id ? $project->generations()->find($source->generation_id) : null;
            $model = ($original?->engine ?? 'image').'-upscaled';
            $params = $original?->parameters ?? [];
            unset($params['resolution']);
        }
        $model = str_replace(['ideogram_', 'minimax_h3_image_'], ['ideogram-4-6-', 'minimax-h3-'], $model);
        $model = substr(Str::slug(str_replace('_', '-', $model)), 0, 45) ?: 'image';
        $size = strtolower(str_replace(' ', '', $params['resolution'] ?? (max($w, $h).'px')));
        $ratio = $params['aspect_ratio'] ?? 'Source';
        if ($ratio === 'Source') {
            $a = $w;
            $b = $h;
            while ($b) {
                [$a,$b] = [$b, $a % $b];
            }
            $ratio = ($w / $a).'x'.($h / $a);
        }
        $suffix = preg_replace('/[^a-z0-9.x-]/', '', $size.'-'.str_replace(':', 'x', $ratio));

        return $prefix.'-'.$model.'-'.$suffix;
    }

    private function directory(LocalStudioProject $project): string
    {
        $root = Storage::disk('local')->path('local-studio');
        $dir = Storage::disk('local')->path($project->folder());
        // Inherit the shared storage group for both the queue and PHP-FPM.
        foreach ([$root, $dir] as $path) {
            if (is_dir($path)) {
                continue;
            }
            if (@mkdir($path, 02770)) {
                if (PHP_OS_FAMILY !== 'Windows') {
                    chmod($path, 02770);
                }
            } elseif (! is_dir($path)) {
                throw new \RuntimeException('Cannot create Local Studio directory.');
            }
        }

        return $dir;
    }

    private function writeImage(LocalStudioProject $project, string $source, string $stem, string $ext): string
    {
        $dir = $this->directory($project);
        for ($i = 0; ; $i++) {
            $file = $stem.($i ? '-'.$i : '').'.'.$ext;
            $dest = $dir.'/'.$file;
            // Exclusive creation prevents two workers in the same batch from overwriting each other.
            $out = @fopen($dest, 'xb');
            if ($out) {
                break;
            }
            clearstatcache(true, $dest);
            if (! file_exists($dest)) {
                throw new \RuntimeException('Cannot write Local Studio image.');
            }
        }
        try {
            try {
                $in = fopen($source, 'rb');
                try {
                    if (stream_copy_to_stream($in, $out) !== filesize($source) || ! fflush($out)) {
                        throw new \RuntimeException('Incomplete image write.');
                    }
                } finally {
                    fclose($in);
                }
            } finally {
                fclose($out);
            }
            if (PHP_OS_FAMILY !== 'Windows') {
                chmod($dest, 0660);
            }
        } catch (\Throwable $error) {
            @unlink($dest);
            throw $error;
        }

        return $project->folder().'/'.$file;
    }

    public function renameLegacy(LocalStudioAsset $asset): bool
    {
        if (! Str::isUuid(pathinfo($asset->path, PATHINFO_FILENAME)) || ! str_starts_with($asset->mime, 'image/')) {
            return false;
        }
        $project = LocalStudioProject::findOrFail($asset->project_id);
        $run = $asset->generation_id ? $project->generations()->find($asset->generation_id) : null;
        $stem = $this->imageStem($project, $run, $asset->name, $asset->width, $asset->height);
        $path = $this->writeImage($project, $asset->file(), $stem, pathinfo($asset->path, PATHINFO_EXTENSION));
        $updated = LocalStudioAsset::whereKey($asset->id)->where('path', $asset->path)->update(['path' => $path]);
        if (! $updated) {
            Storage::disk('local')->delete($path);

            return false;
        }
        Storage::disk('local')->delete([$asset->path, $this->thumbnailPath($asset->path), $asset->path.'.thumb-400.png']);

        return true;
    }

    public function thumbnailPath(string $path): string
    {
        return $path.'.thumb-400.jpg';
    }

    public function thumbnail(LocalStudioAsset $asset): string
    {
        abort_unless(str_starts_with($asset->mime, 'image/'), 404);
        $target = Storage::disk('local')->path($this->thumbnailPath($asset->path));
        if (is_readable($target)) {
            return $target;
        }
        $source = $asset->file();
        abort_unless(is_readable($source), 404);
        $height = max(1, (int) round(400 * $asset->height / $asset->width));
        abort_if($height > 16000, 422, 'Image is too tall for a preview.');
        $original = match ($asset->mime) {
            'image/png' => imagecreatefrompng($source),
            'image/webp' => imagecreatefromwebp($source),
            'image/jpeg' => imagecreatefromjpeg($source),
            default => false,
        };
        abort_unless($original, 422);
        $thumb = imagecreatetruecolor(400, $height);
        // Flatten transparency onto white for JPEG previews.
        imagefill($thumb, 0, 0, imagecolorallocate($thumb, 255, 255, 255));
        imagecopyresampled($thumb, $original, 0, 0, 0, 0, 400, $height, imagesx($original), imagesy($original));
        unset($original);
        // Publish only a complete thumbnail, including when several tabs request it together.
        $temp = tempnam(dirname($target), '.thumb-');
        try {
            if (! imagejpeg($thumb, $temp, 85) || ! filesize($temp)) {
                throw new \RuntimeException('Cannot encode thumbnail.');
            }
            if (PHP_OS_FAMILY !== 'Windows') {
                chmod($temp, 0660);
            }
            if (! @rename($temp, $target) && ! is_readable($target)) {
                throw new \RuntimeException('Cannot publish thumbnail.');
            }
        } finally {
            if (is_file($temp)) {
                @unlink($temp);
            }
        }

        Storage::disk('local')->delete($asset->path.'.thumb-400.png');

        return $target;
    }

    public function usage(LocalStudioProject $project): array
    {
        $disk = Storage::disk('local');
        $dir = $disk->path($project->folder());
        $bytes = 0;
        if (is_dir($dir) && is_readable($dir)) {
            foreach (new \FilesystemIterator($dir) as $entry) {
                if ($entry->isFile() && ! $entry->isLink() && ! str_starts_with($entry->getFilename(), '.')) {
                    $bytes += $entry->getSize();
                }
            }
        }
        $free = @disk_free_space(is_dir($dir) ? $dir : $disk->path(''));

        return ['project_bytes' => $bytes, 'free_bytes' => $free === false ? null : $free];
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
