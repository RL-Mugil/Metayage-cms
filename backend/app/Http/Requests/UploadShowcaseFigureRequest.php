<?php

namespace App\Http\Requests;

class UploadShowcaseFigureRequest extends UpdateShowcaseRequest
{
    public function rules(): array
    {
        return ['figure' => 'required|image|mimes:jpeg,jpg,png,webp|max:8192'];
    }
}
