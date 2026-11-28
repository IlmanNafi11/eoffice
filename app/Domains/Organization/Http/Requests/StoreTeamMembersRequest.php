<?php

namespace App\Domains\Organization\Http\Requests;

use App\Support\Organization\ScopedLiveUserRule;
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
            'user_ids' => ['required', 'array', 'min:1', 'max:100'],
            'user_ids.*' => ['integer', ScopedLiveUserRule::forActor($this->user())],
        ];
    }
}
