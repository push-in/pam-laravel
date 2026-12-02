<?php

declare(strict_types=1);

namespace Pam\Laravel\Tests;

use Illuminate\Support\Facades\Artisan;

final class StubsTest extends TestCase
{
    private const string STUBS = __DIR__.'/../stubs';

    public function test_deployment_stubs_configure_the_port_pam_php_reads(): void
    {
        foreach (['docker-compose.pam.yml', 'kubernetes.yaml', 'pam.service'] as $stub) {
            $contents = (string) file_get_contents(self::STUBS.'/'.$stub);
            self::assertMatchesRegularExpression('/PAM_PORT/', $contents, $stub);
            self::assertDoesNotMatchRegularExpression('/(?<![A-Z_])PORT\b/', $contents, $stub);
        }
    }

    public function test_forge_script_uses_only_real_commands(): void
    {
        $script = (string) file_get_contents(self::STUBS.'/forge-deploy.sh');
        $commands = array_keys(Artisan::all());
        $pamLines = 0;
        foreach (preg_split('/\R/', $script) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || str_starts_with($line, '$') || str_starts_with($line, 'cd ') || str_starts_with($line, 'set ')) {
                continue;
            }
            self::assertStringStartsWith('pam ', $line, "raw command in the Forge script: {$line}");
            $words = explode(' ', $line);
            self::assertContains($words[1], ['artisan', 'composer'], $line);
            if ($words[1] === 'artisan') {
                self::assertContains($words[2], $commands, $line);
            }
            ++$pamLines;
        }
        self::assertGreaterThan(3, $pamLines);
    }

    public function test_readme_only_documents_registered_artisan_commands(): void
    {
        $readme = (string) file_get_contents(__DIR__.'/../README.md');
        preg_match_all('/pam artisan (pam:[a-z-]+)/', $readme, $matches);
        self::assertNotEmpty($matches[1]);
        $commands = array_keys(Artisan::all());
        foreach (array_unique($matches[1]) as $command) {
            self::assertContains($command, $commands);
        }
        self::assertDoesNotMatchRegularExpression('/^pam (nightwatch|mcp|remote|autoscale|check-production|restart)\b/m', $readme);
    }

    public function test_compatibility_registry_ships_with_the_package(): void
    {
        $this->artisan('pam:compatibility', ['package' => 'laravel/framework', '--json' => true])
            ->expectsOutputToContain('"package": "laravel/framework"')
            ->assertExitCode(0);
    }
}
