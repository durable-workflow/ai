<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Security;

use DurableWorkflow\AI\Activities\DeleteSnapshotActivity;
use DurableWorkflow\AI\Activities\DestroySandboxActivity;
use DurableWorkflow\AI\Activities\InjectSandboxLossActivity;
use DurableWorkflow\AI\Activities\ProvisionSandboxActivity;
use DurableWorkflow\AI\Activities\ResolveSandboxProviderActivity;
use DurableWorkflow\AI\Activities\RestoreSandboxActivity;
use DurableWorkflow\AI\Activities\ResumeSandboxActivity;
use DurableWorkflow\AI\Activities\Sandbox\DestroySandboxActivity as AtomicDestroySandboxActivity;
use DurableWorkflow\AI\Activities\Sandbox\RestoreSandboxActivity as AtomicRestoreSandboxActivity;
use DurableWorkflow\AI\Activities\Sandbox\SnapshotSandboxActivity as AtomicSnapshotSandboxActivity;
use DurableWorkflow\AI\Activities\SnapshotSandboxActivity;
use DurableWorkflow\AI\Activities\SuspendSandboxActivity;
use DurableWorkflow\AI\Contracts\V1\PayloadRedactor;
use Workflow\V2\Interceptors\ActivityInterceptorContext;
use Workflow\V2\Interceptors\PassthroughWorkerInterceptor;

/**
 * Durable Workflow V2 worker interceptor that redacts activity outputs before
 * they are recorded in workflow history.
 *
 * Internal sandbox lifecycle activities that return opaque handles or snapshot
 * identifiers are excluded by default so handle metadata is never corrupted.
 */
final class RedactingWorkerInterceptor extends PassthroughWorkerInterceptor
{
    /** @var list<class-string> */
    private const DEFAULT_EXCLUDED_ACTIVITIES = [
        ProvisionSandboxActivity::class,
        RestoreSandboxActivity::class,
        ResumeSandboxActivity::class,
        SuspendSandboxActivity::class,
        SnapshotSandboxActivity::class,
        DeleteSnapshotActivity::class,
        DestroySandboxActivity::class,
        InjectSandboxLossActivity::class,
        ResolveSandboxProviderActivity::class,
        AtomicSnapshotSandboxActivity::class,
        AtomicRestoreSandboxActivity::class,
        AtomicDestroySandboxActivity::class,
    ];

    /** @var list<class-string> */
    private readonly array $excludedActivities;

    /**
     * @param  list<class-string>|null  $excludedActivities
     */
    public function __construct(
        private readonly PayloadRedactor $redactor,
        ?array $excludedActivities = null,
    ) {
        $this->excludedActivities = $excludedActivities ?? self::DEFAULT_EXCLUDED_ACTIVITIES;
    }

    public function executeActivity(ActivityInterceptorContext $context, callable $next): mixed
    {
        $result = $next($context);

        if (in_array($context->activityClass, $this->excludedActivities, true)) {
            return $result;
        }

        return $this->redactor->redact($result);
    }
}
