<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VectorProject extends Model
{
    protected $guarded = ['id'];

    public function runs()
    {
        return $this->hasMany(VectorRun::class, 'project_id');
    }

    public function versions()
    {
        return $this->hasManyThrough(VectorVersion::class, VectorRun::class, 'project_id', 'run_id');
    }

    public function busy(): bool
    {
        return $this->runs()->whereIn('status', ['queued', 'running', 'review'])->exists();
    }

    public function folder(): string
    {
        return "vectors/{$this->user_id}/{$this->id}";
    }
}
