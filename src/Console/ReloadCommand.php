<?php

declare(strict_types=1);

namespace Pam\Laravel\Console;

use Illuminate\Console\Command;
use Pam\Laravel\Services\ClusterReloader;
use Throwable;

final class ReloadCommand extends Command
{
    protected $signature = 'pam:reload';
    protected $description = 'Reload the running PAM cluster with a new worker generation, without downtime';

    public function handle(ClusterReloader $reloader): int
    {
        try {
            $result = $reloader->reload();
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());
            return self::FAILURE;
        }
        if (!$result->found) {
            $this->error($result->message);
            return self::FAILURE;
        }
        if (!$result->ready) {
            $this->error($result->message);
            return self::FAILURE;
        }
        $this->info($result->message);

        return self::SUCCESS;
    }
}
