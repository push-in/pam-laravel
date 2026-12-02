<?php

declare(strict_types=1);

namespace Pam\Laravel\ValueObjects;

final readonly class ReloadResult
{
    private function __construct(
        public bool $found,
        public bool $ready,
        public ?int $pid,
        public ?int $generation,
        public string $message,
        public bool $restartRequired = false,
    ) {
    }

    public static function pinned(int $pid, string $booted): self
    {
        return new self(true, false, $pid, null, "The PAM master {$pid} booted its entry script from {$booted}; PAM resolves the entry script once at start, so a reload would boot that release again. Restart the cluster once with the stable entry script (`pam start /path/to/pam-entry.php`, published as deploy/pam-entry.php) so reloads switch releases.", true);
    }

    public static function reloaded(int $pid, ?int $generation): self
    {
        $suffix = $generation === null ? '' : " (worker generation {$generation})";

        return new self(true, true, $pid, $generation, "Reloaded the PAM cluster, master PID {$pid}{$suffix}.");
    }

    public static function failed(int $pid, string $reason): self
    {
        return new self(true, false, $pid, null, $reason);
    }

    public static function notRunning(string $stateFile): self
    {
        return new self(false, false, null, null, "No running PAM cluster was found (state file {$stateFile} or the supervised http process). Start it with `pam start /path/to/current/pam.php --state-file {$stateFile}` or `pam artisan pam:process up`.");
    }
}
