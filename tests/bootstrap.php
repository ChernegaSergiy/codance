<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

// Isolated GTK tests must not inherit settings from the user's desktop theme.
putenv('XDG_CONFIG_HOME=' . dirname(__DIR__) . '/.phpunit.cache/config');
putenv('XDG_CACHE_HOME=' . dirname(__DIR__) . '/.phpunit.cache/cache');
putenv('XDG_DATA_HOME=' . dirname(__DIR__) . '/.phpunit.cache/data');
