<?php

	namespace App\Http\Controllers;

	use App\Models\Prompt;
	use App\Support\ImageUrl;
	use Illuminate\Http\Request;
	use Illuminate\Support\Facades\Log;
	use Illuminate\Support\Facades\Storage;

	class UpscaleAndNotesController extends Controller
	{

		public function upscaleImage(Request $request, Prompt $prompt)
		{
            $json_result = app(\App\Services\ImageUpscaleService::class)->submit(auth()->id(),$request->filename);
            $upscale_result = json_encode($json_result, JSON_THROW_ON_ERROR);

// Assuming the response has a result URL or some indication of the upscale result
			$prompt->upscale_result = $upscale_result;
			$prompt->upscale_prediction_id = $json_result['id'] ?? null;
			$prompt->upscale_status_url = $json_result['urls']['get'] ?? null;
			$prompt->upscale_status = 1;
			$prompt->save();

			Log::info($prompt->upscale_result);

			return response()->json(['message' => 'Image upscaled successfully.', 'upscale_result' => $json_result, 'prediction_id' => $json_result['id'] ?? null, 'status_url' => $json_result['urls']['get'] ?? null]);
		}

// ... rest of the file remains unchanged
		public function checkUpscaleStatusOperation(Prompt $prompt, $prediction_id)
		{
			$body = app(\App\Services\ImageUpscaleService::class)->status($prediction_id);

			if ($body['status'] === 'succeeded') {
				if (!isset($body['output'])) { // Changed from checking output[0] to output generally first
					$prompt->upscale_result = json_encode($body);
					$prompt->upscale_status = 3;
					$prompt->save();
					return ['message' => 'Image upscale succeeded but no output URL found.'];
				}

// Handle different output formats (GFPGAN returns string, ControlNet returns array)
				$upscaledImageUrl = is_array($body['output']) ? $body['output'][0] : $body['output'];

				if (!$upscaledImageUrl) {
					$prompt->upscale_result = json_encode($body);
					$prompt->upscale_status = 3;
					$prompt->save();
					return ['message' => 'Image upscale succeeded but no output URL found.'];
				}

				$imageName = "{$prompt->id}_upscaled.jpg"; // You might want to detect extension based on output
				$storagePath = "public/upscaled/{$imageName}";

// Download and save the file
				$contents = file_get_contents($upscaledImageUrl);
				Storage::put($storagePath, $contents);

// Update database with final upscale result and name
				$prompt->upscale_result = json_encode($body);
				$prompt->upscale_url = $imageName; // Assuming you want to save the image name here as well
				$prompt->upscale_status = 2;
				$prompt->save();

				return ['message' => 'Image upscaled successfully.', 'upscale_result' => ImageUrl::preview("storage/upscaled/{$imageName}")];
			} else if ($body['status'] === 'failed') {
				return ['message' => 'Image upscale failed.', 'error' => $body['error']];
			}

// If the status is neither succeeded nor failed, it's still in progress
			return ['message' => 'Upscale in progress.', 'status' => $body['logs']];
		}

		public function checkUpscaleStatus(Request $request, Prompt $prompt, $prediction_id)
		{
			$response = self::checkUpscaleStatusOperation($prompt, $prediction_id);
			return response()->json($response);
		}

		public function updateNotes(Request $request, Prompt $prompt)
		{
			$prompt->notes = $request->notes;
			$prompt->save();

			return response()->json([
				'message' => 'Image details updated successfully.',
				'notes' => $prompt->notes,
			]);
		}
	}
