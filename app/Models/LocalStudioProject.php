<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LocalStudioProject extends Model
{
    protected $guarded = ['id'];

    public function assets()
    {
        return $this->hasMany(LocalStudioAsset::class, 'project_id');
    }

    public function generations()
    {
        return $this->hasMany(LocalStudioGeneration::class, 'project_id');
    }

    public function batches()
    {
        return $this->hasMany(LocalStudioBatch::class, 'project_id');
    }

    public function folder(): string
    {
        return 'local-studio/'.$this->id;
    }
}
