<?php

namespace App\Domains\Wfh\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Plain serializer for `WfhRepositoryInterface::getTeamMonitoringDetail`:
 * team identity/count, the selected date and the glance-level member rows.
 * No service location — the repository result is passed in by the caller.
 */
class MonitoringTeamDetailResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'team' => $this->resource['team'],
            'date' => $this->resource['date'],
            'members' => $this->resource['members'],
        ];
    }
}
