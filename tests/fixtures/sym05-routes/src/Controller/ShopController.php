<?php

declare(strict_types=1);

namespace Fixture\Routes\Controller;

use Fixture\Routes\Vocabulary\Opens;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/shop', name: 'shop_')]
final class ShopController extends AbstractController
{
    #[Route('/show', name: 'show')]
    #[Route('/review', 'review')]
    #[Opens(route: 'web_shop_show')]
    public function show(): Response
    {
        return $this->redirectToRoute('web_shop_show');
    }
}
