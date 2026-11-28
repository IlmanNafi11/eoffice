<?php

namespace App\Domains\Organization\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TeamResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'leader_id' => $this->leader_id,
            'field_id' => $this->field_id,
            // Optional so the dropdown `GET /teams` consumers keep their shape
            // cheaply: only admin CRUD actions eager-load/count these.
            'leader_name' => $this->whenLoaded('leader', fn () => $this->leader?->name),
            'members_count' => $this->whenCounted('members'),
        ];
    }
}
