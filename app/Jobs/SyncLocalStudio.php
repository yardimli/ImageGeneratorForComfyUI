<?php

namespace App\Jobs;

use App\Models\LocalStudioGeneration as Generation;
use App\Services\ImageUpscaleService;
use App\Services\LocalStudioFiles;
use App\Services\LocalStudioHub;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\RequestException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\URL;

class SyncLocalStudio implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $timeout = 300;

    public $tries = 0;

    public function __construct(public int $id, public int $failures = 0)
    {
        $this->onConnection('local-studio');
    }

    public function handle(LocalStudioHub $hub, LocalStudioFiles $files, ImageUpscaleService $upscale): void
    {
        $run = Generation::active()->find($this->id);
        if (! $run) {
            return;
        }
        try {
            if ($run->kind === 'upscaled') {
                $this->upscale($run, $files, $upscale);
            } else {
                $this->sync($run, $files, $hub);
            }
            $this->failures = 0;
        } catch (\Throwable $e) {
            $code = $e instanceof RequestException ? $e->response->status() : 0;
            $uncertain = $run->kind === 'upscaled' && ! $run->remote_id;
            $rejected = ! $run->remote_id && in_array($code, [400, 401, 403, 404, 413, 415, 422]);
            $failed = $uncertain || $rejected || ++$this->failures >= 10;
            $error = $uncertain ? 'Upscale submission unconfirmed. Check Replicate before retrying.' :
                ($rejected ? "Hub rejected submission (HTTP $code). Check model settings and relay configuration." :
                 ($failed ? 'Transfer stopped. Resume to check the same request.' : 'Transfer interrupted. Retrying automatically.'));
            logger()->warning('Local Studio transfer error', ['id' => $run->id, 'exception' => get_class($e), 'http' => $code]);
            Generation::active()->whereKey($run->id)->update(['error' => $error] + ($failed ? ['status' => $uncertain || $rejected ? 'failed' : 'paused'] : []));
            if ($failed) {
                return;
            }
        }
        if (Generation::active()->whereKey($run->id)->exists()) {
            self::dispatch($run->id, $this->failures)->delay(now()->addSeconds($this->failures ? 45 : 12));
        }
    }

    private function sync(Generation $run, LocalStudioFiles $files, LocalStudioHub $hub): void
    {
        if (! $run->remote_id) {
            if ($run->status === 'queued' && $run->cancel_requested) {
                $run->update(['status' => 'cancelled']);

                return;
            }
            $run->update(['status' => 'forwarding']);
            $client = $hub->client();
            $inputs = $run->inputs;
            $parts = ['first' => $inputs['first'], 'last' => $inputs['last']];
            foreach ($inputs['references'] as $i => $id) {
                $parts["references[$i]"] = $id;
            }
            $streams = [];
            try {
                $mp = $hub->catalog()['models'][$run->engine]['inputMP'] ?? 4;
                foreach (array_filter($parts) as $key => $id) {
                    $asset = $run->project->assets()->findOrFail($id);
                    $streams[] = $stream = $files->reference($asset, $mp);
                    $client->attach($key, $stream, "asset-$id.png");
                }
                $metadata = ['name' => 'Dreamcover '.$run->id, 'engine_version' => $run->version,
                    'reference_count' => count($inputs['references'])] + $run->only(['engine', 'prompt', 'parameters', 'seed']);
                $remote = $client->post('relay', ['job_id' => $run->request_id, 'batch_id' => $run->batch->request_id,
                    'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR)])->throw()->json('id');
                throw_unless(is_string($remote) && preg_match('/^[a-zA-Z0-9_-]+$/D', $remote), new \RuntimeException('Invalid job ID.'));
                $run->update(['remote_id' => $remote, 'status' => 'queued', 'error' => null]);
            } finally {
                foreach ($streams as $stream) {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }
            }

            // Poll on the next pass so the remaining batch can enter the queue immediately.
            return;
        }
        $response = $run->cancel_requested ? $hub->client()->post('relay/'.$run->remote_id.'/cancel') : $hub->client()->get('relay/'.$run->remote_id);
        $state = $response->throw()->json();
        $status = $state['status'];
        if ($status !== 'completed') {
            throw_unless(in_array($status, ['queued', 'claimed', 'submitting', 'running', 'uploading', 'cancelling', 'failed', 'cancelled']), new \RuntimeException('Bad status.'));
            $run->update(['status' => $status, 'position' => $state['queue_position'] ?? null, 'progress' => $state['progress'] ?? 0,
                'error' => $status === 'failed' ? mb_substr($state['error'] ?? 'Generation failed.', 0, 500) : null]);

            return;
        }
        $run->update(['status' => 'downloading', 'progress' => 99, 'position' => null, 'error' => null]);
        $base = rtrim((string) config('local-studio.cdn'), '/');
        $parts = explode('/', trim((string) config('local-studio.folder'), '/'));
        $hash = $state['output_sha256'] ?? '';
        throw_unless(($state['output_via_cloudfront'] ?? false) && preg_match('/^[a-f0-9]{64}$/D', $hash)
            && preg_match('~^https://[a-z0-9.-]+$~iD', $base) && ! array_intersect($parts, ['', '.', '..']),
            new \RuntimeException('Invalid CloudFront configuration or output.'));
        $url = $base.'/'.implode('/', array_map('rawurlencode', $parts)).'/'.$hash.($run->kind === 'video' ? '.mp4' : '.png');
        $files->download($run, $url, $hash);
    }

    private function upscale(Generation $run, LocalStudioFiles $files, ImageUpscaleService $service): void
    {
        if (! $run->remote_id) {
            // Replicate submissions are billable. Do not repeat after an ambiguous timeout.
            if (! Generation::whereKey($run->id)->where('status', 'queued')->update(['status' => 'submitting'])) {
                throw new \RuntimeException('Check previous submission.');
            }
            $url = URL::temporarySignedRoute('local.upscale.source', now()->addHours(24), ['run' => $run->id]);
            $result = $service->submit($run->project->user_id, $url);
            throw_unless(! empty($result['id']), new \RuntimeException('Missing prediction ID.'));
            $run->update(['remote_id' => $result['id'], 'status' => 'running']);

            return;
        }
        $result = $service->status($run->remote_id);
        if (in_array($result['status'], ['failed', 'canceled'])) {
            $run->update(['status' => 'failed', 'error' => 'Replicate could not upscale this image.']);
        } elseif ($result['status'] === 'succeeded') {
            $url = is_array($result['output']) ? $result['output'][0] : $result['output'];
            throw_unless(str_starts_with($url, 'https://'), new \RuntimeException('Invalid output URL.'));
            $files->download($run, $url, null);
        }
    }
}
