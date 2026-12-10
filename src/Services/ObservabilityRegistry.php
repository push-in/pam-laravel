<?php

declare(strict_types=1);

namespace Pam\Laravel\Services;

use Pam\Laravel\Enums\JobEventType;
use Pam\Laravel\Support\ConfigValue;

/**
 * Worker-lifetime metrics store.
 *
 * The service provider resolves this registry while the application boots, so
 * PAM's per-request sandbox (a clone of the booted container) shares the same
 * instance instead of discarding a fresh one after every request. Every list
 * and map below is bounded, so a long-lived worker cannot leak through it.
 */
final class ObservabilityRegistry
{
    private const int MAX_SQL_LENGTH = 2048;
    private const int MAX_QUERY_SHAPES = 1024;
    /** Dollar-quoted strings, comments and numbers: the same under both string readings. */
    private const string OTHER_LITERALS = '|\$((?:[A-Za-z_]\w*)?)\$.*?\$\1\$'
        . '|--[^\n]*|/\*.*?\*/|#(?![>\-])[^\n]*'
        . '|\b0[bB][01]+\b|\b0[xX][0-9a-fA-F]+\b|\b\d+(?:\.\d+)?(?:[eE][+-]?\d+)?\b';
    private const string LITERALS_BACKSLASH_ESCAPES = '~\'(?:[^\'\\\\]|\\\\.|\'\')*\'|"(?:[^"\\\\]|\\\\.|"")*"'
        . self::OTHER_LITERALS . '~s';
    private const string LITERALS_STANDARD = '~\'(?:[^\']|\'\')*\'|"(?:[^"]|"")*"' . self::OTHER_LITERALS . '~s';
    private const string DOUBLE_QUOTED = '~"(?:[^"]|"")*"~';
    /** @var list<string> */
    private const array DOUBLE_QUOTED_IDENTIFIER_DRIVERS = ['pgsql', 'sqlsrv'];
    private const string UNTERMINATED_LITERAL = '~[\'"]|\$(?:[A-Za-z_]\w*)?\$|/\*~';

    private int $requests = 0;
    private int $errors = 0;
    private int $queries = 0;
    private int $queryNanoseconds = 0;
    /** @var array<string, array{count: int, errors: int, totalNs: int, maxNs: int}> */
    private array $routes = [];
    /** @var list<array{sql: string, milliseconds: float}> */
    private array $slowQueries = [];
    /** @var list<array{kind: string, detail: string, observedAt: string}> */
    private array $stateViolations = [];
    /** @var list<array{type: int, job: string, observedAt: string}> */
    private array $jobs = [];
    /** @var array<string, int> */
    private array $requestQueryShapes = [];

    public function beginRequest(): void
    {
        $this->requestQueryShapes = [];
    }

    public function request(string $route, int $status, int $durationNanoseconds): void
    {
        ++$this->requests;
        if ($status >= 500) {
            ++$this->errors;
        }
        $metric = $this->routes[$route] ?? ['count' => 0, 'errors' => 0, 'totalNs' => 0, 'maxNs' => 0];
        ++$metric['count'];
        if ($status >= 500) {
            ++$metric['errors'];
        }
        $metric['totalNs'] += $durationNanoseconds;
        $metric['maxNs'] = max($metric['maxNs'], $durationNanoseconds);
        $this->routes[$route] = $metric;
        $this->trimRoutes();
    }

    public function query(string $sql, float $milliseconds, ?string $driver = null): void
    {
        ++$this->queries;
        $this->queryNanoseconds += (int) round($milliseconds * 1_000_000);
        $shape = mb_substr(self::shape($sql, $driver), 0, self::MAX_SQL_LENGTH);
        if ($milliseconds >= ConfigValue::float('pam.observability.slow_query_ms', 100)) {
            $this->slowQueries[] = ['sql' => $shape, 'milliseconds' => $milliseconds];
            $limit = max(1, ConfigValue::int('pam.observability.query_limit', 128));
            if (count($this->slowQueries) > $limit) {
                array_shift($this->slowQueries);
            }
        }
        // SQLite's shape masks every "…" (see shape()), and Laravel quotes each SQLite identifier
        // that way, so the N+1 detector counts by the query with its identifiers kept. That key
        // stays in this request-scoped map and is never part of the snapshot.
        $key = $driver === 'sqlite' ? mb_substr(self::mask($sql, true), 0, self::MAX_SQL_LENGTH) : $shape;
        if (!isset($this->requestQueryShapes[$key]) && count($this->requestQueryShapes) >= self::MAX_QUERY_SHAPES) {
            // Queue workers and console commands never pass through beginRequest().
            $this->requestQueryShapes = [];
        }
        $this->requestQueryShapes[$key] = ($this->requestQueryShapes[$key] ?? 0) + 1;
        $threshold = max(2, ConfigValue::int('pam.observability.n_plus_one_threshold', 8));
        if ($this->requestQueryShapes[$key] === $threshold) {
            $this->stateViolation('n-plus-one', "Query shape repeated {$threshold} times: {$shape}");
        }
    }

