<?php

namespace Tests\Feature\Web;

use Tests\TestCase;

/**
 * Scheduling Spec v12 — the add-patient screen offers a list of times and sends
 * the chosen place as `slot_key`.
 *
 * The screen is plain JavaScript with no test runner of its own, so these
 * assert, in the style of StaffQueueScriptTest, the decisions the contract
 * depends on: where the list comes from, that a listed and a typed time exclude
 * each other, and that nothing on a row explains why a time is offered.
 */
class StaffAddPatientScriptTest extends TestCase
{
    private function script(string $name): string
    {
        $script = file_get_contents(public_path("js/staff/{$name}.js"));

        $this->assertIsString($script);

        return $script;
    }

    public function test_the_client_reads_the_list_from_the_available_slots_endpoint(): void
    {
        $api = $this->script('api');

        $this->assertStringContainsString(
            "availableSlots: (sessionId) => request('GET', '/sessions/' + sessionId + '/available-slots')",
            $api,
        );
    }

    public function test_a_listed_time_is_sent_as_slot_key_and_never_together_with_a_typed_time(): void
    {
        $script = $this->script('add-patient');
        $payload = substr($script, (int) strpos($script, 'function payload'));
        $payload = substr($payload, 0, (int) strpos($payload, 'function clockOf'));

        $this->assertStringContainsString('body.slot_key = selectedSlotKey;', $payload);
        $this->assertStringContainsString('body.requested_time = selectedTime || null;', $payload);

        // The branches are exclusive: slot_key lives only in the else-if of the typed-time check.
        $this->assertMatchesRegularExpression(
            '/if \(timeToggle\.checked\) \{\s*body\.requested_time = selectedTime \|\| null;\s*\} else if \(selectedSlotKey !== null\) \{\s*body\.slot_key = selectedSlotKey;/',
            $payload,
        );
    }

    public function test_a_place_that_has_gone_refreshes_the_list_instead_of_retrying_it(): void
    {
        $script = $this->script('add-patient');

        $this->assertStringContainsString("error.code === 'SLOT_NO_LONGER_AVAILABLE'", $script);

        $branch = substr($script, (int) strpos($script, "error.code === 'SLOT_NO_LONGER_AVAILABLE'"));
        $branch = substr($branch, 0, (int) strpos($branch, 'OVER_CAPACITY_CONFIRMATION_REQUIRED'));

        $this->assertStringContainsString('selectedSlotKey = null;', $branch);
        $this->assertStringContainsString('return loadSlots();', $branch);
        $this->assertStringNotContainsString('return send(', $branch, 'The same place must never be retried.');
    }

    public function test_the_earliest_time_is_preselected(): void
    {
        $script = $this->script('add-patient');

        $this->assertStringContainsString('selectedSlotKey = timeToggle.checked ? null : defaultSlotKey;', $script);
    }

    public function test_the_existing_confirmations_are_still_answered(): void
    {
        $script = $this->script('add-patient');

        foreach (['OVER_CAPACITY_CONFIRMATION_REQUIRED', 'SCHEDULE_DRIFT_CONFIRMATION_REQUIRED', 'ADVANCE_QUOTA_CONFIRMATION_REQUIRED'] as $code) {
            $this->assertStringContainsString("error.code === '{$code}'", $script);
        }
    }

    public function test_a_row_shows_only_the_time_and_is_written_with_text_content(): void
    {
        $ui = $this->script('ui');
        $render = substr($ui, (int) strpos($ui, 'function renderOfferedSlots'));
        $render = substr($render, 0, (int) strpos($render, 'function skeletonRows'));

        $this->assertStringContainsString("el('button', 'ml-slot', Api.formatTime(slot.time) || '—')", $render);
        $this->assertStringNotContainsString('innerHTML', $render);

        // Nothing that would explain why a time is offered is read from an entry.
        foreach (['label', 'reason', 'queue_number', 'vacated'] as $explanation) {
            $this->assertStringNotContainsString($explanation, $render);
        }
    }

    public function test_the_page_offers_the_list_and_keeps_the_typed_time(): void
    {
        $view = file_get_contents(resource_path('views/staff/patients/create.blade.php'));

        $this->assertIsString($view);
        $this->assertStringContainsString('id="mlSlotGrid"', $view);
        $this->assertStringContainsString('الأوقات المتاحة', $view);
        $this->assertStringContainsString('الوقت المتوقع', $view);
        $this->assertStringContainsString('id="mlExactTime"', $view);
        $this->assertStringContainsString('تحديد وقت آخر', $view);
    }
}
