<?php

declare(strict_types=1);

namespace Minspec\Symantics\Research\Retrieval;

/**
 * Deterministic serialization of corpus documents and natural-language queries
 * for SQLite FTS5 indexing and local Ollama embedding generation.
 */
final class DocumentSerializer
{
    public const string SERIALIZATION_VERSION = 'sym15-doc-v1';
    public const string SERIALIZATION_FORMAT = '[domain] path (language, relation_kind): text';

    /** @var array<string, true> */
    private const array STOPWORDS = [
        'a' => true,
        'about' => true,
        'an' => true,
        'and' => true,
        'are' => true,
        'as' => true,
        'at' => true,
        'be' => true,
        'been' => true,
        'being' => true,
        'by' => true,
        'can' => true,
        'could' => true,
        'do' => true,
        'does' => true,
        'did' => true,
        'else' => true,
        'for' => true,
        'from' => true,
        'had' => true,
        'has' => true,
        'have' => true,
        'how' => true,
        'if' => true,
        'in' => true,
        'into' => true,
        'is' => true,
        'it' => true,
        'its' => true,
        'no' => true,
        'not' => true,
        'of' => true,
        'on' => true,
        'onto' => true,
        'or' => true,
        'other' => true,
        'should' => true,
        'some' => true,
        'somebody' => true,
        'someone' => true,
        'that' => true,
        'the' => true,
        'their' => true,
        'them' => true,
        'then' => true,
        'there' => true,
        'these' => true,
        'they' => true,
        'this' => true,
        'to' => true,
        'was' => true,
        'were' => true,
        'what' => true,
        'when' => true,
        'where' => true,
        'which' => true,
        'while' => true,
        'who' => true,
        'why' => true,
        'will' => true,
        'with' => true,
        'would' => true,
    ];

    /**
     * @param array<string, mixed> $document
     */
    public static function serializeDocument(array $document): string
    {
        return sprintf(
            '[%s] %s (%s, %s): %s',
            (string) ($document['domain'] ?? ''),
            (string) ($document['path'] ?? ''),
            (string) ($document['language'] ?? ''),
            (string) ($document['relation_kind'] ?? ''),
            (string) ($document['text'] ?? ''),
        );
    }

    /**
     * @param array<string, mixed> $query
     */
    public static function serializeQuery(array $query): string
    {
        return trim((string) ($query['text'] ?? ''));
    }

    /**
     * Produces FTS5-safe lowercase alphanumeric query terms from natural-language
     * or identifier-bearing queries, splitting camelCase and stripping stopwords.
     *
     * @return list<string>
     */
    public static function tokenizeForFts(string $queryText): array
    {
        $rawParts = preg_split('/[^a-zA-Z0-9]+/', $queryText, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($rawParts)) {
            return [];
        }

        $tokens = [];
        $seen = [];

        $addToken = static function (string $candidate) use (&$tokens, &$seen): void {
            $norm = strtolower($candidate);
            if (strlen($norm) < 2) {
                return;
            }
            if (isset(self::STOPWORDS[$norm])) {
                return;
            }
            if (isset($seen[$norm])) {
                return;
            }
            $seen[$norm] = true;
            $tokens[] = $norm;
        };

        foreach ($rawParts as $part) {
            $addToken($part);

            // Split camelCase / PascalCase identifiers into constituent words as well.
            $camelSplit = preg_replace('/([a-z0-9])([A-Z])/', '$1 $2', $part);
            if (is_string($camelSplit) && $camelSplit !== $part) {
                foreach (explode(' ', $camelSplit) as $sub) {
                    $addToken($sub);
                }
            }
        }

        return $tokens;
    }
}
