<?php

namespace App\Support\Organization;

use App\Models\User;
use App\Support\Constants\Roles;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

/**
 * The write-side twin of `indexForField`'s read scoping: a user a caller may
 * assign must also be a user that caller may SEE.
 *
 * Ship review #27 (security Medium #1): the pickers were scoped to the caller's
 * field, but `POST /organization/teams`, `PUT /organization/teams/{team}`,
 * `PUT /organization/field` and `POST /organization/teams/{team}/members` were
 * not. A kepala bidang could therefore name a live admin from another bidang as
 * their team leader — `TeamMembershipService::assign()` then silently pulled the
 * victim into the attacker's team. Read scoping without write scoping is not a
 * boundary.
 *
 * Unrestricted callers (`user.manage`, i.e. admins and delegation holders) keep
 * the old full-directory behaviour; everyone else is scoped to the field they
 * head, else the field of their own team — the same resolution
 * `FieldLeadership::ledFieldId()` already uses for the WFH dashboards. A scoped
 * caller who resolves to no field at all can assign nobody: falling back to
 * "unrestricted" would turn an empty scope into full access.
 */
final class ScopedLiveUserRule
{
    /** Rule for a caller allowed to touch every user. */
    public static function unrestricted(): Exists
    {
        return Rule::exists('users', 'id')
            ->whereNull('deleted_at')
            ->where('is_active', true);
    }

    /** Rule for a caller scoped to one field; no field means no candidate. */
    public static function forField(?int $fieldId): Exists
    {
        $rule = self::unrestricted();

        if ($fieldId === null) {
            // No field resolved: the scope is empty, and an empty scope must
            // match nobody — never degrade to "everyone". User ids start at 1,
            // so `id = 0` is the always-false predicate the Exists rule accepts.
            return $rule->where('id', 0);
        }

        return $rule->whereIn('team_id', function ($sub) use ($fieldId): void {
            $sub->select('id')->from('teams')->where('field_id', $fieldId);
        });
    }

    /** The rule matching the caller's own write scope. */
    public static function forActor(User $actor): Exists
    {
        if ($actor->hasRole(Roles::ADMIN) || $actor->can('user.manage')) {
            return self::unrestricted();
        }

        return self::forField(FieldLeadership::ledFieldId($actor));
    }
}
