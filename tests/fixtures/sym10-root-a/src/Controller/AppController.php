<?php

declare(strict_types=1);

namespace WorkspaceA\Controller;

use WorkspaceA\Vocabulary\Opens;

final class AppController
{
    #[Opens(panel: 'checkout')]
    public function index(): void
    {
    }
}
