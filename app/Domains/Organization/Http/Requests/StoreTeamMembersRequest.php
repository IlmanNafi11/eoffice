<?php

namespace App\Domains\Organization\Http\Requests;

use App\Support\Organization\LiveUserRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreTeamMembersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'user_ids' => ['required', 'array', 'min:1'],
            'user_ids.*' => ['integer', new LiveUserRule],
        ];
    }
}
