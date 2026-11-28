<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Contracts\V1;

use DurableWorkflow\AI\Exceptions\MissingSecretException;

/**
 * Resolves opaque secret names into raw credential values at the activity/worker
 * boundary so secrets never enter durable workflow history.
 */
interface SecretResolver
{
    /**
     * @throws MissingSecretException
     */
    public function resolve(string $name): string;
}
