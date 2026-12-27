<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Event\NotePublishedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class NoteAlertSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
        private TranslatorInterface $translator,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            NotePublishedEvent::class => 'onNotePublished',
        ];
    }

    public function onNotePublished(NotePublishedEvent $event): string
    {
        $note = $event->getNote();
        $topic = $note->getTopic();

        $link = $this->urlGenerator->generate('topic_view', [
            'slug' => $topic->getSlug(),
            '_fragment' => 'note_' . $note->getId(),
        ], UrlGeneratorInterface::ABSOLUTE_URL);

        return $this->translator->trans('alert.note_published.body', [
            'title' => $topic->getTitle(),
            'link' => $link,
        ]);
    }
}
