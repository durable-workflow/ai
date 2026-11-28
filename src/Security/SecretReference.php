<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Security;

use InvalidArgumentException;

/**
 * Serializable, history-safe reference to a named secret.
 *
 * Workflows pass a SecretReference instead of a raw credential so only the
 * secret name is recorded in workflow history; activities resolve the secret
 * value at execution time via SecretResolver.
 */
final class SecretReference
{
    public const MARKER_KEY = '__durable_ai_secret__';

    public function __construct(
        public readonly string $name,
    ) {
        if ($name === '' || trim($name) === '') {
            throw new InvalidArgumentException('Secret reference name must not be empty.');
        }
    }

    public static function named(string $name): self
    {
        return new self($name);
    }

    /**
     * @return array{__durable_ai_secret__: string}
     */
    public function toArray(): array
    {
        return [
            self::MARKER_KEY => $this->name,
        ];
    }

    public static function isReference(mixed $value): bool
    {
        return self::fromMixed($value) !== null;
    }

    public static function fromMixed(mixed $value): ?self
    {
        if ($value instanceof self) {
            return $value;
        }

        if (! is_array($value) || count($value) !== 1 || ! array_key_exists(self::MARKER_KEY, $value)) {
            return null;
        }

        $name = $value[self::MARKER_KEY];

        if (! is_string($name) || trim($name) === '') {
            return null;
        }

        return new self($name);
    }
}
