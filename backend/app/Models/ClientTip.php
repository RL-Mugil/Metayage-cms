<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A drafted message to a client ("3 renewals fall due in 90 days"), released only after staff review. */
class ClientTip extends Model
{
    protected $fillable = ['client_id', 'rule', 'window_days', 'dedupe_key', 'title', 'body', 'items',
        'status', 'reviewed_by', 'reviewed_at', 'sent_at'];

    protected $casts = ['items' => 'array', 'reviewed_at' => 'datetime', 'sent_at' => 'datetime'];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }
}
