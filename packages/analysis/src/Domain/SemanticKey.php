<?php

declare(strict_types=1);

namespace Minspec\Symantics\Analysis\Domain;

use InvalidArgumentException;

final readonly class SemanticKey
{
    private const string DOMAIN_PATTERN = '/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)*$/';
    private const string DISALLOWED_VALUE_PATTERN = '/(^ | $|[\x00-\x1f\x7f-\x9f])/u';

    public function __construct(
        public string $domain,
        public string $value,
    ) {
        if (!self::isValidDomain($this->domain)) {
            throw new InvalidArgumentException(sprintf(
                'Semantic domain "%s" violates v1 domain pattern.',
                $this->domain,
            ));
        }
        if (!self::isValidValue($this->value)) {
            throw new InvalidArgumentException('Semantic value must be non-empty valid UTF-8 with no outer ASCII spaces or control characters.');
        }
    }

    public static function isValidDomain(string $domain): bool
    {
        return preg_match(self::DOMAIN_PATTERN, $domain) === 1;
    }

    public static function isValidValue(string $value): bool
    {
        if ($value === '') {
            return false;
        }
        if (preg_match('//u', $value) !== 1) {
            return false;
        }

        return preg_match(self::DISALLOWED_VALUE_PATTERN, $value) !== 1;
    }

    public static function isReservedFrameworkDomain(string $domain): bool
    {
        return $domain === 'symfony' || str_starts_with($domain, 'symfony.');
    }

    public function id(): string
    {
        return $this->domain . ':' . $this->value;
    }

    public function equals(self $other): bool
    {
        return $this->domain === $other->domain && $this->value === $other->value;
    }

    /**
     * @return array{domain: string, value: string}
     */
    public function toArray(): array
    {
        return [
            'domain' => $this->domain,
            'value' => $this->value,
        ];
    }
}
