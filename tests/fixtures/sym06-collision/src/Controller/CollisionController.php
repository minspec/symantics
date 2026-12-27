<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class CollisionController
{
    #[Route('/first', name: 'shared_route')]
    public function first(): Response
    {
        return new Response('first-route', 200, ['Content-Type' => 'text/plain']);
    }

    #[Route('/second', name: 'shared_route')]
    public function second(): Response
    {
        return new Response('second-route', 200, ['Content-Type' => 'text/plain']);
    }
}
