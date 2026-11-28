<?php

namespace App\Domains\Organization\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class FieldResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'head_id' => $this->head_id,
            'head' => $this->whenLoaded('head', fn () => $this->head ? [
                'id' => $this->head->id,
                'name' => $this->head->name,
            ] : null),
            'teams_count' => $this->whenCounted('teams'),
        ];
    }
}
