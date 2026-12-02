<?php

declare(strict_types=1);

namespace Pam\Laravel\Console;

use Illuminate\Console\Command;
use Pam\Laravel\Enums\RemoteAction;
use Pam\Laravel\Services\AtomicDeployer;
use Pam\Laravel\Services\ClusterReloader;
use Pam\Laravel\Services\RemoteControlClient;
use Throwable;

final class DeployCommand extends Command
{
    protected $signature = 'pam:deploy {destination=production} {--rollback} {--local} {--release=}';
    protected $description = 'Deploy locally, to PAM Cloud, or through a Laravel Forge webhook';

    public function handle(AtomicDeployer $deployer, RemoteControlClient $remote, ClusterReloader $reloader): int
    {
        $argument = $this->argument('destination');
        $destination = is_string($argument) ? $argument : 'production';
        $local = $this->option('local') || is_dir($destination);
        try {
            if (!$local) {
                $parameters = [];
                $release = $this->option('release');
                if (is_string($release) && $release !== '') {
                    $parameters['release'] = $release;
                }
                $result = $remote->execute(
                    $this->option('rollback') ? RemoteAction::Rollback : RemoteAction::Deploy,
                    $destination,
                    $parameters,
                );
                $this->line((string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
                return self::SUCCESS;
            }
            if ($this->option('rollback')) {
                $active = $deployer->rollback();
                $this->info("Active release: {$active}");
                return $this->reload($reloader, null);
            }
            if (!is_dir($destination)) {
                $this->error('Local deployment requires an existing release directory.');
                return self::INVALID;
            }
            $deployer->prepare($destination);
            $active = $deployer->activate($destination);
            $this->info("Active release: {$active}");
            return $this->reload($reloader, $deployer);
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());
            return self::FAILURE;
        }
    }

    /** Reload the running cluster; roll the release back when the new generation is not ready. */
    private function reload(ClusterReloader $reloader, ?AtomicDeployer $deployer): int
    {
        $result = $reloader->reload();
        if (!$result->found) {
            $this->warn('The release is active but no running PAM cluster was reloaded. '.$result->message);
            return self::SUCCESS;
        }
        if ($result->ready) {
            $this->info($result->message);
            return self::SUCCESS;
        }
        $this->error($result->message);
        if ($result->restartRequired) {
            $this->error('The release is active; restart the PAM cluster to serve it.');
            return self::FAILURE;
        }
        if ($deployer !== null) {
            $restored = $deployer->rollback();
            $this->error("Readiness failed; restored {$restored}.");
            $retry = $reloader->reload();
            $retry->ready ? $this->info($retry->message) : $this->error($retry->message);
        }

        return self::FAILURE;
    }
}
