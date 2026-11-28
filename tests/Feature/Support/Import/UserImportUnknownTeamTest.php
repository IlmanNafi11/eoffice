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
}
