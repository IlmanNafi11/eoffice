<?php

namespace Tests\Feature\Support\Import;

use App\Models\Field;
use App\Models\Team;
use App\Support\Import\UserImport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

/**
 * Unknown team wording (plan Task 12): the row is skipped, the message tells
 * the admin to create the team first, and the valid rows still import.
 */
class UserImportUnknownTeamTest extends TestCase
{
    use RefreshDatabase;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('db:seed', ['--class' => 'RolePermissionSeeder']);
        $this->artisan('db:seed', ['--class' => 'SettingsSeeder']);

        $field = Field::create(['name' => 'Bidang Test']);
        Team::create(['field_id' => $field->id, 'name' => 'Tim Test']);

        $this->file = tempnam(sys_get_temp_dir(), 'unknown-team').'.csv';
        file_put_contents($this->file, "nama,nip,email,role,tim\n"
            ."User Tanpa Tim,0000000401,tanpateam@test.com,staf,Tim Hantu\n"
            ."User Valid,0000000402,valid@test.com,staf,Tim Test\n");
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    public function test_unknown_team_message_guides_admin_to_create_the_team_first(): void
    {
        $import = new UserImport;
        Excel::import($import, $this->file);

        $this->assertSame(
            ['Baris 2: Tim \'Tim Hantu\' tidak ditemukan — buat tim terlebih dahulu.'],
            $import->results['errors'],
        );
    }

    public function test_unknown_team_row_is_skipped_while_valid_rows_still_import(): void
    {
        $import = new UserImport;
        Excel::import($import, $this->file);

        $this->assertSame(1, $import->results['imported']);
        $this->assertSame(1, $import->results['skipped']);
        $this->assertDatabaseMissing('users', ['email' => 'tanpateam@test.com']);
        $this->assertDatabaseHas('users', ['email' => 'valid@test.com']);
    }

    /**
     * Ship review #26 R3: a soft-deleted team frees its name for a new team,
     * and the import must then resolve the NEW team — not the trashed one,
     * whose id no live row can point at.
     */
    public function test_recreated_team_name_resolves_to_the_new_live_team(): void
    {
        $field = Field::first();
        Team::create(['field_id' => $field->id, 'name' => 'Tim Arsip'])->delete();
        $live = Team::create(['field_id' => $field->id, 'name' => 'Tim Arsip']);

        $file = tempnam(sys_get_temp_dir(), 'recreated-team').'.csv';
        file_put_contents($file, "nama,nip,email,role,tim\n"
            ."User Recreate,0000000403,recreate@test.com,staf,Tim Arsip\n");

        try {
            $import = new UserImport;
            Excel::import($import, $file);
        } finally {
            @unlink($file);
        }

        $this->assertSame(1, $import->results['imported']);
        $this->assertDatabaseHas('users', ['email' => 'recreate@test.com', 'team_id' => $live->id]);
    }

    /**
     * The admin guide is "create the team first", so a trashed team with no
     * live replacement must still skip the row: resolving a deleted team id
     * would attach the user to a team nobody can manage.
     */
    public function test_name_of_soft_deleted_team_is_still_reported_as_unknown(): void
    {
        $field = Field::first();
        Team::create(['field_id' => $field->id, 'name' => 'Tim Terhapus'])->delete();

        $file = tempnam(sys_get_temp_dir(), 'trashed-team').'.csv';
        file_put_contents($file, "nama,nip,email,role,tim\n"
            ."User Trashed,0000000404,trashed@test.com,staf,Tim Terhapus\n");

        try {
            $import = new UserImport;
            Excel::import($import, $file);
        } finally {
            @unlink($file);
        }

        $this->assertSame(0, $import->results['imported']);
        $this->assertSame(
            ['Baris 2: Tim \'Tim Terhapus\' tidak ditemukan — buat tim terlebih dahulu.'],
            $import->results['errors'],
        );
        $this->assertDatabaseMissing('users', ['email' => 'trashed@test.com']);
    }
}
