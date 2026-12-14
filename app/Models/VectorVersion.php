<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VectorVersion extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['files' => 'array'];
}
