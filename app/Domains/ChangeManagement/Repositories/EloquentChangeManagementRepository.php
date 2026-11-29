<?php

namespace App\Domains\ChangeManagement\Repositories;

use App\Domains\ChangeManagement\Models\ChangeImplementation;
use App\Domains\ChangeManagement\Models\ChangeImplementationAttachment;
use App\Domains\ChangeManagement\Models\ChangeInitiation;
use App\Exceptions\ApiException;
use App\Models\User;
use App\Repositories\EloquentRepository;
use App\Support\Constants\Roles;
use App\Support\Http\Concerns\SortsLists;
use App\Support\Media\PrivateMediaPath;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class EloquentChangeManagementRepository extends EloquentRepository implements ChangeManagementRepositoryInterface
{
    /** Directory prefix every evidence row is written under (`$file->store()`). */
    private const ATTACHMENT_DIRECTORY = 'change-attachments';

    /** @var array<string, string> */
    private const CHILD_STATUS_MIRROR = [
        'draft' => 'draft',
        'pending' => 'submitted',
        'approved' => 'completed',
        'rejected' => 'rejected',
    ];

    /** @var array<string, list<string>> */
    private const ALLOWED_TRANSITIONS = [
        'draft' => ['pending'],
        'pending' => ['approved', 'rejected'],
        'approved' => [],
        'rejected' => [],
    ];

    /** Relations loaded for a full package read (show / after-write return). */
    private const PACKAGE_RELATIONS = [
        'field',
        // initiator.team.field feeds the evaluator block of the implementation
        // PDF (evaluator = initiator) as well as the initiation PDF.
        'initiator.team.field',
        'reviewer',
        'implementation.reviewer.team.field',
        'implementation.responsible.team.field',
        'implementation.changeTypes',
        'implementation.attachments',
    ];

    /** Relations loaded for a list row (summary, no attachment rows). */
    private const PACKAGE_LIST_RELATIONS = [
        'field',
        'initiator.team',
        'reviewer',
        'implementation.changeTypes',
    ];

    public function __construct(ChangeInitiation $model)
    {
        parent::__construct($model);
    }

    public function createPackage(array $initiation, array $implementation, array $typeIds): ChangeInitiation
    {
        return DB::transaction(function () use ($initiation, $implementation, $typeIds) {
            // $fillable holds business fields; workflow state goes through
            // forceFill so ONLY this layer can write it.
            $parent = new ChangeInitiation;
            $parent->fill($initiation);
            $parent->forceFill([
                'status' => 'draft',
                'initiator_id' => $initiation['initiator_id'],
                'doc_number' => $initiation['doc_number'],
                'initiation_date' => $initiation['initiation_date'],
            ]);
            $parent->save();

            $impl = new ChangeImplementation;
            $impl->fill($implementation);
            $impl->forceFill([
                'status' => 'draft',
                'change_initiation_id' => $parent->id,
            ]);
            // Defaults kept for callers that omit them (draft payloads).
            $impl->priority = $impl->priority ?? 'normal';
            $impl->impact = $impl->impact ?? 'Minor';
            $impl->save();

            if (! empty($typeIds)) {
                $impl->changeTypes()->sync($typeIds);
            }

            return $parent->load(self::PACKAGE_RELATIONS);
        });
    }

    public function updatePackage(int $id, array $initiation, array $implementation, array $typeIds): ChangeInitiation
    {
        return DB::transaction(function () use ($id, $initiation, $implementation, $typeIds) {
            $parent = ChangeInitiation::findOrFail($id);
            if (! empty($initiation)) {
                $parent->fill($initiation)->save();
            }

            $impl = $parent->implementation;
            if (! $impl) {
                $impl = new ChangeImplementation;
                $impl->fill($implementation);
                $impl->forceFill([
                    'status' => 'draft',
                    'change_initiation_id' => $parent->id,
                ]);
                $impl->priority = $impl->priority ?? 'normal';
                $impl->impact = $impl->impact ?? 'Minor';
                $impl->save();
            } elseif (! empty($implementation)) {
                $impl->fill($implementation)->save();
            }

            if (! empty($typeIds)) {
                $impl->changeTypes()->sync($typeIds);
            }

            return $this->findPackage($id);
        });
    }

    public function findPackage(int $id): ?ChangeInitiation
    {
        return ChangeInitiation::with(self::PACKAGE_RELATIONS)->find($id);
    }

    public function packageExists(int $id): bool
    {
        return ChangeInitiation::whereKey($id)->exists();
    }

    public function paginatePackages(int $perPage, array $filters, ?User $actor): LengthAwarePaginator
    {
        $query = ChangeInitiation::with(self::PACKAGE_LIST_RELATIONS);

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (isset($filters['field_id'])) {
            $query->where('field_id', $filters['field_id']);
        }

        $this->applyVisibilityScope($query, $actor);

        // The id tie-breaker keeps equal values stable across pages. `safeOrder`
        // re-checks the pair against the endpoint whitelist at the SQL
        // boundary: a caller that skips `resolveSort()` fails safe to the
        // default instead of injecting a column.
        ['sort' => $sort, 'direction' => $direction] = SortsLists::safeOrder(
            $filters,
            ['status'],
            'created_at',
            'desc',
        );
        $query->orderBy($sort, $direction)->orderBy('id');

        return $query->paginate($perPage);
    }

    public function packageVisibleTo(int $id, User $actor): ?ChangeInitiation
    {
        $query = ChangeInitiation::with(self::PACKAGE_RELATIONS)->whereKey($id);

        $this->applyVisibilityScope($query, $actor);

        return $query->first();
    }

    public function transitionPackage(int $id, string $parentStatus, array $parentExtra = [], array $childExtra = []): void
    {
        if (! isset(self::CHILD_STATUS_MIRROR[$parentStatus])) {
            throw new ApiException("Unknown package status: {$parentStatus}", 422);
        }

        DB::transaction(function () use ($id, $parentStatus, $parentExtra, $childExtra) {
            // Row lock: two concurrent approve/reject calls must not both pass
            // the state check. The loser re-reads the committed status and 422s.
            $parent = ChangeInitiation::lockForUpdate()->findOrFail($id);

            $current = $parent->status;
            $allowed = self::ALLOWED_TRANSITIONS[$current] ?? [];
            if (! in_array($parentStatus, $allowed, true)) {
                throw new ApiException(
                    "Cannot transition package from '{$current}' to '{$parentStatus}'",
                    422,
                );
            }

            // State columns are not $fillable: forceFill keeps them writable
            // from this single, guarded transition path only.
            $parent->forceFill(array_merge($parentExtra, ['status' => $parentStatus]))->save();

            $impl = $parent->implementation;
            if ($impl) {
                $impl->forceFill(array_merge($childExtra, [
                    'status' => self::CHILD_STATUS_MIRROR[$parentStatus],
                ]))->save();
            }
        });
    }

    public function deletePackage(int $id): void
    {
        DB::transaction(function () use ($id) {
            $parent = ChangeInitiation::findOrFail($id);
            $impl = $parent->implementation;

            if ($impl) {
                // Attachments have no soft-delete; hard-delete rows only.
                $impl->attachments()->delete();
                $impl->delete();
            }

            $parent->delete();
        });
    }

    public function addAttachments(int $implementationId, array $paths): void
    {
        if (empty($paths)) {
            return;
        }

        DB::transaction(function () use ($implementationId, $paths) {
            $sortOrder = ChangeImplementationAttachment::where('change_implementation_id', $implementationId)->count();
            $now = now();

            $rows = [];
            foreach ($paths as $path) {
                $rows[] = [
                    'change_implementation_id' => $implementationId,
                    'path' => $path,
                    'sort_order' => $sortOrder++,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            // One INSERT for N files: sort_order is computed once above.
            ChangeImplementationAttachment::insert($rows);
        });
    }

    public function deleteAttachment(ChangeImplementationAttachment $attachment): void
    {
        DB::transaction(function () use ($attachment) {
            $attachment->delete();

            // The row was written by `$file->store('change-attachments')`,
            // but the DB value is still untrusted (PrivateMediaPath treats it
            // so on every read). Deleting DESTROYS bytes, so the path must be
            // contained AND scoped to this directory: a tampered row pointing
            // at `signatures/...` or `../` must not be actionable, while the
            // row itself is still removed (the file is left for an operator).
            // The rejection is LOUD: a path outside change-attachments/ on a
            // row being deleted is the fingerprint of tampering, and the row
            // (the only record of the attempt) disappears with the request.
            if (! PrivateMediaPath::scoped($attachment->path, self::ATTACHMENT_DIRECTORY)) {
                // `path` is an untrusted DB value: control characters would be
                // re-expanded by Monolog's inline formatter and let a tampered
                // row forge surrounding log lines (CWE-117). One-line-encode.
                Log::warning('change.attachment.delete.skipped_tampered_path', [
                    'attachment_id' => $attachment->id,
                    'path' => addcslashes($attachment->path, "\0..\37\\"),
                ]);

                return;
            }

            // Evidence may predate the private-disk cutover and live on the
            // public disk; clearing only one disk would leave a readable copy.
            // Both disks are non-throwing: a failed unlink is silent, so a
            // stranded private copy must be surfaced to the operator instead
            // of disappearing behind a 204.
            $localGone = Storage::disk('local')->delete($attachment->path);
            Storage::disk('public')->delete($attachment->path);

            if (! $localGone) {
                Log::warning('change.attachment.delete.unremovable_file', [
                    'attachment_id' => $attachment->id,
                    'path' => addcslashes($attachment->path, "\0..\37\\"),
                ]);
            }
        });
    }

    /**
     * Single definition of package visibility, shared by paginatePackages and
     * packageVisibleTo: admin = all, kepala_tim/kepala_bidang = same team,
     * staf/default = own; kepala_* with a null team is denied by default.
     */
    private function applyVisibilityScope(Builder $query, ?User $actor): void
    {
        if (! $actor || $actor->hasRole(Roles::ADMIN)) {
            return;
        }

        if ($actor->hasAnyRole([Roles::KEPALA_TIM, Roles::KEPALA_BIDANG])) {
            // Team scope; null team sees nothing (deny-by-default).
            $actor->team_id === null
                ? $query->whereRaw('false')
                : $query->whereHas('initiator', fn ($q) => $q->where('team_id', $actor->team_id));

            return;
        }

        // staf / default: own packages only
        $query->where('initiator_id', $actor->id);
    }
}
