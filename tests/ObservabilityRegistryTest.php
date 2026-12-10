<?php

declare(strict_types=1);

namespace Pam\Laravel\Tests;

use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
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

    /**
     * Without a token only local and testing serve the metrics: any other APP_ENV, including a
     * misspelled production, keeps them closed.
     *
     * @return iterable<string, array{string}>
     */
    public static function closedEnvironments(): iterable
    {
        foreach (['production', 'prod', 'Production', 'production ', 'live', 'staging'] as $environment) {
            yield json_encode($environment, JSON_THROW_ON_ERROR) => [$environment];
        }
    }

    #[DataProvider('closedEnvironments')]
    public function test_metrics_endpoint_is_off_without_a_token_outside_local_and_testing(string $environment): void
    {
        $this->app['env'] = $environment;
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

    public function test_metrics_endpoint_stays_open_in_local_and_testing_without_a_token(): void
    {
        config()->set('pam.health.token', null);
        foreach (['local', 'testing'] as $environment) {
            $this->app['env'] = $environment;
            $this->getJson('/__pam/metrics')->assertOk();
        }
    }

    public function test_health_endpoint_does_not_serve_the_observability_snapshot(): void
    {
        $this->app['env'] = 'production';
        config()->set('pam.health.token', null);
        config()->set('pam.observability.slow_query_ms', 0);
        $this->app->make(ObservabilityRegistry::class)
            ->query('select * from u where pw = "hunter2"', 5.0, 'mysql');
        Route::get('/visited-route-228', static fn (): string => 'ok')->middleware(ObserveRequest::class);
        $this->get('/visited-route-228')->assertOk();

        $response = $this->getJson('/__pam/health');
        $response->assertOk()->assertJsonPath('runtime', 'pam')->assertJsonMissingPath('observability');
        $body = (string) $response->getContent();
        foreach (['slowQueries', 'routes', 'stateViolations', 'jobs', 'hunter2', 'visited-route-228', 'select'] as $leak) {
            self::assertStringNotContainsString($leak, $body);
        }
    }

    public function test_slow_queries_record_the_shape_without_literals(): void
    {
        config()->set('pam.observability.slow_query_ms', 0);
        $registry = new ObservabilityRegistry();
        $registry->query("select * from users where email = 'ana@example.test' and pin = 4821", 3.0, 'mysql');
        $registry->query("update notes set body = 'it''s private' where id = 7", 3.0, 'pgsql');
        $registry->query('select * from "users" where "id" = ? and "name" = \'ana\'', 3.0, 'pgsql');
        $registry->query('select * from "users" where "id" = ? and "pw" = "hunter2"', 3.0, 'sqlite');

        self::assertSame([
            ['sql' => 'select * from users where email = ? and pin = ?', 'milliseconds' => 3.0],
            ['sql' => 'update notes set body = ? where id = ?', 'milliseconds' => 3.0],
            ['sql' => 'select * from "users" where "id" = ? and "name" = ?', 'milliseconds' => 3.0],
            ['sql' => 'select * from ? where ? = ? and ? = ?', 'milliseconds' => 3.0],
        ], $registry->snapshot()['slowQueries']);
    }

    public function test_n_plus_one_on_sqlite_counts_each_table_apart(): void
    {
        config()->set('pam.observability.n_plus_one_threshold', 3);
        $registry = new ObservabilityRegistry();
        $registry->beginRequest();
        foreach (['users', 'posts'] as $table) {
            for ($i = 0; $i < 2; ++$i) {
                $registry->query("select * from \"{$table}\" where \"id\" = ?", 1.0, 'sqlite');
            }
        }
        self::assertFalse($registry->hasStateViolations());

        $registry->query('select * from "users" where "id" = ?', 1.0, 'sqlite');
        self::assertSame(
            ['n-plus-one'],
            array_column($registry->snapshot()['stateViolations'], 'kind'),
        );
        self::assertSame('Query shape repeated 3 times: select * from ? where ? = ?', $registry->snapshot()['stateViolations'][0]['detail']);
    }

    /** @return iterable<string, array{string, string, string|null}> */
    public static function literalQueries(): iterable
    {
        // [query, the shape, the driver]: every literal is gone from the shape.
        yield 'backslash quote in standard SQL' => ["select * from t where a = 'abc\\' , 'SECRET1'", '?', 'pgsql'];
        yield 'backslash quote in MySQL' => ["select * from t where a = 'it\\'s SECRET1' and b = 1.25", '?', 'mysql'];
        yield 'backslash quotes that pair up' => ["select 'a\\'SECRET1\\'c'", '?', null];
        yield 'double-quoted string in MySQL' => ['select * from u where pw = "SECRET1"', 'select * from u where pw = ?', 'mysql'];
        yield 'double-quoted string, unknown driver' => ['select * from u where pw = "SECRET1"', 'select * from u where pw = ?', null];
        yield 'dollar quote' => ['select $$SECRET1$$ as a', 'select ? as a', 'pgsql'];
        yield 'tagged dollar quote' => ['select $tag$SECRET1 $$ x$tag$ as a', 'select ? as a', 'pgsql'];
        yield 'MySQL binary literal' => ['select * from k where v = 0b1110011001111101', 'select * from k where v = ?', 'mysql'];
        yield 'MySQL hash comment shaped like a PostgreSQL operator' => ["select 1 #-SECRET1\nfrom t", '?', 'mysql'];
        yield 'MySQL hash comment with #>' => ["select 1 #>SECRET1\nfrom t", '?', 'mariadb'];
        yield 'hash operator, unknown driver' => ["select 1 #>SECRET1", '?', null];
        yield 'hex' => ['select * from k where v = 0xC0FFEE15', 'select * from k where v = ?', 'mysql'];
        yield 'line comment' => ["select 1 -- SECRET1\nfrom t", "select ? ?\nfrom t", 'pgsql'];
        yield 'block comment' => ['select /* SECRET1 */ 1', 'select ? ?', 'mysql'];
        yield 'hash comment' => ["select 1 # SECRET1\nfrom t", "select ? ?\nfrom t", 'mysql'];
        yield 'unterminated string' => ["select 'SECRET1", '?', 'mysql'];
        yield 'unterminated dollar quote' => ['select $x$SECRET1', '?', 'pgsql'];
        yield 'unterminated comment' => ['select 1 /* SECRET1', '?', 'mysql'];
        yield 'unterminated identifier' => ['select "SECRET1', '?', 'pgsql'];
        yield 'quote inside a comment' => ["select 1 -- it's\nfrom t where a = 'SECRET1'", "select ? ?\nfrom t where a = ?", 'pgsql'];
        yield 'SQLite reads an unknown "…" as a string' => ['select * from "u" where "pw" = "SECRET1"', 'select * from ? where ? = ?', 'sqlite'];
        yield 'exponent' => ['select * from t1 where x = 1e10', 'select * from t1 where x = ?', 'sqlite'];
    }

    #[DataProvider('literalQueries')]
    public function test_shape_leaves_no_literal(string $sql, string $shape, ?string $driver): void
    {
        self::assertSame($shape, ObservabilityRegistry::shape($sql, $driver));
        self::assertStringNotContainsString('SECRET1', ObservabilityRegistry::shape($sql, $driver));
    }

    public function test_shape_keeps_postgres_identifiers_and_operators(): void
    {
        self::assertSame(
            'select "data" #> ? from "t" where "id" = $?',
            ObservabilityRegistry::shape("select \"data\" #> '{a,b}' from \"t\" where \"id\" = \$1", 'pgsql'),
        );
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
