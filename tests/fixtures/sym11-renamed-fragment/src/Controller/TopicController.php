<?php

declare(strict_types=1);

namespace App\Controller;

use App\Event\NotePublishedEvent;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[Route('/topics')]
final class TopicController
{
    #[Route('/{slug}', name: 'topic_view', methods: ['GET'])]
    public function show(object $topic): string
    {
        return 'topic/view.html.twig';
    }

    #[Route('/{slug}/notes/new', name: 'topic_note_new', methods: ['POST'])]
    public function createNote(object $note, EventDispatcherInterface $eventDispatcher): void
    {
        $eventDispatcher->dispatch(new NotePublishedEvent($note));
    }
}
