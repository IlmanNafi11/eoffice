<?php

namespace Tests\Unit\Support\Signature;

use App\Support\Signature\SignaturePath;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SignaturePathTest extends TestCase
{
    public function test_resolve_returns_empty_string_for_null(): void
    {
        $this->assertSame('', SignaturePath::resolve(null));
    }

    public function test_resolve_returns_the_private_disk_path_for_an_existing_file(): void
    {
        // Resolved through the `local` disk (faked in tests), never a
        // hardcoded storage_path, so a config change cannot drift silently.
        // Since ship review #44 resolve() demands an existing, contained
        // file: realpath containment refuses an in-root symlink escape, and
        // a missing file resolves to '' like any other unreadable pointer.
        $relative = 'signatures/'.uniqid('probe-', true).'.png';
        Storage::disk('local')->put($relative, 'x');

        $resolved = SignaturePath::resolve($relative);

        $this->assertSame(Storage::disk('local')->path($relative), $resolved);
        $this->assertStringNotContainsString('public', $resolved);
    }

    public function test_resolve_returns_empty_string_for_a_missing_file(): void
    {
        // The "callers do their own is_file" contract now reads '' for a
        // missing path (realpath is false), which is already every caller's
        // no-file signal.
        $this->assertSame('', SignaturePath::resolve('signatures/does-not-exist.png'));
    }

    public function test_exists_returns_false_for_null(): void
    {
        $this->assertFalse(SignaturePath::exists(null));
    }

    public function test_exists_returns_false_for_missing_file(): void
    {
        $this->assertFalse(SignaturePath::exists('signatures/does-not-exist.png'));
    }

    public function test_exists_returns_true_for_present_file(): void
    {
        $relative = 'signatures/'.uniqid('probe-', true).'.png';
        Storage::disk('local')->put($relative, 'x');

        $this->assertTrue(SignaturePath::exists($relative));
    }

    public function test_scoped_accepts_a_path_inside_the_signature_directory(): void
    {
        $relative = 'signatures/'.uniqid('probe-', true).'.png';
        Storage::disk('local')->put($relative, 'x');

        $this->assertTrue(SignaturePath::scoped($relative));
    }

    public function test_scoped_rejects_a_prefix_sibling_directory(): void
    {
        // `signatures-evil/` starts with the bare string `signatures` but is
        // a sibling directory: the trailing separator in the shared prefix
        // predicate is what refuses it (ship review #44 — untested until the
        // photo twin landed).
        Storage::disk('local')->put('signatures-evil/7-abc.png', 'x');

        $this->assertFalse(SignaturePath::scoped('signatures-evil/7-abc.png'));
        $this->assertFalse(SignaturePath::owned(7, 'signatures-evil/7-abc.png'));
    }

    public function test_scoped_rejects_a_sibling_directory_path(): void
    {
        Storage::disk('local')->put('profile-photos/other.png', 'x');

        $this->assertFalse(SignaturePath::scoped('profile-photos/other.png'));
    }

    public function test_scoped_rejects_null(): void
    {
        $this->assertFalse(SignaturePath::scoped(null));
    }

    public function test_resolve_rejects_a_symlink_that_escapes_the_signature_directory(): void
    {
        // resolve() only enforces the disk root, so it honours an in-root
        // symlink; that is exactly how a tampered row could stream a sibling
        // private file into a PDF (ship review #44 Low). realpath containment
        // must refuse it, while a plain inside file still resolves.
        $relative = 'signatures/escape-'.uniqid('', true).'.png';
        $absolute = Storage::disk('local')->path($relative);
        if (! is_dir(dirname($absolute))) {
            mkdir(dirname($absolute), 0777, true);
        }
        $sibling = Storage::disk('local')->path('profile-photos/'.uniqid('victim-', true).'.png');
        if (! is_dir(dirname($sibling))) {
            mkdir(dirname($sibling), 0777, true);
        }
        file_put_contents($sibling, 'RAHASIA');
        symlink($sibling, $absolute);

        try {
            $this->assertSame('', SignaturePath::resolve($relative));
        } finally {
            @unlink($absolute);
            @unlink($sibling);
        }
    }

    public function test_scoped_rejects_an_uncontained_path(): void
    {
        $this->assertFalse(SignaturePath::scoped('../signatures/1.png'));
    }

    public function test_owned_accepts_the_owners_unique_filename(): void
    {
        $relative = 'signatures/7-'.uniqid('', true).'.png';
        Storage::disk('local')->put($relative, 'x');

        $this->assertTrue(SignaturePath::owned(7, $relative));
    }

    public function test_owned_rejects_another_users_file(): void
    {
        $relative = 'signatures/999-victim.png';
        Storage::disk('local')->put($relative, 'x');

        $this->assertFalse(SignaturePath::owned(7, $relative));
    }

    public function test_owned_accepts_the_legacy_fixed_name(): void
    {
        // The pre-v6.18.0 scheme `signatures/{id}.png` is owned too: an
        // upload must be able to clean up the previous fixed-name file
        // instead of stranding it as an unprunable orphan (ship review #41).
        $relative = 'signatures/7.png';
        Storage::disk('local')->put($relative, 'x');

        $this->assertTrue(SignaturePath::owned(7, $relative));
    }

    public function test_owned_rejects_another_users_legacy_file(): void
    {
        // A legacy name is owned only by its own id: user 7 must never be
        // able to erase user 999's fixed-name file.
        $relative = 'signatures/999.png';
        Storage::disk('local')->put($relative, 'x');

        $this->assertFalse(SignaturePath::owned(7, $relative));
    }

    public function test_url_for_returns_null_for_missing_path_and_versioned_route_for_stored_path(): void
    {
        $this->assertNull(SignaturePath::urlFor(7, null));
        $this->assertNull(SignaturePath::urlFor(7, ''));

        // The token versions the URL: a stable per-user URL would leave the
        // frontend preview stale after a replace (ship review #46 R2). Same
        // scheme as the photo twin.
        $this->assertSame(
            route('signatures.show', ['user' => 7]).'?v=abc',
            SignaturePath::urlFor(7, 'signatures/7-abc.png'),
        );
        // Legacy fixed-name shape carries no token and falls back to the
        // basename, so the URL still changes when the file does.
        $this->assertSame(
            route('signatures.show', ['user' => 7]).'?v=7',
            SignaturePath::urlFor(7, 'signatures/7.png'),
        );
    }
}
