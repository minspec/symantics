<?php

declare(strict_types=1);

namespace Fixture\App\Controller;

use Fixture\Vocab\Opens as Screen;

final class ShopController
{
    #[Screen(route: 'web_shop_show', panel: 'checkout')]
    public function show(): void
    {
    }
}
