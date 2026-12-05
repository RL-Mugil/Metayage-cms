<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateShowcaseRequest extends FormRequest
{
    private const EDITORS = ['super_admin', 'partner', 'manager', 'associate', 'paralegal', 'galvanizer'];

    /** Firm staff write the showcase; client logins only read it. */
    public function authorize(): bool
    {
        return in_array($this->user()?->role, self::EDITORS, true);
    }

    public function rules(): array
    {
        return [
            'abstract' => 'nullable|string|max:5000',
            'applications' => 'nullable|string|max:3000',
            'advantages' => 'nullable|string|max:3000',
            'uniqueness' => 'nullable|string|max:3000',
            'claims' => 'nullable|string|max:20000',
            'published' => 'sometimes|boolean',
        ];
    }
}
