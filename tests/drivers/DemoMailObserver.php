<?php

declare(strict_types=1);

namespace Minspec\Symantics\Drivers;

use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Independent Mail & DOM observer for the pinned Symfony Demo application.
 *
 * Boots the disposable Demo's own App\Kernel('test', true) in an isolated PHP
 * subprocess with MAILER_DSN=null://null (never sending external mail), posts
 * a real CSRF-protected comment from john_user on a different author's post,
 * inspects the Symfony profiler events + mailer collectors BEFORE following the
 * 303 redirect, parses the captured HTML email with DomCrawler, and verifies
 * whether the decoded #fragment matches exactly one anchor inside the exact
 * rendered .post-comment row containing the newly submitted comment text.
 */
final class DemoMailObserver
{
    /**
     * @return array{
     *   status_code: int,
     *   redirect_location: ?string,
     *   request_method: string,
     *   request_path: string,
     *   profiler_token: ?string,
     *   post_slug: string,
     *   post_title: string,
     *   post_author_username: string,
     *   post_author_email: string,
     *   reader_username: string,
     *   comment_id: ?int,
     *   comment_text: string,
     *   comment_persisted: bool,
     *   csrf_token_present: bool,
     *   event_dispatched: bool,
     *   dispatched_events: list<string>,
     *   executed_listeners: list<array{event: string, listener: string}>,
     *   notification_listener_executed: bool,
     *   email_count: int,
     *   email_recipients: list<string>,
     *   email_to: ?string,
     *   email_subject: ?string,
     *   email_href: ?string,
     *   email_origin_valid: bool,
     *   email_path: ?string,
     *   email_fragment: ?string,
     *   destination_status_code: int,
     *   rendered_text_present: bool,
     *   matching_comment_rows: int,
     *   anchor_matches_comment_row: bool,
     *   rendered_anchors_in_row: list<string>,
     *   document_fragment_matches: int,
     *   rendered_html_has_reply_anchor: bool
     * }
     */
    public function observeCommentNotification(
        string $demoDir,
        ?string $commentText = null,
    ): array {
        $uniqueText = $commentText ?? ('SymanticsCheckComment' . bin2hex(random_bytes(6)));

        $script = <<<'PHP'
$demoDir = $argv[1];
$commentText = $argv[2];

require $demoDir . '/vendor/autoload.php';

if (class_exists(\Symfony\Component\Dotenv\Dotenv::class) && is_file($demoDir . '/.env')) {
    (new \Symfony\Component\Dotenv\Dotenv())->bootEnv($demoDir . '/.env');
}

$_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'test';
$_SERVER['APP_DEBUG'] = $_ENV['APP_DEBUG'] = '1';
$_SERVER['MAILER_DSN'] = $_ENV['MAILER_DSN'] = 'null://null';

$kernel = new \App\Kernel('test', true);
$kernel->boot();

/** @var \Symfony\Bundle\FrameworkBundle\KernelBrowser $client */
$client = $kernel->getContainer()->get('test.client');
$client->followRedirects(false);
$testContainer = $client->getContainer();

/** @var \App\Repository\UserRepository $userRepo */
$userRepo = $testContainer->get(\App\Repository\UserRepository::class);
/** @var \App\Repository\PostRepository $postRepo */
$postRepo = $testContainer->get(\App\Repository\PostRepository::class);

$reader = $userRepo->findOneByUsername('john_user');
if (!$reader instanceof \App\Entity\User) {
    throw new \RuntimeException('Demo fixture user john_user not found.');
}

$targetPost = null;
foreach ($postRepo->findBy([], ['publishedAt' => 'DESC'], 20) as $candidate) {
    $author = $candidate->getAuthor();
    if ($author !== null && $author->getUsername() !== $reader->getUsername()) {
        $targetPost = $candidate;
        break;
    }
}
if (!$targetPost instanceof \App\Entity\Post) {
    throw new \RuntimeException('No Demo post authored by a user different from john_user was found.');
}

$postSlug = (string) $targetPost->getSlug();
$postTitle = (string) $targetPost->getTitle();
$postAuthor = $targetPost->getAuthor();
$postAuthorUsername = (string) $postAuthor->getUsername();
$postAuthorEmail = (string) $postAuthor->getEmail();
$expectedPath = '/en/blog/posts/' . $postSlug;
$requestPath = '/en/blog/comment/' . $postSlug . '/new';

$client->loginUser($reader);

$getCrawler = $client->request('GET', $expectedPath);
$getStatus = $client->getResponse()->getStatusCode();
if ($getStatus !== 200) {
    throw new \RuntimeException(sprintf('Expected HTTP 200 on GET %s, got %d', $expectedPath, $getStatus));
}

$form = $getCrawler->selectButton('Publish comment')->form();
$formValues = $form->getPhpValues();
$csrfToken = $formValues['comment']['_token'] ?? null;
$csrfTokenPresent = is_string($csrfToken) && trim($csrfToken) !== '';

// Enable profiler strictly for the comment POST request.
$client->enableProfiler();
$client->submit($form, [
    'comment[content]' => $commentText,
]);

$postResponse = $client->getResponse();
$statusCode = $postResponse->getStatusCode();
$redirectLocation = $postResponse->headers->get('Location');

$profile = $client->getProfile();
$profilerToken = $profile !== null ? $profile->getToken() : null;

$dispatchedEvents = [];
$executedListeners = [];
$eventDispatched = false;
$notificationListenerExecuted = false;

if ($profile !== null && $profile->hasCollector('events')) {
    /** @var \Symfony\Component\HttpKernel\DataCollector\EventDataCollector $eventsCollector */
    $eventsCollector = $profile->getCollector('events');
    $calledRaw = $eventsCollector->getCalledListeners();
    $called = $calledRaw instanceof \Symfony\Component\VarDumper\Cloner\Data
        ? $calledRaw->getValue(true)
        : (is_array($calledRaw) ? $calledRaw : []);

    foreach ($called as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $evName = (string) ($entry['event'] ?? '');
        $pretty = (string) ($entry['pretty'] ?? '');
        if ($evName !== '' && !in_array($evName, $dispatchedEvents, true)) {
            $dispatchedEvents[] = $evName;
        }
        if ($evName === \App\Event\CommentCreatedEvent::class) {
            $eventDispatched = true;
            $executedListeners[] = [
                'event' => $evName,
                'listener' => $pretty,
            ];
            if (str_contains($pretty, 'CommentNotificationSubscriber::onCommentCreated')) {
                $notificationListenerExecuted = true;
            }
        }
    }
}

$emailCount = 0;
$emailRecipients = [];
$emailTo = null;
$emailSubject = null;
$emailHtml = null;

if ($profile !== null && $profile->hasCollector('mailer')) {
    /** @var \Symfony\Component\Mailer\DataCollector\MessageDataCollector $mailerCollector */
    $mailerCollector = $profile->getCollector('mailer');
    $messageEvents = $mailerCollector->getEvents();
    $sentMessages = [];
    foreach ($messageEvents->getEvents() as $msgEvent) {
        if (!$msgEvent->isQueued()) {
            $sentMessages[] = $msgEvent->getMessage();
        }
    }
    $emailCount = count($sentMessages);
    if ($emailCount >= 1) {
        $firstMessage = $sentMessages[0];
        if ($firstMessage instanceof \Symfony\Component\Mime\Email) {
            foreach ($firstMessage->getTo() as $addr) {
                $emailRecipients[] = $addr->getAddress();
            }
            if (count($emailRecipients) === 1) {
                $emailTo = $emailRecipients[0];
            }
            $emailSubject = $firstMessage->getSubject();
            $htmlBody = $firstMessage->getHtmlBody();
            $emailHtml = is_string($htmlBody) ? $htmlBody : null;
        }
    }
}

// Verify comment persistence in the disposable test database.
/** @var \Doctrine\ORM\EntityManagerInterface $em */
$em = $client->getContainer()->get('doctrine.orm.entity_manager');
$em->clear();
$persistedComment = $em->getRepository(\App\Entity\Comment::class)->findOneBy([
    'content' => $commentText,
]);
$commentPersisted = $persistedComment instanceof \App\Entity\Comment;
$commentId = $commentPersisted ? $persistedComment->getId() : null;

// Parse captured HTML email with DomCrawler to extract the link & decode its #fragment.
$emailHref = null;
$emailOriginValid = false;
$emailPath = null;
$emailFragment = null;

if (is_string($emailHtml) && $emailHtml !== '') {
    $mailCrawler = new \Symfony\Component\DomCrawler\Crawler($emailHtml);
    $links = $mailCrawler->filter('a[href]');
    if ($links->count() >= 1) {
        $emailHref = $links->first()->attr('href');
    }
}

if (is_string($emailHref) && $emailHref !== '') {
    $parts = parse_url($emailHref);
    if (is_array($parts)) {
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = (string) ($parts['path'] ?? '');
        $emailPath = $path !== '' ? $path : null;
        $emailOriginValid = in_array($scheme, ['http', 'https'], true)
            && in_array($host, ['localhost', '127.0.0.1'], true)
            && $path === $expectedPath;
        if (isset($parts['fragment']) && $parts['fragment'] !== '') {
            $emailFragment = rawurldecode($parts['fragment']);
        }
    }
}

// Request only the validated local path (never an external origin) and inspect the rendered DOM.
$localPath = $emailOriginValid && is_string($emailPath) ? $emailPath : $expectedPath;
$destCrawler = $client->request('GET', $localPath);
$destStatus = $client->getResponse()->getStatusCode();
$renderedHtml = (string) $client->getResponse()->getContent();
$renderedTextPresent = str_contains($renderedHtml, $commentText);

$matchingCommentRows = 0;
$renderedAnchorsInRow = [];
$matchingAnchorsInTargetRow = 0;

$destCrawler->filter('.post-comment')->each(static function (\Symfony\Component\DomCrawler\Crawler $row) use (
    $commentText,
    $emailFragment,
    &$matchingCommentRows,
    &$renderedAnchorsInRow,
    &$matchingAnchorsInTargetRow,
): void {
    if (!str_contains($row->text('', true), $commentText)) {
        return;
    }
    $matchingCommentRows++;

    $row->filter('a[name]')->each(static function (\Symfony\Component\DomCrawler\Crawler $a) use (
        $emailFragment,
        &$renderedAnchorsInRow,
        &$matchingAnchorsInTargetRow,
    ): void {
        $name = $a->attr('name');
        if (is_string($name) && $name !== '') {
            $renderedAnchorsInRow[] = $name;
            if ($emailFragment !== null && $name === $emailFragment) {
                $matchingAnchorsInTargetRow++;
            }
        }
    });

    $row->filter('[id]')->each(static function (\Symfony\Component\DomCrawler\Crawler $el) use (
        $emailFragment,
        &$renderedAnchorsInRow,
        &$matchingAnchorsInTargetRow,
    ): void {
        $id = $el->attr('id');
        if (is_string($id) && $id !== '') {
            $renderedAnchorsInRow[] = $id;
            if ($emailFragment !== null && $id === $emailFragment) {
                $matchingAnchorsInTargetRow++;
            }
        }
    });
});

$documentFragmentMatches = 0;
if ($emailFragment !== null && $emailFragment !== '') {
    $destCrawler->filter('a[name], [id]')->each(static function (\Symfony\Component\DomCrawler\Crawler $el) use (
        $emailFragment,
        &$documentFragmentMatches,
    ): void {
        $name = $el->attr('name');
        $id = $el->attr('id');
        if ($name === $emailFragment || $id === $emailFragment) {
            $documentFragmentMatches++;
        }
    });
}

$anchorMatchesCommentRow = $destStatus === 200
    && $renderedTextPresent
    && $emailOriginValid
    && $emailFragment !== null
    && $emailFragment !== ''
    && $matchingCommentRows === 1
    && $matchingAnchorsInTargetRow === 1;

$kernel->shutdown();

echo json_encode([
    'status_code' => $statusCode,
    'redirect_location' => $redirectLocation,
    'request_method' => 'POST',
    'request_path' => $requestPath,
    'profiler_token' => $profilerToken,
    'post_slug' => $postSlug,
    'post_title' => $postTitle,
    'post_author_username' => $postAuthorUsername,
    'post_author_email' => $postAuthorEmail,
    'reader_username' => $reader->getUsername(),
    'comment_id' => $commentId,
    'comment_text' => $commentText,
    'comment_persisted' => $commentPersisted,
    'csrf_token_present' => $csrfTokenPresent,
    'event_dispatched' => $eventDispatched,
    'dispatched_events' => $dispatchedEvents,
    'executed_listeners' => $executedListeners,
    'notification_listener_executed' => $notificationListenerExecuted,
    'email_count' => $emailCount,
    'email_recipients' => $emailRecipients,
    'email_to' => $emailTo,
    'email_subject' => $emailSubject,
    'email_href' => $emailHref,
    'email_origin_valid' => $emailOriginValid,
    'email_path' => $emailPath,
    'email_fragment' => $emailFragment,
    'destination_status_code' => $destStatus,
    'rendered_text_present' => $renderedTextPresent,
    'matching_comment_rows' => $matchingCommentRows,
    'anchor_matches_comment_row' => $anchorMatchesCommentRow,
    'rendered_anchors_in_row' => array_values(array_unique($renderedAnchorsInRow)),
    'document_fragment_matches' => $documentFragmentMatches,
    'rendered_html_has_reply_anchor' => str_contains($renderedHtml, 'name="reply_'),
], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
PHP;

        $env = array_merge($_ENV, [
            'APP_ENV' => 'test',
            'APP_DEBUG' => '1',
            'MAILER_DSN' => 'null://null',
        ]);

        $process = new Process(
            [PHP_BINARY, '-r', $script, $demoDir, $uniqueText],
            $demoDir,
            $env,
        );
        $process->setTimeout(120);
        $process->run();

        if (!$process->isSuccessful()) {
            throw new RuntimeException(sprintf(
                "DemoMailObserver subprocess failed in %s (exit %d):\n--- stdout ---\n%s\n--- stderr ---\n%s",
                $demoDir,
                $process->getExitCode() ?? -1,
                $process->getOutput(),
                $process->getErrorOutput(),
            ));
        }

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);

        /** @phpstan-ignore-next-line */
        return $decoded;
    }

