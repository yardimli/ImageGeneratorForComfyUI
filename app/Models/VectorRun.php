<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VectorRun extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['base_id' => 'integer', 'images' => 'array', 'call_usage' => 'array', 'pending_file' => 'array'];

    protected $hidden = ['call_usage', 'pending_file', 'approved_digest'];

    public static function canRunAs(int $userId): bool
    {
        return in_array($userId, config('vector.runner_users'), true);
    }

    public function reviewDigest(): string
    {
        return hash('sha256', $this->id.':'.$this->calls.':'.$this->pending_file['sha']);
    }

    public function canRepair(): bool
    {
        return $this->status === 'failed' && $this->pending_file !== null
            && str_starts_with((string) $this->error, 'Python or SVG error:');
    }

    public function previousFailure(): ?self
    {
        $previous = $this->project->runs()->where('id', '<', $this->id)->latest('id')->first();

        return $previous && $previous->status === 'failed' && $previous->pending_file
            && $previous->base_id === $this->base_id ? $previous : null;
    }

    public function recordUsage(array $usage, ?string $generationId): void
    {
        $byok = $usage['is_byok'] ?? false;
        $details = $usage['cost_details'] ?? [];
        $cost = $byok ? ($details['upstream_inference_cost'] ?? null) : ($usage['cost'] ?? null);
        if ($byok && ! is_numeric($cost) && is_numeric($details['upstream_inference_prompt_cost'] ?? null)
            && is_numeric($details['upstream_inference_completions_cost'] ?? null)) {
            $cost = $details['upstream_inference_prompt_cost'] + $details['upstream_inference_completions_cost'];
        }
        $calls = $this->call_usage ?? [];
        $calls[$this->calls] = ['id' => $generationId, 'byok' => $byok, 'usd' => is_numeric($cost) ? (float) $cost : null,
            'input' => $usage['prompt_tokens'] ?? $usage['input_tokens'] ?? null,
            'output' => $usage['completion_tokens'] ?? $usage['output_tokens'] ?? null,
        ];
        $this->update(['call_usage' => $calls]);
    }

    public function callTokens(): array
    {
        $tokens = [];
        $usage = $this->call_usage ?? [];
        for ($i = 1; $i <= $this->calls; $i++) {
            $tokens[] = ['input' => $usage[$i]['input'] ?? null, 'output' => $usage[$i]['output'] ?? null];
        }

        return $tokens;
    }

    public function callCosts(): array
    {
        $costs = [];
        for ($i = 1; $i <= $this->calls; $i++) {
            $costs[] = $this->call_usage[$i]['usd'] ?? null;
        }

        return $costs;
    }

    public static function summarizeCosts(array $costs): array
    {
        $known = array_filter($costs, fn ($cost) => $cost !== null);

        return ['usd' => $costs && ! $known ? null : round(array_sum($known), 10),
            'partial' => count($known) < count($costs)];
    }

    public function project()
    {
        return $this->belongsTo(VectorProject::class);
    }

    public function versions()
    {
        return $this->hasMany(VectorVersion::class, 'run_id');
    }
}
