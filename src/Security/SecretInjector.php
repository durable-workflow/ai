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

        if (is_array($args['env'] ?? null)) {
            [$args['env'], $inlineSecrets] = $this->resolveInlineEnvSecrets($args['env']);
            $secrets = [...$secrets, ...$inlineSecrets];
        }

        if (array_key_exists('env_secrets', $args)) {
            $envSecrets = $args['env_secrets'];
            unset($args['env_secrets']);

            if (array_key_exists('env', $args) && ! is_array($args['env'])) {
                throw new InvalidArgumentException('Tool call env argument must be a map of environment variables.');
            }

            $baseEnv = is_array($args['env'] ?? null) ? $args['env'] : [];
            [$args['env'], $mappedSecrets] = $this->resolveEnvSecretsMap($baseEnv, $envSecrets);
            $secrets = [...$secrets, ...$mappedSecrets];
        }

        return [
            'args' => $args,
            'secrets' => $secrets,
        ];
    }

    /**
     * @param  array<mixed, mixed>  $env
     * @return array{0: array<mixed, mixed>, 1: list<string>}
     */
    private function resolveInlineEnvSecrets(array $env): array
    {
        $resolvedEnv = [];
        $secrets = [];

        foreach ($env as $key => $value) {
            $reference = SecretReference::fromMixed($value);

            if ($reference === null) {
                $resolvedEnv[$key] = $value;

                continue;
            }

            $resolved = $this->resolver->resolve($reference->name);
            $resolvedEnv[$key] = $resolved;
            $secrets[] = $resolved;
        }

        return [$resolvedEnv, $secrets];
    }

    /**
     * @param  array<mixed, mixed>  $targetEnv
     * @return array{0: array<mixed, mixed>, 1: list<string>}
     */
    private function resolveEnvSecretsMap(array $targetEnv, mixed $envSecrets): array
    {
        if (! is_array($envSecrets)) {
            throw new InvalidArgumentException('Tool call env_secrets argument must be a map of env var names to secret names.');
        }

        $secrets = [];

        foreach ($envSecrets as $envVar => $secretRef) {
            if (! is_string($envVar) || trim($envVar) === '') {
                throw new InvalidArgumentException('Tool call env_secrets keys must be non-empty environment variable names.');
            }

            $secretName = $this->extractSecretName($envVar, $secretRef);
            $resolved = $this->resolver->resolve($secretName);
            $targetEnv[$envVar] = $resolved;
            $secrets[] = $resolved;
        }

        return [$targetEnv, $secrets];
    }

    private function extractSecretName(string $envVar, mixed $secretRef): string
    {
        $reference = SecretReference::fromMixed($secretRef);

        if ($reference !== null) {
            return $reference->name;
        }

        if (is_string($secretRef) && trim($secretRef) !== '') {
            return $secretRef;
        }

        throw new InvalidArgumentException("Tool call env_secrets entry [{$envVar}] must reference a non-empty secret name.");
    }
}
