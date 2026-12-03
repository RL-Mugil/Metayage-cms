<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFirm;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class InventionShowcase extends Model
{
    use BelongsToFirm;

    protected $fillable = [
        'client_id', 'invention_number', 'main_figure_path', 'abstract', 'applications', 'advantages', 'uniqueness', 'claims',
        'published', 'published_at', 'ai_drafted_at', 'created_by_id',
    ];

    protected $casts = [
        'published' => 'boolean',
        'published_at' => 'datetime',
        'ai_drafted_at' => 'datetime',
    ];

    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    public function figureUrl(): ?string
    {
        return $this->main_figure_path ? Storage::disk('public')->url($this->main_figure_path) : null;
    }
}
