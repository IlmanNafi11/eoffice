<?php

namespace App\Domains\Organization\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Self-service profile update: only `phone` and `rank`. `position`
     * (jabatan) is admin-only since v6.18.0 — the controller refuses it
     * explicitly instead of silently ignoring it.
     */
    public function rules(): array
    {
        return [
            'phone' => ['nullable', 'string', 'max:20'],
            'rank' => ['nullable', 'string', 'max:255'],
        ];
    }
}
