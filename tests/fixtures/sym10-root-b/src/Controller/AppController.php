<?php

declare(strict_types=1);

namespace WorkspaceB\Controller;

use WorkspaceB\Vocabulary\Opens;

final class AppController
{
    #[Opens(panel: 'checkout')]
    public function index(): void
    {
    }
}
