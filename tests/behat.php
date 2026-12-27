<?php

declare(strict_types=1);

use Behat\Config\Config;
use Behat\Config\Profile;
use Behat\Config\Suite;
use Minspec\Symantics\Acceptance\ExperienceContext;

return (new Config())
    ->withProfile(
        (new Profile('default'))
            ->withSuite(
                (new Suite('experience'))
                    ->withPaths(__DIR__ . '/../features')
                    ->withContexts(ExperienceContext::class),
            ),
    );
