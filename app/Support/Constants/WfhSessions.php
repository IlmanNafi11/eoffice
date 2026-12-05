<?php

namespace App\Support\Constants;

use App\Models\Setting;

/**
 * The WFH attendance session list (`Setting wfh_sessions`).
 *
 * Five call sites inlined the same `['pagi', 'siang', 'sore']` default
 * (attendance form, request rule, dashboard card, PDF data, monitoring
 * detail). They must never disagree on which sessions exist — a narrowed
 * setting read by four call sites and stale in the fifth was exactly the
 * class of drift `FieldLeadership` was extracted for (ship review #53).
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
