<?php

namespace App\Domains\Organization\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Detail payload: team header (with leader name and member count) plus the
 * full member list, so the detail page needs one request.
 */
class TeamDetailResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'field_id' => $this->field_id,
            'leader_id' => $this->leader_id,
            'leader_name' => $this->whenLoaded('leader', fn () => $this->leader?->name),
            'members_count' => $this->whenCounted('members'),
            'members' => TeamMemberResource::collection($this->whenLoaded('members')),
        ];
    }
}
