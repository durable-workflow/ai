<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Security;

use DurableWorkflow\AI\Contracts\V1\SecretResolver;
use DurableWorkflow\AI\Exceptions\MissingSecretException;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

/**
 * Resolves explicitly registered secrets from Laravel configuration.
 *
 * Fails closed when a secret name is not registered or resolves to an empty
 * string so workflow arguments cannot read arbitrary worker environment
 * variables.
 */
final class ConfigSecretResolver implements SecretResolver
{
    public function __construct(
        private readonly ConfigRepository $config,
    ) {}

    public function resolve(string $name): string
    {
        $normalized = trim($name);

        if ($normalized === '') {
            throw new MissingSecretException('Secret name must not be empty.');
        }

        $values = $this->config->get('durable-workflow-ai.secrets.values', []);

        if (! is_array($values) || ! array_key_exists($normalized, $values)) {
            throw new MissingSecretException(
                "Secret [{$normalized}] is not configured in durable-workflow-ai.secrets.values.",
            );
        }

        $value = $values[$normalized];

        if (! is_string($value) || $value === '') {
            throw new MissingSecretException(
                "Secret [{$normalized}] resolved to an empty or non-string value.",
            );
        }

        return $value;
    }
}
