<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFirm;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class InventionShowcaseFigure extends Model
{
    use BelongsToFirm;

    protected $fillable = ['showcase_id', 'path', 'caption', 'sort_order'];

    public function showcase()
    {
        return $this->belongsTo(InventionShowcase::class, 'showcase_id');
    }

    public function url(): string
    {
        return Storage::disk('public')->url($this->path);
    }
}
