<?php

namespace App\Domains\Organization\Http\Controllers;

use App\Domains\Organization\Http\Requests\UpdateFieldRequest;
use App\Domains\Organization\Http\Resources\FieldResource;
use App\Exceptions\ApiException;
use App\Models\Field;
use App\Support\Http\ApiResponse;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;

class FieldController extends Controller
{
    use AuthorizesRequests;

    public function show(): JsonResponse
    {
        $this->authorize('organization.manage');

        $field = Field::query()
            ->with('head')
            ->withCount('teams')
            ->first();

        if ($field === null) {
            throw new ApiException('Bidang tidak ditemukan.', 404);
        }

        return ApiResponse::ok(new FieldResource($field));
    }

    public function update(UpdateFieldRequest $request): JsonResponse
    {
        $this->authorize('organization.manage');

        $field = Field::query()->first();

        if ($field === null) {
            throw new ApiException('Bidang tidak ditemukan.', 404);
        }

        // Only write when something actually changes: a no-op save still
        // bumps `updated_at` and makes the audit trail noisy.
        $changes = collect($request->only(['name', 'head_id']))
            ->filter(fn ($value, string $key) => $field->getAttribute($key) !== $value);

        if ($changes->isNotEmpty()) {
            $field->update($changes->all());
        }

        $field = Field::query()
            ->with('head')
            ->withCount('teams')
            ->find($field->id);

        return ApiResponse::ok(new FieldResource($field), 'Bidang berhasil diperbarui.');
    }
}
