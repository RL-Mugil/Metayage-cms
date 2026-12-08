<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Skill extends Model
{
    protected $fillable = ['category', 'code', 'name', 'keywords', 'active'];

    protected $casts = ['keywords' => 'array', 'active' => 'boolean'];
}
