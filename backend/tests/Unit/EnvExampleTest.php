<?php

namespace Tests\Unit;

use Dotenv\Dotenv;
use PHPUnit\Framework\TestCase;

/** People copy the example file to servers, so its values must be safe there. */
class EnvExampleTest extends TestCase
{
    public function test_the_example_configuration_is_safe_for_a_server(): void
    {
        $env = Dotenv::parse(file_get_contents(dirname(__DIR__, 2).'/.env.example'));

        $this->assertSame('production', $env['APP_ENV']);
        $this->assertSame('false', $env['APP_DEBUG']);
    }
}
