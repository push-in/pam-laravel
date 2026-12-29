<?php

declare(strict_types=1);

namespace Pam\Laravel\Tests;

use Pam\Laravel\Enums\CheckStatus;
use Pam\Laravel\Services\ProductionChecker;
use Pam\Laravel\ValueObjects\CheckResult;

final class ProductionCheckerTest extends TestCase
{
    public function test_a_public_metrics_endpoint_fails_the_check(): void
    {
        $this->app['env'] = 'local';
        config()->set('pam.health.token', null);

        $result = $this->observability();
        self::assertSame(CheckStatus::Failure, $result->status);
        self::assertStringContainsString('/__pam/metrics is public', $result->message);
        self::assertStringContainsString('PAM_LARAVEL_OBSERVABILITY_TOKEN', (string) $result->remediation);
    }

    public function test_no_token_outside_local_and_testing_warns_that_the_endpoint_is_off(): void
    {
        config()->set('pam.health.token', null);
        foreach (['production', 'prod', 'staging'] as $environment) {
            $this->app['env'] = $environment;
            $result = $this->observability();
            self::assertSame(CheckStatus::Warning, $result->status, $environment);
            self::assertStringContainsString('answers 404 without a token', $result->message);
        }
    }

    public function test_a_token_or_a_disabled_endpoint_passes(): void
    {
        $this->app['env'] = 'staging';
        config()->set('pam.health.token', 'metrics-token-228');
        self::assertSame(CheckStatus::Pass, $this->observability()->status);

        config()->set('pam.health.token', null);
        config()->set('pam.health.enabled', false);
        self::assertSame(CheckStatus::Pass, $this->observability()->status);
    }

    public function test_the_command_lists_the_check(): void
    {
        $this->app['env'] = 'local';
        config()->set('pam.health.token', null);

        $this->artisan('pam:check-production', ['--json' => true])
            ->expectsOutputToContain('"id": "observability-token"')
            ->assertFailed();
    }

    public function test_both_pam_sapi_names_count_as_pam(): void
    {
        self::assertTrue(ProductionChecker::isPamSapi('embed'));
        self::assertTrue(ProductionChecker::isPamSapi('pam'));
        self::assertFalse(ProductionChecker::isPamSapi('cli'));
        self::assertFalse(ProductionChecker::isPamSapi('fpm-fcgi'));
    }

    private function observability(): CheckResult
    {
        $results = array_values(array_filter(
            $this->app->make(ProductionChecker::class)->run(),
            static fn (CheckResult $result): bool => $result->id === 'observability-token',
        ));
        self::assertCount(1, $results);

        return $results[0];
    }
}
