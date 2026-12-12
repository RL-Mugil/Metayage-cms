<?php

namespace App\Http\Requests;

class UploadShowcaseGalleryRequest extends UpdateShowcaseRequest
{
    public function rules(): array
    {
        return [
            'figures' => 'required|array|min:1|max:10',
            'figures.*' => 'required|image|mimes:jpeg,jpg,png,webp|max:8192',
            'caption' => 'nullable|string|max:160',
        ];
    }
}
