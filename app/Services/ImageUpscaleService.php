<?php

namespace App\Services;

use App\Models\UserUpscaleSetting;
use Illuminate\Support\Facades\Http;

class ImageUpscaleService
{
    public function submit(int $userId, string $url): array
    {
        $userSetting = UserUpscaleSetting::where('user_id', $userId)
            ->where('is_active', true)
            ->with('model')
            ->first();

        if ($userSetting) {
            $model = $userSetting->model;
            $input = $userSetting->settings;
            $version = $model->replicate_version_id;

            $input[$model->image_input_key] = $url;
        } else {
            $version = '4af11083a13ebb9bf97a88d7906ef21cf79d1f2e5fa9d87b70739ce6b8113d29';
            $input = [
                'hdr' => 0.1,
                'image' => $url,
                'prompt' => '4k, enhance, high detail',
                'creativity' => 0.3,
                'guess_mode' => true,
                'resolution' => 2560,
                'resemblance' => 1,
                'guidance_scale' => 5,
                'negative_prompt' => '',
            ];
        }

        if (str_contains($version, '/')) {
            $apiUrl = "https://api.replicate.com/v1/models/{$version}/predictions";
            $payload = [
                'input' => $input,
            ];
        } else {
            $apiUrl = 'https://api.replicate.com/v1/predictions';
            $payload = [
                'version' => $version,
                'input' => $input,
            ];
        }

        return $this->client()->post($apiUrl, $payload)->throw()->json();
    }

    public function status(string $id): array
    {
        return $this->client()->get('https://api.replicate.com/v1/predictions/'.rawurlencode($id))->throw()->json();
    }

    private function client()
    {
        return Http::withToken(config('local-studio.replicate'))->acceptJson()->connectTimeout(10)->timeout(60);
    }
}
