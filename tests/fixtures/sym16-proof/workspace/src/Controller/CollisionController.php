<?php

declare(strict_types=1);

namespace Fixture\Proof\Controller;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class CollisionController
{
    // Two distinct declaration sites on the same owner method.

    #[Route('/shared-a', name: 'shared_route')]
    #[Route('/shared-b', name: 'shared_route')]
    public function index(): Response
    {
        return new Response('shared', 200, ['Content-Type' => 'text/plain']);
    }
}
