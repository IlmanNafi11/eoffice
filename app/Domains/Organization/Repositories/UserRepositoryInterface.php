<?php

namespace App\Domains\Organization\Repositories;

use App\Domains\Shared\Contracts\RepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;

interface UserRepositoryInterface extends RepositoryInterface
{
    public function paginateWithRelations(
        int $perPage = 15,
        array $relations = ['team.field'],
        string $sort = 'name',
        string $direction = 'asc',
    ): LengthAwarePaginator;

    /**
     * List active users for a dropdown picker, optionally scoped to one field.
     *
     * `$requireTeam` (default true) excludes users with no team — they cannot
     * be a valid evaluator (the evaluator rule needs a same-field team). The
     * organization pickers pass false so team-less candidates (e.g. a bidang
     * head) are offered, but only for callers that actually hold
     * `organization.manage`.
     *
     * `$search` matches name or NIP case-insensitively; `$limit` bounds the
     * result so a global picker never serializes the whole directory.
     */
    public function listActiveForField(
        ?int $fieldId = null,
        bool $requireTeam = true,
        ?string $search = null,
        int $limit = 100,
    ): Collection;
}
