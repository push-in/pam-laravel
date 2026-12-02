<?php

declare(strict_types=1);

namespace Pam\Laravel\Tests;

use RuntimeException;

final class DeployCommandTest extends TestCase
{
    /** @var resource|null */
    private $master = null;

    protected function tearDown(): void
    {
        if (is_resource($this->master)) {
            proc_terminate($this->master);
            proc_close($this->master);
        }
        $this->master = null;
        parent::tearDown();
    }

    public function test_local_deploy_activates_the_release_and_reloads_the_running_cluster(): void
    {
        [$first, $second] = $this->releases();
        $marker = $this->startMaster();

        $this->artisan('pam:deploy', ['destination' => $second, '--local' => true])
            ->expectsOutputToContain("Active release: {$second}")
            ->expectsOutputToContain('Reloaded the PAM cluster')
            ->assertExitCode(0);

        self::assertSame($second, realpath($this->scratch().'/current'));
        $this->assertReloads($marker, 1);

        $this->artisan('pam:deploy', ['--local' => true, '--rollback' => true])
            ->expectsOutputToContain("Active release: {$first}")
            ->expectsOutputToContain('Reloaded the PAM cluster')
            ->assertExitCode(0);
        self::assertSame($first, realpath($this->scratch().'/current'));
        $this->assertReloads($marker, 2);
    }

    public function test_failed_readiness_restores_the_previous_release_and_reloads_it(): void
    {
        [$first, $second] = $this->releases();
        $marker = $this->startMaster();
        config()->set('pam.deploy.readiness_url', 'http://127.0.0.1:9/ready');
        config()->set('pam.deploy.readiness_timeout_seconds', 1);

        $this->artisan('pam:deploy', ['destination' => $second, '--local' => true])
            ->expectsOutputToContain('Readiness failed; restored '.$first)
            ->assertExitCode(1);

        self::assertSame($first, realpath($this->scratch().'/current'));
        $this->assertReloads($marker, 2);
    }

    public function test_local_deploy_says_so_when_no_cluster_is_running(): void
    {
        [, $second] = $this->releases();

        $this->artisan('pam:deploy', ['destination' => $second, '--local' => true])
            ->expectsOutputToContain('no running PAM cluster was reloaded')
            ->assertExitCode(0);
        self::assertSame($second, realpath($this->scratch().'/current'));
    }

    public function test_local_deploy_refuses_to_fake_a_reload_when_the_master_pinned_a_release(): void
    {
        [$first, $second] = $this->releases();
        touch($first.'/pam.php');
        $marker = $this->startMaster($first.'/pam.php');

        $this->artisan('pam:deploy', ['destination' => $second, '--local' => true])
            ->expectsOutputToContain("booted its entry script from {$first}")
            ->expectsOutputToContain('restart the PAM cluster to serve it')
            ->assertExitCode(1);

        self::assertSame($second, realpath($this->scratch().'/current'));
        $this->assertReloads($marker, 0);
    }

    public function test_reload_command_reloads_a_master_booted_from_the_active_release(): void
    {
        [$first] = $this->releases();
        touch($first.'/pam.php');
        $marker = $this->startMaster($first.'/pam.php');

        $this->artisan('pam:reload')->expectsOutputToContain('Reloaded the PAM cluster')->assertExitCode(0);
        $this->assertReloads($marker, 1);
    }

    public function test_reload_command_signals_the_master(): void
    {
        $this->releases();
        $marker = $this->startMaster();

        $this->artisan('pam:reload')->expectsOutputToContain('Reloaded the PAM cluster')->assertExitCode(0);
        $this->assertReloads($marker, 1);
    }

    /** @return array{0: string, 1: string} */
    private function releases(): array
    {
        $root = $this->scratch().'/releases';
        $releases = [];
        foreach (['20260101-000000', '20260102-000000'] as $name) {
            mkdir("{$root}/{$name}", 0700, true);
            touch("{$root}/{$name}/artisan");
            touch("{$root}/{$name}/composer.lock");
            $releases[] = (string) realpath("{$root}/{$name}");
        }
        symlink($releases[0], $this->scratch().'/current');
        config()->set('pam.deploy.root', $root);
        config()->set('pam.deploy.current', $this->scratch().'/current');
        config()->set('pam.deploy.binary', 'true');
        config()->set('pam.deploy.migrate', false);
        config()->set('pam.deploy.readiness_url', '');
        config()->set('pam.deploy.master_state', $this->scratch().'/master.json');
        config()->set('pam.deploy.reload_process', '');
        file_put_contents($root.'/.pam-previous', $releases[0]);

        return [$releases[0], $releases[1]];
    }

    private function startMaster(string $entry = ''): string
    {
        $marker = $this->scratch().'/reloads.log';
        $process = proc_open(
            [PHP_BINARY, __DIR__.'/Fixtures/fake-master.php', $marker, $entry],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start the fake master.');
        }
        $this->master = $process;
        $pid = proc_get_status($process)['pid'];
        usleep(300_000);
        $stat = (string) file_get_contents("/proc/{$pid}/stat");
        $fields = preg_split('/\s+/', substr($stat, (int) strrpos($stat, ') ') + 2));
        file_put_contents($this->scratch().'/master.json', json_encode([
            'version' => 1,
            'pid' => $pid,
            'processStart' => (int) ($fields[19] ?? 0),
            'workers' => 1,
            'adminAddress' => null,
            'startedAtMillis' => 0,
        ], JSON_THROW_ON_ERROR));

        return $marker;
    }

    private function assertReloads(string $marker, int $expected): void
    {
        $deadline = microtime(true) + ($expected === 0 ? 0.5 : 3);
        do {
            $count = substr_count((string) @file_get_contents($marker), 'reload');
            if ($expected > 0 && $count >= $expected) {
                break;
            }
            usleep(50_000);
        } while (microtime(true) < $deadline);
        self::assertSame($expected, $count);
    }
}
