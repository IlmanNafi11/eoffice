<?php

namespace Tests;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    protected function setUp(): void
    {
        parent::setUp();

        /*
         * Evidence disks are faked for the whole suite. Without this, every
         * upload/signature test leaks bytes into the real storage/app (hundreds
         * of junk files per run), polluting operator data and making
         * `media:migrate-private --dry-run` report residue that is only test
         * debris. A test that fakes a disk again stays green: re-faking is a
         * no-op fresh config anyway.
         */
        Storage::fake('local');
        Storage::fake('public');

        /*
         * The throttle buckets (`auth` 5/min, the `api` group 60/min) live in
         * the in-process array cache and ACCUMULATE across tests in one PHPUnit
         * process. Any class that hammers login or /verify then poisons an
         * unrelated later class with 429s — the suite color depended on file
         * order. Flush per test so isolation never depends on ordering
         * (RoutePermissionContractTest already did this locally).
         */
        Cache::flush();

        /*
         * Setting memoizes a static per-process cache that outlives a
         * RefreshDatabase rollback: a test that set wfh_allowed_days = []
         * (fail-closed workday windows) poisoned every later test reading the
         * setting through the stale entry. Reset it with the rest of the
         * per-test state so isolation never depends on file order.
         */
        Setting::flushCache();
    }

    /**
     * Give a user a real signature file on the private disk so PDF export can
     * resolve it (signature_path may otherwise be null in tests).
     */
    protected function setUserSignature(User $user): User
    {
        $path = "signatures/{$user->id}-".uniqid().'.png';

        // Writing through the disk (not file_put_contents on a hardcoded
        // storage_path) keeps this correct whether a test fakes the `local`
        // disk or not — and never leaks bytes into a real deployment's
        // storage/app during a suite run.
        // Valid PNG bytes (1×1): the stream endpoint declares the MIME from
        // the bytes, not the extension (ship review #46), so a fixture must
        // be a decodable image for Content-Type assertions to hold.
        Storage::disk('local')->put($path, base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8//8/AwAF/gL+py1OSwAAAABJRU5ErkJggg==',
        ));

        $user->update(['signature_path' => $path]);

        return $user->fresh();
    }
}
