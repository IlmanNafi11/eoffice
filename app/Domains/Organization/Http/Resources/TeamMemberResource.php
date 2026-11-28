<?php

namespace App\Domains\Organization\Http\Resources;

use App\Models\Team;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TeamMemberResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var Team $team */
        $team = $request->route('team');

        return [
            'id' => $this->id,
            'name' => $this->name,
            'nip' => $this->nip,
            'position' => $this->position,
            'team_id' => $this->team_id,
            'is_leader' => $team !== null && $team->leader_id === $this->id,
        ];
    }
}
