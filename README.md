<div align="center">

<picture>
  <source media="(prefers-color-scheme: dark)" srcset=".github/assets/banner-dark.svg">
  <img src=".github/assets/banner-light.svg" width="880" alt="pam-laravel: Keep Laravel. Replace the disposable runtime underneath it.">
</picture>

**Keep Laravel. Replace the disposable runtime underneath it.**<br>
Production lifecycle, isolation, observability, queues, and deployment tooling for Laravel 12 and 13 applications running on PAM.

[![Packagist](https://img.shields.io/packagist/v/pushinbr/pam-laravel?label=packagist&color=f53003)](https://packagist.org/packages/pushinbr/pam-laravel)
![PHP 8.5](https://img.shields.io/badge/php-8.5-777bb4)
[![License](https://img.shields.io/github/license/push-in/pam-laravel?color=1f6feb)](LICENSE)

[Documentation](https://pamphp.com/laravel/overview/) · [Install](#install) · [Operations](#quick-example) · [Lifecycle](#production-lifecycle) · [Releases](#zero-downtime-releases) · [Docs](#docs) · [Issues](https://github.com/push-in/pam-laravel/issues)

</div>

<a id="install"></a>
## <picture><img src=".github/assets/icons/terminal.svg" width="22" height="22" alt=""></picture> Install

In a Laravel application on PAM:

```sh
pam init my-app --template laravel
cd my-app
pam composer require pushinbr/pam-laravel
pam artisan pam:install
pam artisan pam:check-production
```

`pam:install` publishes the configuration and production manifests (`--preset=api`, `livewire`, `inertia` or `realtime`). The package also registers `pam artisan`, which runs Laravel Artisan inside PAM's embedded PHP.

<a id="quick-example"></a>
## <picture><img src=".github/assets/icons/code.svg" width="22" height="22" alt=""></picture> Operations

```sh
pam artisan pam:health
pam artisan pam:leaks
pam artisan pam:capacity --memory-mb=1024 --worker-mb=96
pam artisan pam:process up
pam artisan pam:process status
pam artisan pam:process restart queue
pam artisan pam:deploy /srv/app/releases/20260725-120000
pam artisan pam:deploy --local --rollback
pam artisan pam:reload
pam artisan pam:compatibility laravel/horizon
pam artisan pam:remote status production
pam artisan pam:nightwatch
pam artisan pam:autoscale queue --cpu=80 --p95=400
pam artisan pam:mcp
```

The default endpoints are:

- `GET /__pam/health` for readiness and liveness: `ok`, `runtime`, `environment`, `database` and memory, nothing else;
- `GET /__pam/metrics` for bounded process telemetry.

Set `PAM_LARAVEL_OBSERVABILITY_TOKEN` to require a bearer token on metrics (`Authorization: Bearer <token>`; a missing or wrong token gets 403). Without a token, `/__pam/metrics` answers only with `APP_ENV=local` or `testing`; any other environment (`production`, `staging`, a misspelled name) gets 404, so the routes, timings and slow queries are never public in production. `pam artisan pam:check-production` reports it in the `observability-token` row: it warns when the endpoint is off for lack of a token and fails when it is public. Slow queries are recorded as their shape: string, dollar-quoted, hex and number literals and comments become `?` (double-quoted text too, except on PostgreSQL and SQL Server, where it is an identifier), and a query that cannot be read unambiguously is recorded as `?`. The registry retains bounded route, query and state-violation data, preventing the observability layer itself from becoming a memory leak.

<a id="production-lifecycle"></a>
## <picture><img src=".github/assets/icons/shield.svg" width="22" height="22" alt=""></picture> Production lifecycle

PAM Laravel adds a request state guard to the `web` and `api` middleware groups. It rolls back leaked transactions, forgets authenticated users, restores the process locale and clears resolved facades after every request. Use strict mode in CI to turn detected state leakage into a failed request:

```dotenv
PAM_LARAVEL_STATE_GUARD=true
PAM_LARAVEL_STATE_GUARD_STRICT=true
```

Application-specific cleanup can implement `Pam\Laravel\Contracts\LifecycleHook` and register it with `LifecycleManager`.

| | |
| --- | --- |
| **Role** | Framework integration |
| **This repository owns** | Laravel boot, request isolation, cleanup, diagnostics, and production commands |
| **Boundary** | Laravel conventions and its package ecosystem remain Laravel |

<a id="zero-downtime-releases"></a>
## <picture><img src=".github/assets/icons/rocket.svg" width="22" height="22" alt=""></picture> Zero-downtime releases

Prepare an immutable release inside `PAM_DEPLOY_ROOT`, run migrations and framework cache generation in the release, then activate it with `pam:deploy`. Activation uses an atomic symlink replacement and records the previous target for rollback. Destructive schema changes should follow expand/migrate/contract deployment discipline.

`pam:deploy --local` (and `pam:deploy --local --rollback`) then reloads the running cluster: it finds the `pam start` master through its state file (`PAM_MASTER_STATE_FILE`, default `storage/pam/master.json`) or the supervised `http` process, sends it `SIGHUP`, and waits until the control plane reports a new ready worker generation. If the new generation is not ready, the previous release is restored and reloaded. `pam artisan pam:reload` sends the same reload on its own.

PAM resolves the entry script once, when the cluster starts. For symlinked release layouts, start the cluster from the stable entry script that `pam:install` publishes as `deploy/pam-entry.php`, copied next to the `current` symlink, so every reload boots the release `current` points to:

```sh
pam start /srv/app/pam-entry.php --workers 2 \
  --admin-address 127.0.0.1:3011 --state-file /srv/app/run/master.json
```

A cluster started from `current/pam.php` keeps booting the release it started with; `pam:deploy --local` detects that and asks for one restart instead of reporting a reload that did not happen. `pam.php` reads `PAM_PORT` and `PAM_HOST`; the published systemd, Docker Compose and Kubernetes manifests set them.

<a id="process-manifest"></a>
## <picture><img src=".github/assets/icons/file.svg" width="22" height="22" alt=""></picture> Process manifest

`pam.processes.json` represents commands as arrays, not shell strings. This keeps arguments unambiguous and avoids manifest command injection:

```json
{
  "processes": {
    "http": {
      "command": ["pam", "start", "pam.php", "--workers", "2"],
      "instances": 1
    }
  }
}
```

PAM's Laravel runtime remains conservative about request concurrency because Laravel applications and third-party packages can hold mutable process-global state. Scale with multiple isolated workers; certify lifecycle hooks under load before opting into more aggressive concurrency.

<a id="support-policy"></a>
## <picture><img src=".github/assets/icons/grid.svg" width="22" height="22" alt=""></picture> Support policy

The compatibility matrix covers the maintained Laravel 12 release and the current Laravel 13 release. The package compatibility registry ships with this package; `pam artisan pam:compatibility` reads it offline, and `PAM_COMPATIBILITY_REGISTRY` can point `--refresh` at a newer HTTPS copy. See the [package matrix](https://pamphp.com/laravel/package-matrix/) for what is exercised and the [package certification](https://pamphp.com/laravel/package-certification/) guide for certifying another package.

<a id="docs"></a>
## <picture><img src=".github/assets/icons/book.svg" width="22" height="22" alt=""></picture> Docs

- [Laravel on PAM](https://pamphp.com/laravel/overview/)
- [Package matrix](https://pamphp.com/laravel/package-matrix/)
- [Package certification](https://pamphp.com/laravel/package-certification/)
- [PAM Octane](https://github.com/push-in/pam-octane)

<a id="testing"></a>
## <picture><img src=".github/assets/icons/shield.svg" width="22" height="22" alt=""></picture> Testing

```sh
composer install
composer verify   # PHPStan level 9 + PHPUnit
```

The suite needs no network and never touches a real database: it forces an in-memory SQLite connection and refuses to run on anything else. Release steps are in [CHANGELOG.md](CHANGELOG.md).

<a id="pam-ecosystem"></a>
## <picture><img src=".github/assets/icons/plug.svg" width="22" height="22" alt=""></picture> Part of the PAM ecosystem

<p align="center"><picture>
  <source media="(prefers-color-scheme: dark)" srcset=".github/assets/pam-wordmark-dark.svg">
  <img src=".github/assets/pam-wordmark-light.svg" height="56" alt="PAM">
</picture></p>

PAM runs PHP natively on servers, desktops and phones. This repository is one piece of it.

| [**PAM**](https://github.com/push-in/pam) | [**PAM Desktop**](https://github.com/push-in/pam-desktop) | [**PAM Native**](https://github.com/push-in/pam-native) | [**Ecosystem**](https://github.com/push-in/pam#ecosystem) |
| --- | --- | --- | --- |
| the runtime and CLI | native desktop apps in PHP | native Android and iOS apps in PHP | every official package and plugin |

<sub>Docs: [pamphp.com](https://pamphp.com/introduction/) · [Issues](https://github.com/push-in/pam-laravel/issues)</sub>

<p align="center"><sub><a href="LICENSE">MIT License</a> · Made in Brazil by Pushin</sub></p>
