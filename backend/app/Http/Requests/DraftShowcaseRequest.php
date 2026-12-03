<?php

namespace App\Http\Requests;

class DraftShowcaseRequest extends UpdateShowcaseRequest
{
    public function rules(): array
    {
        return ['source_text' => 'required|string|min:200|max:60000'];
    }
}
