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

        $field->update($request->only(['name', 'head_id']));

        $field = Field::query()
            ->with('head')
            ->withCount('teams')
            ->find($field->id);

        return ApiResponse::ok(new FieldResource($field), 'Bidang berhasil diperbarui.');
    }
}
