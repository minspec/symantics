<?php

declare(strict_types=1);

file_put_contents(dirname(__DIR__) . '/canary.fired', "autoload-canary-executed\n", FILE_APPEND);
