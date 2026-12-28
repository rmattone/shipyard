<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Services\NginxService;
use App\Services\SSHService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Deleting a Node.js app with its files stops its PM2 process. The app name is
 * free text, so the generated command is run in a real shell against a stub
 * pm2 that records its arguments.
 */
class Pm2RemovalShellSafetyTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<int, array<int, string>> arguments of every "pm2 delete" call */
    private function deleteAppNamed(string $name, string $dir): array
    {
        $commands = [];
        $this->mock(NginxService::class)->shouldReceive('remove')->andReturn(true);
        $this->mock(SSHService::class, function ($mock) use (&$commands) {
            $mock->shouldReceive('connect')->andReturnSelf();
            $mock->shouldReceive('disconnect');
            $mock->shouldReceive('execute')->andReturnUsing(function (string $command) use (&$commands) {
                $commands[] = $command;

                return ['output' => '', 'exit_code' => 0, 'success' => true];
            });
        });

        $user = $this->createOrgUser();
        $app = Application::factory()->create(['type' => 'nodejs', 'name' => $name]);
        $this->actingAs($user)->deleteJson("/api/applications/{$app->id}?delete_files=1")->assertNoContent();

        // One line per call, arguments separated by a unit separator.
        file_put_contents("{$dir}/pm2", "#!/bin/sh\nfor a in \"\$@\"; do printf '%s\\037' \"\$a\" >> '{$dir}/calls'; done; echo >> '{$dir}/calls'\n");
        chmod("{$dir}/pm2", 0755);
        foreach (array_filter($commands, fn ($c) => str_starts_with($c, 'pm2 ')) as $command) {
            exec('cd '.escapeshellarg($dir).' && PATH='.escapeshellarg($dir).':$PATH sh -c '.escapeshellarg($command));
        }

        $calls = array_map(
            fn ($line) => explode("\x1f", rtrim($line, "\x1f")),
            is_file("{$dir}/calls") ? file("{$dir}/calls", FILE_IGNORE_NEW_LINES) : []
        );

        return array_values(array_filter($calls, fn ($call) => $call[0] === 'delete'));
    }

    public static function names(): array
    {
        return [
            'plain' => ['shop', 'shop'],
            'spaces' => ['My Shop', 'my-shop'],
            'shell characters' => ['shop; touch injected #', 'shop-touch-injected'],
            'substitution' => ['$(touch injected) `touch injected`', 'touch-injected-touch-injected'],
            'quote' => ["shop' && touch injected '", 'shop-touch-injected'],
            'option prefix' => ['--force', 'force'],
            'every process' => ['All', null],
            'process id' => ['0', null],
            'nothing usable' => ['***', null],
        ];
    }

    #[DataProvider('names')]
    public function test_exactly_one_literal_name_reaches_pm2(string $name, ?string $expected): void
    {
        $dir = sys_get_temp_dir().'/pm2-'.uniqid();
        mkdir($dir);

        try {
            $calls = $this->deleteAppNamed($name, $dir);

            $this->assertSame($expected === null ? [] : [['delete', $expected]], $calls);
            $this->assertFileDoesNotExist("{$dir}/injected");
        } finally {
            array_map('unlink', glob("{$dir}/*"));
            rmdir($dir);
        }
    }
}
