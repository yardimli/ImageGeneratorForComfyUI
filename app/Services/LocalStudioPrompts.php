<?php

namespace App\Services;

use App\Models\LocalStudioProject;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rule;

class LocalStudioPrompts
{
    public function models(): array
    {
        return collect(app(OpenRouterModels::class)->all()['data'])->filter(fn ($m) => isset($m['id']) && in_array('text', $m['architecture']['output_modalities'] ?? ['text']))
            ->map(fn ($m) => ['id' => $m['id'], 'name' => $m['name'] ?? $m['id'],
                'vision' => in_array('image', $m['architecture']['input_modalities'] ?? [])])
            ->sortBy('name')->values()->all();
    }

    public function generate(LocalStudioProject $project, Request $request): array
    {
        $models = collect($this->models())->keyBy('id');
        $input = $request->validate([
            'model' => ['required', 'string', Rule::in($models->keys()->all())],
            'instructions' => 'required|string|max:6000', 'count' => 'required|integer|min:1|max:4',
            'kind' => 'required|in:image,video', 'settings' => 'nullable|string|max:1500',
            'references' => 'present|array|max:11', 'references.*' => 'integer|distinct',
        ]);
        abort_unless(config('services.openrouter.key'), 422, 'Configure OpenRouter first.');
        abort_if($input['kind'] === 'video' && $input['count'] != 1, 422);
        abort_if($input['references'] && ! $models[$input['model']]['vision'], 422, 'Choose a vision model to send images.');
        $content = [['type' => 'text', 'text' => $input['instructions']."\nSettings: ".($input['settings'] ?? '')]];
        foreach ($input['references'] as $id) {
            $asset = $project->assets()->where('mime', 'like', 'image/%')->findOrFail($id);
            $stream = app(LocalStudioFiles::class)->reference($asset, 1, 768);
            $bytes = stream_get_contents($stream);
            fclose($stream);
            $mime = getimagesizefromstring($bytes)['mime'];
            $content[] = ['type' => 'image_url', 'image_url' => ['url' => 'data:'.$mime.';base64,'.base64_encode($bytes)]];
        }
        $count = (int) $input['count'];
        $result = Http::withToken(config('services.openrouter.key'))->acceptJson()->withoutRedirecting()
            ->connectTimeout(10)->timeout(120)->post('https://openrouter.ai/api/v1/chat/completions', [
                'model' => $input['model'], 'max_tokens' => 5000,
                'messages' => [
                    ['role' => 'system', 'content' => "Write exactly $count distinct, ready-to-use ".$input['kind'].' generation prompts. Respect reference order and the settings. Return only a JSON object {"prompts":["..."]} with no markdown.'],
                    ['role' => 'user', 'content' => $content],
                ],
            ]);
        abort_unless($result->successful(), 422, 'OpenRouter could not complete this request. Check the model or API settings.');
        $text = (string) $result->json('choices.0.message.content');
        $prompts = json_decode(preg_replace('/^```(?:json)?|```$/i', '', trim($text)), true)['prompts'] ?? null;
        abort_unless(is_array($prompts) && count($prompts) === $count &&
            collect($prompts)->every(fn ($p) => is_string($p) && trim($p) !== '' && mb_strlen($p) <= 10000), 422, 'The model returned an incomplete set. Your prompts are unchanged.');

        return ['prompts' => array_values($prompts)];
    }
}
