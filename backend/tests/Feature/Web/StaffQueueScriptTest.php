<?php

namespace Tests\Feature\Web;

use Tests\TestCase;

class StaffQueueScriptTest extends TestCase
{
    public function test_the_time_column_falls_back_to_an_actual_timestamp_for_terminal_visits(): void
    {
        $script = file_get_contents(public_path('js/staff/ui.js'));

        $this->assertIsString($script);
        $timeCellText = substr($script, (int) strpos($script, 'function timeCellText'));
        $timeCellText = substr($timeCellText, 0, (int) strpos($timeCellText, 'function queueRow'));

        // Non-terminal visits still render expected_time, unchanged.
        $this->assertStringContainsString('Api.formatTime(visit.expected_time)', $timeCellText);

        // completed uses the genuine domain timestamp; cancelled/no_show fall
        // back to the generic updated_at rather than showing a bare dash.
        $this->assertStringContainsString("visit.status === 'completed' ? visit.ended_at : visit.updated_at", $timeCellText);

        // Only used for the terminal set — expected_time is correctly null there.
        $this->assertStringContainsString("['completed', 'cancelled', 'no_show']", $script);

        $queueRow = substr($script, (int) strpos($script, 'function queueRow'));
        $this->assertStringContainsString("row.appendChild(el('span', 'ml-cell-time', timeCellText(visit)));", $queueRow);
    }
}
