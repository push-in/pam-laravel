<?php

declare(strict_types=1);

namespace Pam\Laravel\Tests;

use Illuminate\Support\Facades\Route;
use Pam\Laravel\Http\Middleware\ObserveRequest;
use Pam\Laravel\Services\ObservabilityRegistry;

final class ObservabilityRegistryTest extends TestCase
{
    public function test_registry_is_resolved_in_the_root_container_at_boot(): void
    {
        self::assertTrue($this->app->resolved(ObservabilityRegistry::class));
    }

    public function test_metrics_survive_pam_request_sandboxes(): void
    {
        // PAM serves each request from a clone of the booted application and
        // discards the clone afterwards.
        $first = clone $this->app;
        $first->make(ObservabilityRegistry::class)->request('home', 200, 1_000_000);
        $first->make(ObservabilityRegistry::class)->query('select 1', 1.5);
        $first->flush();

        $second = clone $this->app;
        $snapshot = $second->make(ObservabilityRegistry::class)->snapshot();

        self::assertSame(1, $snapshot['requests']);
        self::assertSame(1, $snapshot['queries']);
        self::assertSame($this->app->make(ObservabilityRegistry::class), $second->make(ObservabilityRegistry::class));
    }

    public function test_metrics_endpoint_counts_observed_requests(): void
    {
        Route::middleware(ObserveRequest::class)->get('/ping', static fn (): string => 'pong')->name('ping');

        $this->get('/ping')->assertOk();
        $this->get('/ping')->assertOk();

        $this->getJson('/__pam/metrics')
            ->assertOk()
            ->assertJsonPath('requests', 2)
            ->assertJsonPath('routes.ping.count', 2);
    }

    public function test_metrics_endpoint_is_off_in_production_without_a_token(): void
    {
        $this->app['env'] = 'production';
        config()->set('pam.health.token', null);

        $this->getJson('/__pam/metrics')->assertNotFound();
    }

    public function test_metrics_endpoint_requires_the_token_when_one_is_set(): void
    {
        $this->app['env'] = 'production';
        config()->set('pam.health.token', 'metrics-token-228');

        $this->getJson('/__pam/metrics')->assertForbidden();
        $this->getJson('/__pam/metrics', ['Authorization' => 'Bearer wrong-token'])->assertForbidden();
        $this->getJson('/__pam/metrics', ['Authorization' => 'Bearer metrics-token-228'])
            ->assertOk()
            ->assertJsonStructure(['requests', 'routes', 'slowQueries']);
    }

    public function test_metrics_endpoint_stays_open_outside_production_without_a_token(): void
    {
        $this->app['env'] = 'local';
        config()->set('pam.health.token', null);

        $this->getJson('/__pam/metrics')->assertOk();
    }

    public function test_slow_queries_record_the_shape_without_literals(): void
    {
        config()->set('pam.observability.slow_query_ms', 0);
        $registry = new ObservabilityRegistry();
        $registry->query("select * from users where email = 'ana@example.test' and pin = 4821", 3.0);
        $registry->query("update notes set body = 'it''s private' where id = 7", 3.0);
        $registry->query("select * from t where a = 'it\\'s secret' and b = 1.25", 3.0);

        $snapshot = $registry->snapshot();
        self::assertSame([
            ['sql' => 'select * from users where email = ? and pin = ?', 'milliseconds' => 3.0],
            ['sql' => 'update notes set body = ? where id = ?', 'milliseconds' => 3.0],
            ['sql' => 'select * from t where a = ? and b = ?', 'milliseconds' => 3.0],
        ], $snapshot['slowQueries']);
        self::assertDoesNotMatchRegularExpression('/ana@|4821|private|secret|1\\.25/', (string) json_encode($snapshot));
    }

    public function test_memory_stays_bounded(): void
    {
        config()->set('pam.observability.route_limit', 8);
        config()->set('pam.observability.query_limit', 4);
        config()->set('pam.observability.slow_query_ms', 0);
        $registry = new ObservabilityRegistry();
        for ($index = 0; $index < 5_000; ++$index) {
            $registry->request("route-{$index}", 200, 1);
            $registry->query("select * from t{$index} where id = 'x' ".str_repeat('-', 5_000), 1.0);
        }
        $snapshot = $registry->snapshot();
        self::assertIsArray($snapshot['routes']);
        self::assertIsArray($snapshot['slowQueries']);
        self::assertCount(8, $snapshot['routes']);
        self::assertCount(4, $snapshot['slowQueries']);
        foreach ($snapshot['slowQueries'] as $query) {
            self::assertIsArray($query);
            self::assertIsString($query['sql']);
            self::assertLessThanOrEqual(2048, mb_strlen($query['sql']));
        }
        $shapes = (new \ReflectionProperty($registry, 'requestQueryShapes'))->getValue($registry);
        self::assertIsArray($shapes);
        self::assertLessThanOrEqual(1024, count($shapes));
    }
}
