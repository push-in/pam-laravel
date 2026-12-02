# Changelog

All notable changes to `pushinbr/pam-laravel` are documented here. Releases are
annotated `vX.Y.Z` tags on `main`, published to Packagist.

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
