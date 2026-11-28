<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Contracts\V1;

/**
 * Masks sensitive values in payloads before they are persisted in workflow
 * history or exposed to operator UIs.
 */
interface PayloadRedactor
{
    /**
     * @param  list<string>  $secretValues  Additional runtime secret values to scrub from strings.
     */
    public function redact(mixed $payload, array $secretValues = []): mixed;
}
