# Changelog

All notable changes to `pushinbr/pam-laravel` are documented here. Releases are
annotated `vX.Y.Z` tags on `main`, published to Packagist.

## 0.1.53 - 2026-12-30

### Fixed

- `pam:check-production` (and the `pam_check_production` MCP tool) also
  recognises the `pam` SAPI, the name the HTTP workers of `pam start` report
  after PAM 2.2.44, instead of warning that the check runs outside PAM.

## 0.1.52 - 2026-12-10

### Security

- Without `PAM_LARAVEL_OBSERVABILITY_TOKEN`, `GET /__pam/metrics` answers only
  with `APP_ENV=local` or `testing`. Every other environment (`production`,
  `staging`, `prod`, a misspelled name) gets 404 instead of the visited routes,
  their timings, the jobs and the slow queries. **Upgrade note:** a deployment
  outside local and testing that reads the metrics without a token now has to
  set `PAM_LARAVEL_OBSERVABILITY_TOKEN` and send it as a bearer token.
- `GET /__pam/health` no longer includes the `observability` snapshot. The
  health endpoint has no token, and it served the same routes, timings and slow
  queries in every environment. **Upgrade note:** read that data from
  `/__pam/metrics`; the health report keeps `ok`, `runtime`, `environment`,
  `database` and memory.
- Slow queries, the N+1 detector and the `db.query` span summary use the query
  shape instead of the raw SQL. Single-quoted, dollar-quoted, hex, binary and number
  literals and comments become `?`, and so does double-quoted text except on
  PostgreSQL and SQL Server, where it is always an identifier (SQLite reads an
  unknown `"name"` as a string, so it is masked there). The query is
  read both with and without backslash escapes (MySQL and standard SQL differ
  there); if the two readings disagree, a literal is left open, a `#>` or `#-`
  (PostgreSQL operators, MySQL comments) remains outside PostgreSQL, or the pattern
  fails, the whole query is recorded as `?`.

### Added

- `pam:check-production` has an `observability-token` row: it fails when the
  metrics endpoint is public (local or testing without a token), warns when it
  is off for lack of a token, and passes with a token or with
  `PAM_LARAVEL_HEALTH_ENABLED=false`.

## 0.1.51 - 2026-12-02

### Fixed

- `/__pam/metrics` always reported zero: the `ObservabilityRegistry` was first
  resolved inside PAM's per-request sandbox and discarded with it. It is now
  resolved in the root container at boot and lives for the whole worker. Slow
  query SQL and per-request query shapes are bounded as well, so queue workers
  cannot grow them.
- `pam:deploy --local` and `--rollback` now reload the running cluster: the
  `pam start` master is found through its state file (`PAM_MASTER_STATE_FILE`)
  or the supervised `http` process, verified by its process-start fingerprint
  and sent `SIGHUP`; the command waits for the new worker generation on the
  control plane and restores the previous release when it is not ready. A
  master that pinned a release at start is detected and reported instead of
  claiming a reload.
- `pam:process up` returned only after the managed processes exited when its
  stdout was a pipe: inherited descriptors leaked into them. Managed processes
  now start detached (`setsid`, stdin from `/dev/null`, no inherited
  descriptors).
- `pam:mcp` published `"properties":[]` for tools without parameters; the input
  schema is now a JSON object (`{}`).
- Deployment stubs (systemd, Kubernetes, Docker Compose) set `PORT`, which
  `pam.php` ignores; they now set `PAM_PORT` (and `PAM_HOST=0.0.0.0` in
  containers).
- The Forge script called the nonexistent `pam check-production` and
  `pam restart http` and raw `composer`; it now uses `pam composer`,
  `pam artisan pam:check-production` and `pam artisan pam:reload`.
- The compatibility registry URL returned 404. The registry now ships with the
  package (`PAM_COMPATIBILITY_REGISTRY` can still point at a newer copy), and
  the README links https://pamphp.com/laravel/package-matrix/ and
  https://pamphp.com/laravel/package-certification/ instead of removed files.
- A request without a matched route no longer crashes `ObserveRequest`.

### Added

- `pam artisan pam:reload` for zero-downtime reloads (used by the Forge script).
- `deploy/pam-entry.php`, a stable entry script for symlinked release layouts.
- PHPUnit suite (no network, in-memory SQLite only), PHPStan level 9,
  `composer verify` and CI.

## 0.1.50 - 2026-12-02

### Changed

- Documentation links point to pamphp.com.
