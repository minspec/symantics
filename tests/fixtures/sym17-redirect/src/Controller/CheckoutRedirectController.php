<?php

declare(strict_types=1);

namespace App\Controller;

use App\Vocabulary\Obligation;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class CheckoutRedirectController extends AbstractController
{
    #[Route('/shop/checkout', name: 'web_shop_show')]
    public function show(): Response
    {
        return new Response('checkout-page', 200, ['Content-Type' => 'text/plain']);
    }

    #[Route('/shop/review', name: 'web_shop_review')]
    public function review(): Response
    {
        return new Response('review-page', 200, ['Content-Type' => 'text/plain']);
    }

    #[Obligation('checkout.redirect')]
    #[Route('/checkout/start', name: 'web_checkout_start')]
    public function start(): RedirectResponse
    {
        return $this->redirectToRoute('web_shop_show');
    }
}
