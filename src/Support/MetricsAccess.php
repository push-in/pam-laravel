<?php

declare(strict_types=1);

namespace Pam\Laravel\Support;

use Illuminate\Contracts\Foundation\Application;

/**
 * Who may read the observability snapshot over HTTP.
 *
 * Without PAM_LARAVEL_OBSERVABILITY_TOKEN the metrics endpoint answers only in
 * the environments listed here. Any other value of APP_ENV (`production`,
 * `prod`, `staging`, a typo or trailing whitespace) keeps it closed, so a
 * misnamed production environment fails closed.
 */
final class MetricsAccess
{
    /** @var list<string> */
    public const array OPEN_ENVIRONMENTS = ['local', 'testing'];

    public static function token(): string
    {
        return ConfigValue::string('pam.health.token');
    }

    public static function isOpenWithoutToken(Application $app): bool
    {
        return in_array($app->environment(), self::OPEN_ENVIRONMENTS, true);
    }
}
