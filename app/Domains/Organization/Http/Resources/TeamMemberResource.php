<?php

namespace App\Domains\Organization\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One membership row. The leader id is injected by the controller instead of
 * being read from `$request->route('team')`: the projection must not depend on
 * the HTTP route shape, which is why the bulk-assign response (a plain
 * collection) could not carry `is_leader` before.
 */
class TeamMemberResource extends JsonResource
{
    public function __construct($resource, private readonly ?int $leaderId = null)
    {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'nip' => $this->nip,
            'position' => $this->position,
            'team_id' => $this->team_id,
            'is_leader' => $this->leaderId !== null && $this->id === $this->leaderId,
        ];
    }
}
