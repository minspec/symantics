<?php

declare(strict_types=1);

namespace App\Event;

final readonly class NotePublishedEvent
{
    public function __construct(
        private object $note,
    ) {
    }

    public function getNote(): object
    {
        return $this->note;
    }
}
