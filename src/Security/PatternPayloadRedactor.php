<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Security;

use Closure;
use DurableWorkflow\AI\Contracts\V1\PayloadRedactor;

/**
 * Default payload redactor that scrubs runtime secret values, sensitive array
 * keys, regex token patterns, and custom redaction hooks.
 */
final class PatternPayloadRedactor implements PayloadRedactor
{
    /** @var list<string> */
    private readonly array $sensitiveKeys;

    /** @var list<string> */
    private readonly array $patterns;

    /** @var list<Closure(mixed): mixed> */
    private array $hooks = [];

    /**
     * @param  list<string>  $sensitiveKeys
     * @param  list<string>  $patterns
     * @param  list<callable(mixed): mixed>  $hooks
     */
    public function __construct(
        private readonly bool $enabled = true,
        private readonly string $mask = '[REDACTED]',
        array $sensitiveKeys = [],
        array $patterns = [],
        array $hooks = [],
        private readonly int $minSecretLength = 4,
    ) {
        $this->sensitiveKeys = array_values(array_map(
            static fn (string $key): string => strtolower($key),
            array_filter($sensitiveKeys, static fn (string $key): bool => $key !== ''),
        ));
        $this->patterns = array_values(array_filter(
            $patterns,
            static fn (string $pattern): bool => $pattern !== '',
        ));

        foreach ($hooks as $hook) {
            $this->hooks[] = Closure::fromCallable($hook);
        }
    }

    /**
     * Register an additional payload redaction hook.
     *
     * @param  callable(mixed): mixed  $hook
     */
    public function addHook(callable $hook): void
    {
        $this->hooks[] = Closure::fromCallable($hook);
    }

    public function redact(mixed $payload, array $secretValues = []): mixed
    {
        if (! $this->enabled) {
            return $payload;
        }

        $normalizedSecrets = $this->normalizeSecrets($secretValues);
        $redacted = $this->redactValue($payload, $normalizedSecrets);

        foreach ($this->hooks as $hook) {
            $redacted = $hook($redacted);
        }

        return $redacted;
    }

    /**
     * @param  list<string>  $secretValues
     */
    private function redactValue(mixed $value, array $secretValues): mixed
    {
        if (is_string($value)) {
            return $this->redactString($value, $secretValues);
        }

        if (! is_array($value)) {
            return $value;
        }

        $result = [];

        foreach ($value as $key => $item) {
            if (is_string($key) && $this->isSensitiveKey($key)) {
                $result[$key] = $this->mask;

                continue;
            }

            $result[$key] = $this->redactValue($item, $secretValues);
        }

        return $result;
    }

    /**
     * @param  list<string>  $secretValues
     */
    private function redactString(string $value, array $secretValues): string
    {
        if ($value === '') {
            return $value;
        }

        if ($secretValues !== []) {
            $value = strtr($value, array_fill_keys($secretValues, $this->mask));
        }

        foreach ($this->patterns as $pattern) {
            $replaced = @preg_replace_callback($pattern, fn (): string => $this->mask, $value);

            if (is_string($replaced)) {
                $value = $replaced;
            }
        }

        return $value;
    }

    private function isSensitiveKey(string $key): bool
    {
        $snake = preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $key);
        $normalized = strtolower(is_string($snake) ? $snake : $key);

        foreach ($this->sensitiveKeys as $sensitive) {
            if ($normalized === $sensitive) {
                return true;
            }

            $pattern = '/(?:^|[^a-z0-9])'.preg_quote($sensitive, '/').'(?:$|[^a-z0-9])/';

            if (preg_match($pattern, $normalized) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $secretValues
     * @return list<string>
     */
    private function normalizeSecrets(array $secretValues): array
    {
        $unique = [];

        foreach ($secretValues as $secret) {
            if (strlen($secret) < $this->minSecretLength) {
                continue;
            }

            $unique[$secret] = true;
        }

        $secrets = array_keys($unique);
        usort($secrets, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $secrets;
    }
}
