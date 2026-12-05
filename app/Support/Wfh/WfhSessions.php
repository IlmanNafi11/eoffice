<?php

namespace App\Support\Wfh;

use App\Models\Setting;

/**
 * The WFH attendance session list (`Setting wfh_sessions`).
 *
 * Every reader of the default used to inline the same list (attendance
 * form, request rules, dashboard card, PDF data, monitoring detail,
 * report creation). They must never disagree on which sessions exist — a
 * narrowed setting read by some call sites and stale in another was
 * exactly the class of drift `FieldLeadership` was extracted for (ship
 * review #53). `configured()` is the readers' source; `DEFAULT` is the
 * separate fixed universe the settings guard validates against.
 *
 * Lives under `Support\Wfh` (not `Support\Constants`): `configured()` reads
 * `Setting`, so this is a stateful reader, not a constant table.
 */
final class WfhSessions
{
    /** Default when the setting is absent; also the canonical order. */
    public const DEFAULT = ['pagi', 'siang', 'sore'];

    /**
     * The configured sessions, in configured order.
     *
     * @return list<string>
     */
    public static function configured(): array
    {
        return array_values((array) Setting::get('wfh_sessions', self::DEFAULT));
    }
}