    /**
     * The query with its literals replaced by `?`, so the metrics show the query and never the
     * values: single-quoted strings, PostgreSQL dollar-quoted strings, hex and decimal numbers,
     * comments, and double-quoted text unless the driver always reads `"…"` as an identifier
     * (PostgreSQL, SQL Server). SQLite reads it as a string when no column has that name, so
     * there it is masked too.
     *
     * A backslash before a quote escapes it in MySQL and ends the string in standard SQL
     * (PostgreSQL, SQLite), so the query is masked under both readings. If they disagree, if a
     * quote is left open, or if the pattern fails, the whole query becomes `?`.
     */
    public static function shape(string $sql, ?string $driver = null): string
    {
        $masked = self::mask($sql, in_array($driver, self::DOUBLE_QUOTED_IDENTIFIER_DRIVERS, true));
        // `#>` and `#-` are PostgreSQL operators, so OTHER_LITERALS keeps them; on MySQL and
        // MariaDB they start a comment, whose text would then stay. Anywhere but PostgreSQL one
        // left in place makes the whole query `?`.
        if ($driver !== 'pgsql' && preg_match('/#[>\-]/', $masked) !== 0) {
            return '?';
        }

        return $masked;
    }

    private static function mask(string $sql, bool $keepIdentifiers): string
    {
        $backslashEscapes = self::maskLiterals($sql, self::LITERALS_BACKSLASH_ESCAPES, $keepIdentifiers);
        $standard = self::maskLiterals($sql, self::LITERALS_STANDARD, $keepIdentifiers);

        return $backslashEscapes !== null && $backslashEscapes === $standard ? $backslashEscapes : '?';
    }

    private static function maskLiterals(string $sql, string $pattern, bool $keepIdentifiers): ?string
    {
        $masked = preg_replace_callback(
            $pattern,
            static fn (array $match): string => $keepIdentifiers && $match[0][0] === '"' ? $match[0] : '?',
            $sql,
        );
        if ($masked === null) {
            return null;
        }
        $rest = $keepIdentifiers ? preg_replace(self::DOUBLE_QUOTED, '', $masked) : $masked;
        if ($rest === null || preg_match(self::UNTERMINATED_LITERAL, $rest) !== 0) {
            return null;
        }

        return $masked;
    }

    public function job(JobEventType $type, string $job): void
    {
        $this->jobs[] = ['type' => $type->value, 'job' => $job, 'observedAt' => gmdate(DATE_ATOM)];
        if (count($this->jobs) > 128) {
            array_shift($this->jobs);
        }
    }

    public function stateViolation(string $kind, string $detail): void
    {
        $this->stateViolations[] = [
            'kind' => $kind,
            'detail' => $detail,
            'observedAt' => gmdate(DATE_ATOM),
        ];
        if (count($this->stateViolations) > 128) {
            array_shift($this->stateViolations);
        }
    }

    /** @return array<string, mixed> */
    public function snapshot(): array
    {
        return [
            'requests' => $this->requests,
            'errors' => $this->errors,
            'queries' => $this->queries,
            'queryMilliseconds' => $this->queryNanoseconds / 1_000_000,
            'memoryBytes' => memory_get_usage(true),
            'peakMemoryBytes' => memory_get_peak_usage(true),
            'routes' => $this->routes,
            'slowQueries' => $this->slowQueries,
            'stateViolations' => $this->stateViolations,
            'jobs' => $this->jobs,
        ];
    }

    public function memoryBytes(): int
    {
        return memory_get_usage(true);
    }

    public function peakMemoryBytes(): int
    {
        return memory_get_peak_usage(true);
    }

    public function stateViolationCount(): int
    {
        return count($this->stateViolations);
    }

    public function slowQueryCount(): int
    {
        return count($this->slowQueries);
    }

    public function hasStateViolations(): bool
    {
        return $this->stateViolations !== [];
    }

    private function trimRoutes(): void
    {
        $limit = max(1, ConfigValue::int('pam.observability.route_limit', 256));
        if (count($this->routes) <= $limit) {
            return;
        }
        uasort($this->routes, static fn (array $left, array $right): int => $left['count'] <=> $right['count']);
        array_shift($this->routes);
    }
}
