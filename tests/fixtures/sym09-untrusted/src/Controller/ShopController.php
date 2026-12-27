<?php

declare(strict_types=1);

namespace Untrusted\App\Controller;

use Untrusted\App\Vocabulary\Opens as Screen;

final class ShopController
{
    #[Screen(route: 'web_shop_show', panel: 'checkout')]
    public function show(): void
    {
    }
}
