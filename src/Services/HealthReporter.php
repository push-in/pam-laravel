<?php

declare(strict_types=1);

namespace Pam\Laravel\Services;

use Illuminate\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Throwable;

/**
 * Readiness report for load balancers and orchestrators.
 *
 * The health endpoint has no token, so the report holds only what a probe needs.
 * The observability snapshot (routes, timings, slow queries, jobs) is served by
 * the metrics endpoint, which applies MetricsAccess.
 */
final readonly class HealthReporter
{
    public function __construct(
        private Application $app,
        private DatabaseManager $database,
    ) {
    }

    /** @return array<string, mixed> */
    public function report(): array
    {
        $database = true;
        try {
            $this->database->connection()->getPdo();
        } catch (Throwable) {
            $database = false;
        }

        return [
            'ok' => $database,
            'runtime' => 'pam',
            'environment' => $this->app->environment(),
            'database' => $database,
            'memory_bytes' => memory_get_usage(true),
            'peak_memory_bytes' => memory_get_peak_usage(true),
        ];
    }
}
