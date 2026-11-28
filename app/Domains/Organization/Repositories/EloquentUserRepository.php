<?php

namespace App\Domains\Organization\Repositories;

use App\Models\User;
use App\Repositories\EloquentRepository;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;

class EloquentUserRepository extends EloquentRepository implements UserRepositoryInterface
{
    public function __construct(User $model)
    {
        parent::__construct($model);
    }

    public function paginateWithRelations(int $perPage = 15, array $relations = ['team.field']): LengthAwarePaginator
    {
        return $this->model->with($relations)->paginate($perPage);
    }

    public function listActiveForField(
        ?int $fieldId = null,
        bool $requireTeam = true,
        ?string $search = null,
        int $limit = 100,
    ): Collection {
        $query = $this->model->newQuery()->where('is_active', true);

        if ($fieldId !== null) {
            $query->whereHas('team', fn ($team) => $team->where('field_id', $fieldId));
        } elseif ($requireTeam) {
            $query->has('team');
        }

        if ($search !== null && $search !== '') {
            $needle = mb_strtolower($search);

            $query->where(function ($q) use ($needle): void {
                $q->whereRaw('LOWER(name) LIKE ?', ['%'.$needle.'%'])
                    ->orWhereRaw('LOWER(nip) LIKE ?', ['%'.$needle.'%']);
            });
        }

        return $query
            // PickerUserResource serializes only team + team.leader + team.field;
            // roles.permissions/permissions would be dead weight here (ship #12).
            ->with(['team.field', 'team.leader'])
            // A picker renders rows in a dropdown, not a table: hard cap so a
            // global listing can never serialize the whole directory.
            ->limit(min(max($limit, 1), 100))
            ->orderBy('name')
            ->get();
    }
}
