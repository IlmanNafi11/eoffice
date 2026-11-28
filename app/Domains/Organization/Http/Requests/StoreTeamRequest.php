<?php

namespace App\Domains\Organization\Http\Requests;

use App\Support\Organization\ScopedLiveUserRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTeamRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Unique among non-deleted teams: UserImport maps teams by name,
            // so a duplicate live name would make imports ambiguous.
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('teams', 'name')->whereNull('deleted_at'),
            ],
            'leader_id' => ['nullable', 'integer', ScopedLiveUserRule::forActor($this->user())],
        ];
    }
}
