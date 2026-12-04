<?php

namespace Tests\Feature\Organization;

use App\Domains\Organization\Http\Resources\UserResource;
use App\Models\Field;
use App\Models\Team;
use App\Models\User;
use App\Support\ProfilePhoto\ProfilePhotoPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Profile photos are private identity images. Unlike signatures, no approval
 * flow needs them: only the owner and a user.manage holder may stream a file
 * or receive photo_url in a user payload (a kepala with wfh.monitoring.view
 * is deliberately still refused).
 */
class ProfilePhotoAccessTest extends TestCase
{
    use RefreshDatabase;

    private Field $field;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('db:seed', ['--class' => 'RolePermissionSeeder']);

        $this->field = Field::create(['name' => 'Bidang Foto']);
        $this->team = Team::create(['field_id' => $this->field->id, 'name' => 'Tim Foto']);
    }

    private function userInTeam(string $role): User
    {
        $user = User::factory()->create(['team_id' => $this->team->id]);
        $user->assignRole($role);

        return $user;
    }

    private function userWithPhoto(User $user): User
    {
        $path = 'profile-photos/'.$user->id.'-abc.png';
        Storage::disk('local')->put($path, 'FOTO-PRIVAT');
        $user->update(['photo_path' => $path]);

        return $user;
    }

    private function photoUrl(User $user): string
    {
        return '/api/profile-photos/'.$user->id;
    }

    public function test_owner_can_stream_own_photo_as_uncacheable_bytes(): void
    {
        $owner = $this->userWithPhoto($this->userInTeam('staf'));
        Sanctum::actingAs($owner);

        $response = $this->get($this->photoUrl($owner));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('FOTO-PRIVAT', $response->streamedContent());
        $cacheControl = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringNotContainsString('public', $cacheControl);
    }

    public function test_user_manager_can_stream_another_users_photo(): void
    {
        $owner = $this->userWithPhoto($this->userInTeam('staf'));
        $manager = $this->userInTeam('admin');
        Sanctum::actingAs($manager);

        $response = $this->get($this->photoUrl($owner));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('FOTO-PRIVAT', $response->streamedContent());
    }

    public function test_other_user_is_forbidden_even_when_file_exists(): void
    {
        $owner = $this->userWithPhoto($this->userInTeam('staf'));
        $colleague = $this->userInTeam('staf');
        Sanctum::actingAs($colleague);

        $this->getJson($this->photoUrl($owner))->assertForbidden();
    }

    public function test_kepala_with_monitoring_permission_is_still_forbidden(): void
    {
        $owner = $this->userWithPhoto($this->userInTeam('staf'));
        $kepala = $this->userInTeam('kepala_tim');
        $this->assertTrue($kepala->can('wfh.monitoring.view'));
        Sanctum::actingAs($kepala);

        $this->getJson($this->photoUrl($owner))->assertForbidden();
    }

    public function test_missing_file_returns_404_for_owner(): void
    {
        $owner = $this->userInTeam('staf');
        $owner->update(['photo_path' => 'profile-photos/missing.png']);
        Sanctum::actingAs($owner);

        $this->getJson($this->photoUrl($owner))->assertNotFound();
    }

    public function test_guest_cannot_stream_photo(): void
    {
        $owner = $this->userWithPhoto($this->userInTeam('staf'));

        $this->getJson($this->photoUrl($owner))->assertUnauthorized();
    }

    public function test_user_resource_hides_photo_url_from_unauthorized_viewer(): void
    {
        $owner = $this->userWithPhoto($this->userInTeam('staf'));
        $colleague = $this->userInTeam('staf');

        Sanctum::actingAs($owner);
        $self = $this->getJson('/api/profile')->assertOk()->json('data.photo_url');
        $this->assertNotNull($self);
        $this->assertSame(ProfilePhotoPath::urlFor($owner->id, $owner->fresh()->photo_path), $self);

        // /api/users is the lean picker projection and /admin/users requires
        // user.manage (which would make the viewer entitled to the URL).
        // Serialize the shared resource with a plain colleague as viewer to
        // pin the spec rule: no self, no user.manage → no URL.
        $this->assertFalse($colleague->can('user.manage'));
        $request = Request::create('/api/profile');
        $request->setUserResolver(fn () => $colleague);
        $payload = (new UserResource($owner))->resolve($request);

        $this->assertArrayHasKey('photo_url', $payload);
        $this->assertNull($payload['photo_url']);
    }

    public function test_user_manager_sees_photo_url_of_other_users(): void
    {
        $owner = $this->userWithPhoto($this->userInTeam('staf'));
        $manager = $this->userInTeam('admin');
        Sanctum::actingAs($manager);

        $this->getJson('/api/admin/users/'.$owner->id)
            ->assertOk()
            ->assertJsonPath('data.photo_url', ProfilePhotoPath::urlFor($owner->id, $owner->fresh()->photo_path));
    }

    public function test_stream_declares_mime_from_bytes_and_fails_closed_for_non_images(): void
    {
        $owner = $this->userInTeam('staf');
        $bytes = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFAAH/q842iQAAAABJRU5ErkJggg=='
        );
        Storage::disk('local')->put('profile-photos/'.$owner->id.'-abc.jpg', $bytes);
        $owner->update(['photo_path' => 'profile-photos/'.$owner->id.'-abc.jpg']);
        Sanctum::actingAs($owner);

        $this->get($this->photoUrl($owner))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png');

        Storage::disk('local')->put('profile-photos/'.$owner->id.'-abc.jpg', 'not-an-image');

        $this->get($this->photoUrl($owner))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/octet-stream');
    }

    public function test_owner_cannot_stream_another_users_photo_from_a_tampered_same_directory_pointer(): void
    {
        // Ship review #45/#46: delete/replace quarantine a tampered pointer
        // naming another user's file in the SAME flat directory; the read
        // path must gate on the same ownership predicate, or the row owner
        // streams the victim's identity image (proved 200 before the fix).
        $owner = $this->userInTeam('staf');
        $victim = $this->userInTeam('staf');
        Storage::disk('local')->put('profile-photos/'.$victim->id.'-secret.png', 'VICTIM-BYTES');
        $owner->update(['photo_path' => 'profile-photos/'.$victim->id.'-secret.png']);
        Sanctum::actingAs($owner->fresh());

        $this->getJson($this->photoUrl($owner))->assertNotFound();
    }
}
