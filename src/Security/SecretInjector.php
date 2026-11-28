<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Security;

use DurableWorkflow\AI\Contracts\V1\SecretResolver;
use InvalidArgumentException;

/**
 * Resolves opaque secret references in tool call arguments at the activity
 * boundary, returning both the execution-ready arguments and the list of
 * resolved secret values so callers can scrub them from outputs.
 */
final class SecretInjector
{
    public function __construct(
        private readonly SecretResolver $resolver,
    ) {}

    /**
     * @param  array<string, mixed>  $args
     * @return array{args: array<string, mixed>, secrets: list<string>}
     */
    public function injectToolArgs(array $args): array
    {
        $secrets = [];
        $env = $args['env'] ?? [];

        if (is_array($env)) {
            $resolvedEnv = [];

            foreach ($env as $key => $value) {
                $reference = SecretReference::fromMixed($value);

                if ($reference !== null) {
                    $resolved = $this->resolver->resolve($reference->name);
                    $resolvedEnv[$key] = $resolved;
                    $secrets[] = $resolved;

                    continue;
                }

                $resolvedEnv[$key] = $value;
            }

            if ($resolvedEnv !== [] || array_key_exists('env', $args)) {
                $args['env'] = $resolvedEnv;
            }
        }

        if (array_key_exists('env_secrets', $args)) {
            $envSecrets = $args['env_secrets'];
            unset($args['env_secrets']);

            if (! is_array($envSecrets)) {
                throw new InvalidArgumentException('Tool call env_secrets argument must be a map of env var names to secret names.');
            }

            $targetEnv = is_array($args['env'] ?? null) ? $args['env'] : [];

            foreach ($envSecrets as $envVar => $secretRef) {
                if (! is_string($envVar) || trim($envVar) === '') {
                    throw new InvalidArgumentException('Tool call env_secrets keys must be non-empty environment variable names.');
                }

                $reference = SecretReference::fromMixed($secretRef);
                $secretName = $reference !== null
                    ? $reference->name
                    : (is_string($secretRef) ? $secretRef : '');

                if (trim($secretName) === '') {
                    throw new InvalidArgumentException("Tool call env_secrets entry [{$envVar}] must reference a non-empty secret name.");
                }

                $resolved = $this->resolver->resolve($secretName);
                $targetEnv[$envVar] = $resolved;
                $secrets[] = $resolved;
            }

            $args['env'] = $targetEnv;
        }

        return [
            'args' => $args,
            'secrets' => $secrets,
        ];
    }
}
