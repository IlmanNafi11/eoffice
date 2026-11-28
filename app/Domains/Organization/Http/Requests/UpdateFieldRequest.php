<?php

namespace App\Domains\Organization\Http\Requests;

use App\Models\Field;
use App\Support\Organization\ScopedLiveUserRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateFieldRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Unique among live fields: UserImport maps fields/teams by name,
            // and the organization module reads the singleton by `first()`.
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('fields', 'name')
                    ->whereNull('deleted_at')
                    ->ignore(Field::query()->value('id')),
            ],
            'head_id' => ['nullable', 'integer', ScopedLiveUserRule::forActor($this->user())],
        ];
    }
}
