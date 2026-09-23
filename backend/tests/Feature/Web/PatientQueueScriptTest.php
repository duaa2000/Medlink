<?php

namespace Tests\Feature\Web;

use Tests\TestCase;

class PatientQueueScriptTest extends TestCase
{
    public function test_queue_tracking_renders_one_server_sourced_status_sentence(): void
    {
        $script = file_get_contents(public_path('js/patient/queue.js'));

        $this->assertIsString($script);
        $renderSteps = substr($script, (int) strpos($script, 'function renderSteps'));
        $renderSteps = substr($renderSteps, 0, (int) strpos($renderSteps, 'function stopUpdates'));

        $this->assertSame(2, substr_count($renderSteps, 'container.appendChild(step('));
        $this->assertStringContainsString('const statusMessage = (sessionState && sessionState.message) || (', $renderSteps);
        $this->assertSame(1, substr_count($renderSteps, 'بدأ الطبيب باستقبال المرضى'));
        $this->assertSame(1, substr_count($renderSteps, 'لم يبدأ الطبيب باستقبال المرضى'));
        $this->assertStringContainsString('statusMessage,', $renderSteps);
        $this->assertStringContainsString("      '',", $renderSteps);
        $this->assertStringNotContainsString("'بدأ الطبيب باستقبال المرضى',", $renderSteps);
        $this->assertStringNotContainsString('الجلسة جارية الآن', $renderSteps);
        $this->assertStringNotContainsString('بانتظار بدء الجلسة', $renderSteps);
    }
}