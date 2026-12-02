<?php

declare(strict_types=1);

// Stable `pam start` entry script for symlinked release layouts such as
//   /srv/app/pam-entry.php   (this file)
//   /srv/app/current -> releases/20260725-120000
// PAM resolves the entry script once, when the cluster starts. Keeping this
// file outside the releases lets every reload (SIGHUP, `pam artisan pam:reload`
// or `pam artisan pam:deploy --local`) boot the release `current` points to.

$release = realpath(getenv('PAM_RELEASE_PATH') ?: __DIR__.'/current');
if ($release === false || !is_file($release.'/pam.php')) {
    fwrite(STDERR, "pam-entry: no PAM application found at the current release\n");
    exit(70);
}

require $release.'/vendor/autoload.php';
require $release.'/pam.php';
