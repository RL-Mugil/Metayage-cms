<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IssuedDocumentFile extends Model
{
    public $timestamps = false;

    protected $fillable = ['internal_document_signature_id', 'format', 'sha256'];
}