    /**
     * Converts a DemoMailObserver capture into the request-specific runtime
     * observation record handed to `vendor/bin/symantics explain --stdin-json`.
     *
     * @param array<string, mixed> $obs
     * @return array<string, mixed>
     */
    public static function buildSymanticsObservationRecord(array $obs): array
    {
        /** @var list<array{event: string, listener: string}> $listeners */
        $listeners = is_array($obs['executed_listeners'] ?? null) ? $obs['executed_listeners'] : [];
        $eventRecords = [];
        $listenerNames = [];

        foreach ($listeners as $entry) {
            $event = (string) ($entry['event'] ?? '');
            $listener = (string) ($entry['listener'] ?? '');
            if ($listener !== '') {
                $listenerNames[] = $listener;
            }
            $eventRecords[] = [
                'event' => $event,
                'listener' => $listener,
                'executed' => true,
            ];
        }

        return [
            'kind' => 'request',
            'method' => (string) ($obs['request_method'] ?? 'POST'),
            'path' => (string) ($obs['request_path'] ?? ''),
            'status_code' => (int) ($obs['status_code'] ?? 0),
            'redirect_location' => $obs['redirect_location'] ?? null,
            'profiler_token' => $obs['profiler_token'] ?? null,
            'events' => $eventRecords,
            'executed_listeners' => array_values(array_unique($listenerNames)),
            'emails' => [
                [
                    'to' => is_array($obs['email_recipients'] ?? null) ? $obs['email_recipients'] : [],
                    'href' => $obs['email_href'] ?? null,
                    'fragment' => $obs['email_fragment'] ?? null,
                ],
            ],
        ];
    }
}
