<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}

$process = proc_open(
    [dirname(__DIR__) . '/bin/release-gate'],
    [STDIN, STDOUT, STDERR],
    $pipes,
    dirname(__DIR__),
);
if (!is_resource($process)) {
    fwrite(STDERR, "Cannot start mandatory release gate.\n");
    exit(1);
}
exit(proc_close($process));
