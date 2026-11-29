<?php

namespace App\Domains\Organization\Http\Resources;

use App\Support\ProfilePhoto\ProfilePhotoPath;
use App\Support\Signature\SignaturePath;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    public function toArray($request): array
    {
        $data = [
            'id' => $this->id,
            'name' => $this->name,
            'nip' => $this->nip,
            'email' => $this->email,
            'rank' => $this->rank,
            'position' => $this->position,
            'phone' => $this->phone,
            'photo_url' => $request->user() && ($request->user()->id === $this->id || $request->user()->can('user.manage'))
                ? ProfilePhotoPath::urlFor($this->id, $this->photo_path)
                : null,
            'signature_url' => SignaturePath::urlFor($this->id, $this->signature_path),
            'must_change_password' => $this->must_change_password,
            'is_active' => $this->is_active,
            'roles' => $this->whenLoaded('roles', fn () => $this->getRoleNames()),
            'permissions' => $this->whenLoaded('roles', fn () => $this->effectivePermissionNames()),
            'created_at' => $this->created_at,
        ];

        if ($this->relationLoaded('team') && $this->team) {
            $team = [
                'id' => $this->team->id,
                'name' => $this->team->name,
            ];

            if ($this->team->leader) {
                $team['leader'] = [
                    'id' => $this->team->leader->id,
                    'name' => $this->team->leader->name,
                ];
            }

            if ($this->team->field) {
                $team['field'] = [
                    'id' => $this->team->field->id,
                    'name' => $this->team->field->name,
                ];
            }

            $data['team'] = $team;
        }

        return $data;
    }

    /**
     * Effective permission names from pre-loaded relations only.
     *
     * Spatie's getAllPermissions() re-reads the direct pivot per model, which
     * reintroduced the exact N+1 the query-hygiene module closed (ship review
     * P1: /admin/users issued one model_has_permissions SELECT per row). When
     * `permissions` and `roles.permissions` are eager-loaded, derive the set
     * from memory; the direct-pivot relation is deliberately loaded but only
     * for users that carry one.
     */
    private function effectivePermissionNames(): array
    {
        $names = collect();

        if ($this->relationLoaded('permissions')) {
            $names = $names->merge($this->permissions->pluck('name'));
        }

        foreach ($this->roles as $role) {
            if ($role->relationLoaded('permissions')) {
                $names = $names->merge($role->permissions->pluck('name'));
            }
        }

        return $names->unique()->sort()->values()->all();
    }
}
