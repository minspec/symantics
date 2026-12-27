<?php

declare(strict_types=1);

namespace Fixture\Lsp\Controller;

use Fixture\Vocab\Opens as Screen;

final class UnicodeShopController
{
    /*🔷*/ #[Screen(panel: 'checkout', route: 'web_shop_show'), Screen(panel: 'billing', route: 'web_shop_show')]
    public function index(): void
    {
    }
}
