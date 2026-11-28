<?php

namespace App\Domains\Organization\Http\Requests;

use App\Support\Organization\ScopedLiveUserRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTeamRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Unique among non-deleted teams, ignoring the team being updated.
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('teams', 'name')
                    ->whereNull('deleted_at')
                    ->ignore($this->route('team')?->id),
            ],
            'leader_id' => ['nullable', 'integer', ScopedLiveUserRule::forActor($this->user())],
        ];
    }
}
