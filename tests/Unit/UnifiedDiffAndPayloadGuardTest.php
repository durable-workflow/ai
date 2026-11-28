<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Tests\Unit;

use DurableWorkflow\AI\Exceptions\PayloadLimitExceededException;
use DurableWorkflow\AI\Security\PayloadSizeGuard;
use DurableWorkflow\AI\Support\UnifiedDiffApplier;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class UnifiedDiffAndPayloadGuardTest extends TestCase
{
    public function test_unified_diff_applier_applies_single_and_multi_hunk_patches(): void
    {
        $original = "line1\nline2\nline3\nline4\nline5\n";
        $patch = <<<'DIFF'
--- a/example.txt
+++ b/example.txt
@@ -1,3 +1,3 @@
 line1
-line2
+line2-updated
 line3
@@ -4,2 +4,3 @@
 line4
 line5
+line6
DIFF;

        $this->assertSame(
            "line1\nline2-updated\nline3\nline4\nline5\nline6\n",
            UnifiedDiffApplier::apply($original, $patch),
        );
    }

    public function test_unified_diff_applier_rejects_mismatched_context_deterministically(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Patch hunk mismatch');

        UnifiedDiffApplier::apply("alpha\nbeta\n", "@@ -1,2 +1,2 @@\n alpha\n-gamma\n+delta\n");
    }

    public function test_payload_size_guard_clamps_outputs_and_rejects_oversized_inputs(): void
    {
        $guard = new PayloadSizeGuard(
            defaultMaxOutputBytes: 32,
            defaultMaxFileBytes: 16,
            truncationMarker: '...[CUT]',
        );

        $this->assertSame('short', $guard->clampOutput('short'));

        $clamped = $guard->clampOutput(str_repeat('A', 100));
        $this->assertSame(32, strlen($clamped));
        $this->assertStringEndsWith('...[CUT]', $clamped);

        $guard->assertInputSize('1234567890123456', 'contents');

        $this->expectException(PayloadLimitExceededException::class);
        $guard->assertInputSize('12345678901234567', 'contents');
    }
}
