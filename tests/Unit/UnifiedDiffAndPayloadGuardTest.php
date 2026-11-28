<?php

declare(strict_types=1);

namespace DurableWorkflow\AI\Tests\Unit;

use DurableWorkflow\AI\Exceptions\PayloadLimitExceededException;
use DurableWorkflow\AI\Exceptions\SandboxPatchException;
use DurableWorkflow\AI\Security\PayloadSizeGuard;
use DurableWorkflow\AI\Support\UnifiedDiffApplier;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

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

    public function test_unified_diff_applier_preserves_crlf_and_trailing_blank_lines(): void
    {
        $original = "alpha\r\nbeta\r\n\r\n";
        $patch = "@@ -1,2 +1,2 @@\n alpha\n-beta\n+gamma\n";

        $this->assertSame(
            "alpha\r\ngamma\r\n\r\n",
            UnifiedDiffApplier::apply($original, $patch),
        );
    }

    public function test_unified_diff_applier_rejects_mismatched_context_and_multi_file_diffs(): void
    {
        try {
            UnifiedDiffApplier::apply("alpha\nbeta\n", "@@ -1,2 +1,2 @@\n alpha\n-gamma\n+delta\n");
            $this->fail('Expected SandboxPatchException for mismatched context.');
        } catch (SandboxPatchException $exception) {
            $this->assertStringContainsString('Patch hunk mismatch', $exception->getMessage());
        }

        $this->expectException(SandboxPatchException::class);
        $this->expectExceptionMessage('Multi-file patches');

        UnifiedDiffApplier::apply(
            "alpha\n",
            "@@ -1,1 +1,1 @@\n-alpha\n+beta\n--- a/second.txt\n+++ b/second.txt\n",
        );
    }

    public function test_payload_size_guard_clamps_utf8_outputs_and_rejects_invalid_or_oversized_inputs(): void
    {
        $guard = new PayloadSizeGuard(
            defaultMaxOutputBytes: 24,
            defaultMaxFileBytes: 16,
            truncationMarker: '...[CUT]',
        );

        $this->assertSame('short', $guard->clampOutput('short'));

        $clamped = $guard->clampOutput(str_repeat('é', 30));
        $this->assertLessThanOrEqual(24, strlen($clamped));
        $this->assertStringEndsWith('...[CUT]', $clamped);
        $this->assertNotFalse(json_encode($clamped, JSON_THROW_ON_ERROR));

        $guard->assertInputSize('1234567890123456', 'contents');

        try {
            $guard->clampOutput('hello', 0);
            $this->fail('Expected InvalidArgumentException for non-positive output limit.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('at least 1 byte', $exception->getMessage());
        }

        $this->expectException(PayloadLimitExceededException::class);
        $guard->assertInputSize('12345678901234567', 'contents');
    }
}
