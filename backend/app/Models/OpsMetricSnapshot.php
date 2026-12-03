<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OpsMetricSnapshot extends Model
{
    protected $fillable = [
        'captured_at', 'memory_total_mb', 'memory_available_mb', 'memory_used_percent',
        'swap_total_mb', 'swap_free_mb', 'swap_used_percent', 'load_1', 'load_5', 'load_15',
        'disk_total_bytes', 'disk_free_bytes', 'disk_used_percent', 'health_ok', 'attention',
    ];

    protected $casts = [
        'captured_at' => 'datetime',
        'health_ok' => 'boolean',
        'attention' => 'array',
        'load_1' => 'float', 'load_5' => 'float', 'load_15' => 'float',
    ];
}
