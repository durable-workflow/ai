<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Security;

use DurableWorkflow\AI\Contracts\V1\PayloadRedactor;
use Workflow\V2\Interceptors\ActivityInterceptorContext;
use Workflow\V2\Interceptors\PassthroughWorkerInterceptor;

/**
 * Durable Workflow V2 worker interceptor that redacts activity outputs before
 * they are recorded in workflow history.
 */
final class RedactingWorkerInterceptor extends PassthroughWorkerInterceptor
{
    public function __construct(
        private readonly PayloadRedactor $redactor,
    ) {}

    public function executeActivity(ActivityInterceptorContext $context, callable $next): mixed
    {
        return $this->redactor->redact($next($context));
    }
}
