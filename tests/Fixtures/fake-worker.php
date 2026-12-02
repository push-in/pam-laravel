<?php

// Started by fake-master.php as `fake-worker.php __zygote <entry>`; only its command line matters.
$deadline = microtime(true) + 60;
while (microtime(true) < $deadline) {
    usleep(50_000);
}
