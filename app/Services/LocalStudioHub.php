<?php

namespace App\Services;

use App\Models\LocalStudioProject;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class LocalStudioHub
{
    public function client()
    {
        $base = rtrim(config('local-studio.hub'), '/');
        abort_unless(str_starts_with($base, 'https://') && config('local-studio.token'), 503, 'Configure Local Studio relay access.');

        return Http::baseUrl($base.'/api/video')->withToken(config('local-studio.token'))
            ->withoutRedirecting()->acceptJson()->connectTimeout(10)->timeout(80);
    }

    public function catalog(): array
    {
        return Cache::remember('local-studio.catalog.'.sha1(config('local-studio.hub')), 300, function () {
            $catalog = $this->client()->timeout(12)->get('relay/catalog')->throw()->json();
            abort_unless(isset($catalog['models'],$catalog['ratios'],$catalog['videos']), 502, 'Invalid generation catalog.');

            return $catalog;
        });
    }

    public function validate(LocalStudioProject $project, array $data): array
    {
        $catalog = $this->catalog();
        $id = $data['engine'];
        $image = $catalog['models'][$id] ?? null;
        $engine = $image ?? $catalog['videos'][$id] ?? null;
        abort_unless($engine && $engine['version'] === (int) $data['version'], 422, 'Model changed. Reload Local Studio.');
        $count = count($data['references']);
        if ($image) {
            abort_if(isset($data['first']) || isset($data['last']), 422);
            abort_unless($image['edit'] ? $count >= 1 && $count <= 4 : ! $count, 422, 'Select 1–4 references for edits and none for text to image.');
            $rules = [
                'resolution' => ['required', Rule::in($image['resolutions'])],
                'aspect_ratio' => ['required', Rule::in(array_merge($catalog['ratios'], $image['edit'] ? ['Source'] : []))],
                'enhancer' => 'required|in:on,off',
            ];
        } else {
            abort_unless(isset($data['first']) && count($data['prompts']) === 1, 422, 'Select a first frame and enter one video prompt.');
            abort_if($count > $engine['max_references'] || (isset($data['last']) && ! $engine['supports_last_frame']), 422, 'Unsupported video inputs.');
            foreach ($engine['parameters'] as $key => $spec) {
                $rules[$key] = match ($spec['type']) {
                    'select' => ['required', Rule::in(array_keys($spec['options']))],
                    'boolean' => 'required|boolean',
                    default => ['required', $spec['type'] === 'integer' ? 'integer' : 'numeric', 'min:'.$spec['min'], 'max:'.$spec['max']],
                };
            }
        }
        $parameters = Validator::make($data['parameters'], $rules)->validate();
        $inputs = ['references' => array_values($data['references']), 'first' => $data['first'] ?? null, 'last' => $data['last'] ?? null];
        $ids = array_unique(array_filter([...$inputs['references'], $inputs['first'], $inputs['last']]));
        abort_unless($project->assets()->whereIn('id', $ids)->where('mime', 'like', 'image/%')->count() === count($ids), 422, 'Choose images from this project.');

        return ['kind' => $image ? 'image' : 'video', 'engine' => $id, 'version' => $engine['version'], 'parameters' => $parameters, 'inputs' => $inputs];
    }
}
