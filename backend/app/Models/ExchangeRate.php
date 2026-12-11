<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExchangeRate extends Model
{
    protected $fillable = ['base', 'quote', 'rate', 'rate_date', 'published_at', 'source', 'manual', 'entered_by_id', 'note'];

    protected $casts = ['rate' => 'decimal:6', 'rate_date' => 'date', 'published_at' => 'datetime', 'manual' => 'boolean'];
}
