<?php

namespace App\Domains\Organization\Http\Resources;

use App\Models\User;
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
            // Inject the leader id so `is_leader` is real here too — the
            // default collection constructor would leave it null (ship #27).
            'members' => $this->whenLoaded('members', fn () => $this->members
                ->map(fn (User $member) => new TeamMemberResource($member, $this->leader_id))),
        ];
    }
}
