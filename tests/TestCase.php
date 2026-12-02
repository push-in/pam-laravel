<?php

declare(strict_types=1);

namespace Pam\Laravel\Tests;

use Illuminate\Foundation\Application;
use Orchestra\Testbench\TestCase as Testbench;
use Pam\Laravel\PamServiceProvider;
use RuntimeException;

abstract class TestCase extends Testbench
{
    private ?string $scratch = null;

    /** @param Application $app */
    protected function getPackageProviders($app): array
    {
        return [PamServiceProvider::class];
    }

    /** @param Application $app */
    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $connection = config('database.default');
        $database = config("database.connections.{$connection}.database");
        if (config("database.connections.{$connection}.driver") !== 'sqlite' || $database !== ':memory:') {
            throw new RuntimeException('Refusing to run: tests require the in-memory SQLite connection.');
        }
    }

    protected function tearDown(): void
    {
        if ($this->scratch !== null) {
            exec('rm -rf '.escapeshellarg($this->scratch));
            $this->scratch = null;
        }
        parent::tearDown();
    }

    protected function scratch(): string
    {
        if ($this->scratch === null) {
            $base = rtrim(sys_get_temp_dir(), '/').'/pam-laravel-tests-'.bin2hex(random_bytes(6));
            if (!mkdir($base, 0700, true)) {
                throw new RuntimeException("Unable to create {$base}.");
            }
            $this->scratch = (string) realpath($base);
        }

        return $this->scratch;
    }
}
