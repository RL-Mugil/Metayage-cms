<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class AuditLog extends Model
{
    public $timestamps = false; // Custom created_at handled in database level

    protected $fillable = [
        'user_id',
        'action',
        'subject_type',
        'subject_id',
        'metadata',
        'ip_address',
        'user_agent',
    ];

    protected $casts = [
        'metadata' => 'array',
        'created_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // Anything written while a super admin is signed in as someone else names the real person.
        static::creating(function (self $log) {
            try {
                $by = app()->bound('session') ? session('impersonator_id') : null;
            } catch (\Throwable) {
                $by = null;
            }
            if ($by && ! in_array($log->action, ['impersonate_start', 'impersonate_stop'], true)) {
                $meta = (array) ($log->metadata ?? []);
                $meta['impersonated_by'] = (int) $by;
                $log->metadata = $meta;
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function subject(): MorphTo
    {
        return $this->morphTo();
    }
}
