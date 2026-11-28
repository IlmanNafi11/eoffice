<?php

namespace App\Support\Organization;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\DB;

/**
 * "This id refers to a live, active user" — one rule for every picker-backed
 * field (`leader_id`, `head_id`, `user_ids.*`).
 *
 * Ship review #26: each request used a bare `Rule::exists('users','id')`,
 * which matches soft-deleted rows; assigning one silently no-ops through the
 * SoftDeletes-scoped membership query while `leader_id`/`head_id` still gets
 * written — breaking the leader ∈ member invariant and leaving an inactive
 * account leading an active team. `Rule::exists` cannot compose a
 * `deleted_at` and an `is_active` predicate with a custom message, hence a
 * dedicated rule.
 */
class LiveUserRule implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $exists = DB::table('users')
            ->where('id', $value)
            ->whereNull('deleted_at')
            ->where('is_active', true)
            ->exists();

        if (! $exists) {
            $fail('Pengguna yang dipilih tidak tersedia (nonaktif atau tidak ada).');
        }
    }
}
