<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A person's level (1 aware to 4 expert) in one skill. Staff have user_id, consultants contractor_id. */
class PersonSkill extends Model
{
    public const SOURCES = ['self', 'manager', 'derived'];

    protected $fillable = ['user_id', 'contractor_id', 'skill_id', 'level', 'source', 'verified_by_id', 'verified_at'];

    protected $casts = ['level' => 'integer', 'verified_at' => 'datetime'];

    public function skill(): BelongsTo
    {
        return $this->belongsTo(Skill::class);
    }
}
