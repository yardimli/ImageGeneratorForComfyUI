<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LocalStudioAsset extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['path'];

    public function file(): string
    {
        return \Illuminate\Support\Facades\Storage::disk('local')->path($this->path);
    }
}
