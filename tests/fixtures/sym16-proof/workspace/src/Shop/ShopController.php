<?php

declare(strict_types=1);

namespace Fixture\Proof\Shop;

use Fixture\Proof\Vocabulary\Opens;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/shop', name: 'shop_')]
final class ShopController extends AbstractController
{
    #[Route('/show', name: 'show')]
    #[Opens(panel: 'checkout', route: 'web_shop_show')]
    public function show(): Response
    {
        return $this->redirectToRoute('web_shop_show');
    }
}
