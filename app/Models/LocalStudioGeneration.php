<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LocalStudioGeneration extends Model
{
    protected $guarded = ['id'];

    public const FINISHED = ['completed', 'failed', 'cancelled'];

    protected $casts = ['parameters' => 'array', 'inputs' => 'array', 'cancel_requested' => 'boolean', 'seed' => 'integer'];

    public function scopeActive($query)
    {
        return $query->whereNotIn('status', self::FINISHED);
    }

    public function project()
    {
        return $this->belongsTo(LocalStudioProject::class, 'project_id');
    }

    public function batch()
    {
        return $this->belongsTo(LocalStudioBatch::class, 'batch_id');
    }
}
