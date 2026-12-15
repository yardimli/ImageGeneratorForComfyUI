<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LocalStudioBatch extends Model
{
    protected $guarded = ['id'];

    public function generations()
    {
        return $this->hasMany(LocalStudioGeneration::class, 'batch_id');
    }
}
