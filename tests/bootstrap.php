<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

$home = sys_get_temp_dir().'/stack-scout-phpunit-registry';

if (! is_dir($home) && ! mkdir($home, 0700, true) && ! is_dir($home)) {
    throw new RuntimeException('Could not create the test registry home.');
}

foreach (glob($home.'/*') ?: [] as $path) {
    if (is_file($path)) {
        unlink($path);
    }
}

putenv('STACK_SCOUT_HOME='.$home);
$_ENV['STACK_SCOUT_HOME'] = $home;
$_SERVER['STACK_SCOUT_HOME'] = $home;
