<?php

namespace App\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Throwable;
use UnexpectedValueException;

class OpenRouterModels
{
    public function all(): array
    {
        $path = Storage::disk('local')->path('temp/openrouter_models.json');
        $cached = File::exists($path) ? json_decode(File::get($path), true) : null;
        if ($this->valid($cached) && time() - File::lastModified($path) < 86400) {
            return $cached;
        }

        try {
            $catalog = Http::acceptJson()->withHeaders([
                'HTTP-Referer' => config('app.url'),
                'X-Title' => config('app.name'),
            ])->connectTimeout(4)->timeout(12)->get('https://openrouter.ai/api/v1/models')->throw()->json();
            if (! $this->valid($catalog)) {
                throw new UnexpectedValueException('Invalid OpenRouter model catalog.');
            }
        } catch (Throwable $e) {
            if (! $this->valid($cached)) {
                throw $e;
            }
            report($e);

            return $cached;
        }

        File::ensureDirectoryExists(dirname($path));
        File::replace($path, json_encode($catalog, JSON_THROW_ON_ERROR));

        return $catalog;
    }

    private function valid(mixed $catalog): bool
    {
        return is_array($catalog['data'] ?? null) && is_string($catalog['data'][0]['id'] ?? null);
    }

    public function vectorOptions(): array
    {
        try {
            $catalog = $this->all();
        } catch (Throwable $e) {
            report($e);

            return [];
        }

        $families = ['sol' => [], 'astra' => []];
        foreach ($catalog['data'] as $model) {
            $id = $model['id'] ?? '';
            if (is_string($id) && preg_match('~^openai/gpt-(\d+(?:\.\d+)*)-(sol|astra)$~D', $id, $match)) {
                $families[$match[2]][$match[1]] = $id;
            }
        }

        $options = [];
        foreach ($families as $family => $versions) {
            uksort($versions, fn ($a, $b) => version_compare($b, $a));
            foreach ($versions as $version => $id) {
                $options[$id] = 'GPT-'.$version.' '.ucfirst($family);
            }
        }

        return $options;
    }
}
