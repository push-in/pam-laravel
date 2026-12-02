<?php

declare(strict_types=1);

namespace Pam\Laravel\Tests;

use Pam\Laravel\Services\ProcessSupervisor;

final class ProcessSupervisorTest extends TestCase
{
    public function test_up_does_not_leak_inherited_descriptors_into_managed_processes(): void
    {
        $directory = $this->scratch();
        file_put_contents($directory.'/pam.processes.json', json_encode([
            'processes' => ['sleeper' => ['command' => ['sleep', '30'], 'instances' => 1]],
        ], JSON_THROW_ON_ERROR));
        config()->set('pam.supervisor.manifest', $directory.'/pam.processes.json');
        config()->set('pam.supervisor.state_path', $directory.'/state');
        config()->set('pam.supervisor.log_path', $directory.'/logs');
        $supervisor = $this->app->make(ProcessSupervisor::class);

        // Stand-in for the stdout relay pipe an embedding runtime keeps open:
        // whoever reads the other end must see EOF once this process lets go.
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        [$held, $reader] = $pair;

        try {
            $started = microtime(true);
            $supervisor->start();
            self::assertLessThan(5.0, microtime(true) - $started);
            $pid = $supervisor->runningPid('sleeper');
            self::assertNotNull($pid);

            foreach ((array) scandir("/proc/{$pid}/fd") as $entry) {
                if (is_string($entry) && ctype_digit($entry)) {
                    $target = (string) @readlink("/proc/{$pid}/fd/{$entry}");
                    self::assertDoesNotMatchRegularExpression('/^(socket|pipe):/', $target, "fd {$entry} leaked into the managed process");
                }
            }

            fclose($held);
            $read = [$reader];
            $write = $except = null;
            self::assertSame(1, stream_select($read, $write, $except, 2), 'the managed process kept the inherited pipe open');
            self::assertSame('', (string) fread($reader, 1));
        } finally {
            $supervisor->stop();
            if (is_resource($held)) {
                fclose($held);
            }
            fclose($reader);
        }
        self::assertNull($supervisor->runningPid('sleeper'));
    }
}
