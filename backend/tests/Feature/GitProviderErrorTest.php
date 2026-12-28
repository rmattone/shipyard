<?php

namespace Tests\Feature;

use App\Exceptions\GitProviderException;
use App\Models\GitProvider;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GitProviderErrorTest extends TestCase
{
    use RefreshDatabase;

    private const MARKER = 'INTERNAL-DIAGNOSTIC-10.0.0.7';

    private User $user;

    /** @var array<int, string> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = $this->createOrgUser();
        Event::listen(function (MessageLogged $event) {
            $this->logged[] = $event->message.json_encode($event->context);
        });
    }

    public static function requests(): array
    {
        $requests = [];
        foreach (['gitlab', 'github', 'bitbucket'] as $type) {
            $requests["{$type} test"] = [$type, 'POST', 'test', 'message'];
            $requests["{$type} repositories"] = [$type, 'GET', 'repositories', 'error'];
            $requests["{$type} repository search"] = [$type, 'GET', 'repositories?search=shop', 'error'];
            $requests["{$type} branches"] = [$type, 'GET', 'branches?repository=team/shop', 'error'];
        }

        return $requests;
    }

    #[DataProvider('requests')]
    public function test_the_answer_of_the_provider_is_not_passed_on(string $type, string $method, string $path, string $field): void
    {
        $bodies = [
            '<html><body>nginx/1.2 upstream '.self::MARKER.'</body></html>',
            ['message' => self::MARKER, 'error' => ['message' => self::MARKER]],
        ];

        foreach ($bodies as $body) {
            Http::swap(new Factory);
            Http::fake(['*' => Http::response($body, 502)]);

            $response = $this->request($type, $method, $path)->assertUnprocessable();

            $this->assertStringNotContainsString(self::MARKER, $response->getContent());
            $this->assertStringContainsString('Try again later', $response->json($field));
        }

        $this->assertStringNotContainsString(self::MARKER, implode($this->logged));
        $this->assertStringContainsString('"status":502', implode($this->logged));
    }

    #[DataProvider('statuses')]
    public function test_the_message_says_what_to_do(int $status, array $headers, string $expected): void
    {
        Http::fake(['*' => Http::response(self::MARKER, $status, $headers)]);

        $message = $this->request('github', 'POST', 'test')->assertUnprocessable()->json('message');

        $this->assertStringContainsString($expected, $message);
        $this->assertStringNotContainsString(self::MARKER, $message);
    }

    public static function statuses(): array
    {
        return [
            'credentials' => [401, [], 'access token is correct'],
            'permissions' => [403, [], 'required permissions'],
            'rate limit' => [403, ['X-RateLimit-Remaining' => '0'], 'Wait a few minutes'],
            'too many requests' => [429, [], 'Wait a few minutes'],
            'not found' => [404, [], 'Check the host address'],
            'other' => [418, [], 'unexpected answer (HTTP 418)'],
        ];
    }

    public function test_a_connection_failure_does_not_show_the_contacted_address(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 7: Failed to connect to '.self::MARKER));

        $response = $this->request('gitlab', 'POST', 'test')->assertUnprocessable();

        $this->assertStringNotContainsString(self::MARKER, $response->getContent());
        $this->assertStringContainsString('could not be reached', $response->json('message'));
    }

    public function test_ssh_output_is_replaced_by_a_reason(): void
    {
        $provider = GitProvider::factory()->create();

        $refused = GitProviderException::sshFailed($provider, 255, 'connect to host '.self::MARKER.' port 22: Connection refused');
        $unknown = GitProviderException::sshFailed($provider, 255, self::MARKER);

        $this->assertStringContainsString('refused the connection', $refused->getMessage());
        $this->assertStringNotContainsString(self::MARKER, $refused->getMessage().$unknown->getMessage().implode($this->logged));
    }

    private function request(string $type, string $method, string $path)
    {
        $provider = GitProvider::factory()->create([
            'type' => $type,
            'host' => null,
            'username' => 'someone',
        ]);

        return $this->actingAs($this->user)->json($method, "/api/git-providers/{$provider->id}/{$path}");
    }
}
