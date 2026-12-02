<?php

declare(strict_types=1);

namespace Pam\Laravel\Services;

use Pam\Laravel\Support\ConfigValue;
use Pam\Laravel\ValueObjects\ReloadResult;
use RuntimeException;

/**
 * Reloads a running `pam start` cluster without downtime.
 *
 * The PAM master reloads on SIGHUP: it boots a new worker generation, waits for
 * it to become ready and only then retires the old one. The master is found
 * through the state file written by `pam start --state-file`, or through the
 * supervised `http` process of `pam.processes.json`. Its PID is only signalled
 * after the recorded process-start fingerprint is verified, so a recycled PID
 * is never signalled.
 *
 * `pam start` resolves its entry script once, at start. A master started with
 * an entry script inside a release (for example `current/pam.php`) therefore
 * reboots that same release on every reload; the stable `pam-entry.php` stub,
 * kept next to the `current` symlink, resolves the active release per reload.
 */
final readonly class ClusterReloader
{
    public function __construct(private ProcessSupervisor $processes)
    {
    }

    public function reload(): ReloadResult
    {
        $master = $this->master();
        if ($master === null) {
            return ReloadResult::notRunning($this->stateFile());
        }
        $booted = $this->bootedRelease($master['pid']);
        if ($booted !== null) {
            return ReloadResult::pinned($master['pid'], $booted);
        }
        $before = $master['admin'] !== null ? $this->generation($master['admin']) : null;
        if (!function_exists('posix_kill') || !posix_kill($master['pid'], defined('SIGHUP') ? SIGHUP : 1)) {
            throw new RuntimeException("Could not signal the PAM master {$master['pid']}.");
        }
        $timeout = max(1, ConfigValue::int('pam.deploy.readiness_timeout_seconds', 30));
        $deadline = microtime(true) + $timeout;
        $url = ConfigValue::string('pam.deploy.readiness_url');
        do {
            usleep(250_000);
            if (!$this->alive($master['pid'], $master['startTicks'])) {
                return ReloadResult::failed($master['pid'], 'The PAM master exited during the reload.');
            }
            if ($master['admin'] !== null && $before !== null) {
                $generation = $this->generation($master['admin']);
                if ($generation > $before) {
                    return $url === '' || $this->urlReady($url)
                        ? ReloadResult::reloaded($master['pid'], $generation)
                        : ReloadResult::failed($master['pid'], "Readiness URL {$url} did not return 200.");
                }
                continue;
            }
            // Without a control plane the generation switch is not observable;
            // rely on the configured readiness URL, or on the master surviving.
            if ($url === '' || $this->urlReady($url)) {
                return ReloadResult::reloaded($master['pid'], null);
            }
        } while (microtime(true) < $deadline);

        return ReloadResult::failed($master['pid'], "The new worker generation was not ready within {$timeout}s.");
    }

    /**
     * Return the release directory the running workers were booted from when a
     * reload could not switch to the active release, or null when it can.
     */
    private function bootedRelease(int $master): ?string
    {
        $root = realpath(ConfigValue::string('pam.deploy.root'));
        $active = realpath(ConfigValue::string('pam.deploy.current'));
        if ($root === false || $active === false || !is_dir('/proc')) {
            return null;
        }
        foreach ((array) @scandir('/proc') as $entry) {
            if (!is_string($entry) || !ctype_digit($entry)) {
                continue;
            }
            $stat = (string) @file_get_contents("/proc/{$entry}/stat");
            $end = strrpos($stat, ') ');
            $fields = $end === false ? false : preg_split('/\s+/', substr($stat, $end + 2));
            if (!is_array($fields) || ($fields[1] ?? null) !== (string) $master) {
                continue;
            }
            // Workers run as `<pam> __zygote|__worker <canonical entry script> ...`.
            $arguments = explode("\0", (string) @file_get_contents("/proc/{$entry}/cmdline"));
            $role = array_search('__zygote', $arguments, true);
            $role = $role === false ? array_search('__worker', $arguments, true) : $role;
            $script = $role === false ? '' : ($arguments[$role + 1] ?? '');
            if (!str_starts_with($script, '/')) {
                continue;
            }
            $booted = realpath(dirname($script));
            if ($booted === false || !str_starts_with($booted.'/', rtrim($root, '/').'/')) {
                return null;
            }

            return $booted === $active ? null : $booted;
        }

        return null;
    }

    public function stateFile(): string
    {
        return ConfigValue::string('pam.deploy.master_state', storage_path('pam/master.json'));
    }

    /** @return array{pid: int, startTicks: int|null, admin: string|null}|null */
    private function master(): ?array
    {
        $contents = @file_get_contents($this->stateFile(), false, null, 0, 64 * 1024);
        $state = is_string($contents) ? json_decode($contents, true) : null;
        if (is_array($state) && ($state['version'] ?? null) === 1 && is_int($state['pid'] ?? null) && $state['pid'] > 1) {
            $startTicks = is_int($state['processStart'] ?? null) ? $state['processStart'] : null;
            if ($this->alive($state['pid'], $startTicks)) {
                $admin = is_string($state['adminAddress'] ?? null) && $state['adminAddress'] !== '' ? $state['adminAddress'] : null;

                return ['pid' => $state['pid'], 'startTicks' => $startTicks, 'admin' => $admin];
            }
        }
        $process = ConfigValue::string('pam.deploy.reload_process', 'http');
        if ($process !== '') {
            try {
                $pid = $this->processes->runningPid($process);
            } catch (\Throwable) {
                $pid = null;
            }
            if ($pid !== null) {
                return ['pid' => $pid, 'startTicks' => $this->startTicks($pid), 'admin' => null];
            }
        }

        return null;
    }

    private function alive(int $pid, ?int $startTicks): bool
    {
        if (!function_exists('posix_kill') || !posix_kill($pid, 0)) {
            return false;
        }
        $stat = @file_get_contents("/proc/{$pid}/stat");
        if (is_string($stat) && preg_match('/\) (\S)/', $stat, $match) === 1 && $match[1] === 'Z') {
            return false;
        }

        return $startTicks === null || $this->startTicks($pid) === $startTicks;
    }

    private function startTicks(int $pid): ?int
    {
        $stat = (string) @file_get_contents("/proc/{$pid}/stat");
        $end = strrpos($stat, ') ');
        if ($end === false) {
            return null;
        }
        $fields = preg_split('/\s+/', substr($stat, $end + 2));

        return is_array($fields) && isset($fields[19]) && ctype_digit($fields[19]) ? (int) $fields[19] : null;
    }

    private function generation(string $admin): ?int
    {
        $body = $this->get('http://'.$admin.'/ready');
        $decoded = is_string($body) ? json_decode($body, true) : null;

        return is_array($decoded) && is_int($decoded['generation'] ?? null) && ($decoded['healthy'] ?? false) === true
            ? $decoded['generation']
            : null;
    }

    private function urlReady(string $url): bool
    {
        return $this->get($url, true) !== null;
    }

    private function get(string $url, bool $requireOk = false): ?string
    {
        $headers = ['Accept: application/json'];
        $token = getenv('PAM_ADMIN_TOKEN');
        if (is_string($token) && $token !== '' && !$requireOk) {
            $headers[] = 'Authorization: Bearer '.$token;
        }
        $context = stream_context_create(['http' => [
            'timeout' => 1,
            'ignore_errors' => true,
            'follow_location' => 0,
            'header' => implode("\r\n", $headers),
        ]]);
        $body = @file_get_contents($url, false, $context, 0, 256 * 1024);
        $status = http_get_last_response_headers()[0] ?? '';
        if (!is_string($body)) {
            return null;
        }
        if ($requireOk && !preg_match('/^HTTP\/\S+ 200\b/', $status)) {
            return null;
        }

        return $body;
    }
}
