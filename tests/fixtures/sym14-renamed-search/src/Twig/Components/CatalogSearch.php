<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Repository\ItemRepository;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveProp;

#[AsLiveComponent]
final class CatalogSearch
{
    #[LiveProp(writable: true)]
    public string $term = '';

    public function __construct(
        private readonly ItemRepository $itemRepository,
    ) {
    }

    /**
     * @return list<object>
     */
    public function getItems(): array
    {
        return $this->itemRepository->findMatching($this->term);
    }
}
