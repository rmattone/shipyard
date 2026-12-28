<?php

namespace Tests\Feature;

use App\Models\BackupRun;
use App\Models\Database;
use App\Models\Organization;
use App\Models\Server;
use App\Support\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** List, detail and stream of a restore agree on who may read its log. */
class DatabaseRestoreVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private const LOG = 'fake restore log line';

    private const SAFETY_DUMP = '/var/backups/shipyard/fake-safety.dump';

    public static function roles(): array
    {
        return [
            'member' => [Organization::ROLE_MEMBER, false],
            'admin' => [Organization::ROLE_ADMIN, true],
            'owner' => [Organization::ROLE_OWNER, true],
        ];
    }

    #[DataProvider('roles')]
    public function test_only_admins_read_the_log_and_the_paths(string $role, bool $sees): void
    {
        $user = $this->createOrgUser($role);
        $server = Server::factory()->create();
        $database = Database::factory()->create(['server_id' => $server->id]);
        $run = BackupRun::factory()->create([
            'database_id' => $database->id,
            'user_id' => $user->id,
            'kind' => BackupRun::KIND_RESTORE,
            'status' => 'success',
            'database_name' => 'shop',
            's3_key' => 'fake/s3/key.sql.gz',
            'original_filename' => 'fake-upload-name.sql',
            'log' => self::LOG.' '.self::SAFETY_DUMP,
            'safety_dump_path' => self::SAFETY_DUMP,
        ]);

        $list = $this->actingAs($user)
            ->getJson("/api/servers/{$server->id}/databases/{$database->id}/restores")
            ->assertOk()
            ->assertJsonPath('data.0.status', 'success')
            ->assertJsonPath('data.0.database_name', 'shop')
            ->assertJsonPath('data.0.user.name', $user->name);
        $detail = $this->getJson("/api/backup-runs/{$run->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $run->id)
            ->assertJsonPath('data.user.name', $user->name);

        foreach ([$list->json('data.0'), $detail->json('data')] as $json) {
            foreach (['log', 'safety_dump_path', 's3_key', 'original_filename'] as $field) {
                $this->assertSame($sees, array_key_exists($field, $json), $field);
            }
            // The encoder escapes slashes, so compare the decoded values.
            $text = print_r($json, true);
            $this->assertSame($sees, str_contains($text, self::LOG));
            $this->assertSame($sees, str_contains($text, self::SAFETY_DUMP));
            $this->assertArrayNotHasKey('upload_path', $json);
        }

        CurrentOrganization::forget();
        $this->get($this->streamUrl($user, 'backup-runs', $run->id))->assertStatus($sees ? 200 : 403);
    }
}
