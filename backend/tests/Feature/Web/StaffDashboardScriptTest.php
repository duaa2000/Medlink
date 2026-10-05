<?php

namespace Tests\Feature\Web;

use App\Models\ClinicStaff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * What the staff scripts and the dashboard shell commit to. The screens are
 * thin clients of the server's rules (the same contract the mobile app builds
 * on), so what is worth pinning here is where each control lives and that the
 * screen asks the server rather than deciding for itself.
 */
class StaffDashboardScriptTest extends TestCase
{
    use RefreshDatabase;

    private function script(string $name): string
    {
        $script = file_get_contents(public_path("js/{$name}"));

        $this->assertIsString($script);

        return $script;
    }

    /** The body of one function in an IIFE-style script, up to the next one. */
    private function functionBody(string $script, string $name): string
    {
        $start = (int) strpos($script, "function {$name}(");
        $this->assertGreaterThan(0, $start, "function {$name} is missing");

        $rest = substr($script, $start + 1);
        $next = strpos($rest, "\n  function ");

        return $next === false ? $rest : substr($rest, 0, $next);
    }

    // --------------------------------------------------- the appointments table

    public function test_the_appointments_table_no_longer_offers_examine_now(): void
    {
        $schedule = $this->script('staff/schedule.js');

        $this->assertStringNotContainsString('معاينة الآن', $schedule);
        $this->assertStringNotContainsString('Api.examineNow', $schedule);
        $this->assertStringNotContainsString('Api.updateVisitStatus', $schedule, 'Nothing there changes a status any more.');
        $this->assertStringNotContainsString('function setStatus', $schedule);
    }

    public function test_the_appointments_table_keeps_postpone_correct_and_cancel(): void
    {
        $schedule = $this->script('staff/schedule.js');

        foreach (["label: 'تأجيل'", "label: 'تصحيح البيانات'", "label: 'إلغاء'"] as $action) {
            $this->assertStringContainsString($action, $schedule);
        }
    }

    // ------------------------------------------------------------- the dashboard

    public function test_the_home_page_offers_examine_now_on_every_waiting_appointment_regardless_of_session_state(): void
    {
        $actionsFor = $this->functionBody($this->script('staff/dashboard.js'), 'actionsFor');

        $this->assertStringContainsString("label: 'معاينة الآن'", $actionsFor);
        $this->assertStringContainsString('disabled: busy,', $actionsFor);
        $this->assertStringNotContainsString('is_started', $actionsFor, 'The server decides whether the session is running.');
        $this->assertStringNotContainsString('ابدأ استقبال المواعيد أولاً', $actionsFor, 'A hint is replaced by a confirmation.');
    }

    public function test_the_home_page_answers_the_servers_confirmations(): void
    {
        $dashboard = $this->script('staff/dashboard.js');
        $confirmation = $this->functionBody($dashboard, 'confirmationFor');

        $this->assertStringContainsString("'SESSION_ACTIVATION_REQUIRED'", $confirmation);
        $this->assertStringContainsString("'CURRENT_PATIENT_EXISTS'", $confirmation);
        $this->assertStringContainsString('confirmSessionActivation: true', $confirmation);
        $this->assertStringContainsString('confirmEndCurrent: true', $confirmation);
        $this->assertStringContainsString("'استئناف الجلسة ومعاينة المريض؟'", $confirmation);
        $this->assertStringContainsString("'بدء الجلسة ومعاينة المريض؟'", $confirmation);

        // A server that keeps asking for something already confirmed must not
        // trap the screen in a dialog loop.
        $attempt = $this->functionBody($dashboard, 'attemptExamination');
        $this->assertStringContainsString('alreadyGranted', $attempt);
    }

    public function test_the_examine_request_carries_each_confirmation_only_when_granted(): void
    {
        $api = $this->script('staff/api.js');

        $this->assertStringContainsString('body.confirm_end_current = true', $api);
        $this->assertStringContainsString('body.confirm_session_activation = true', $api);
        $this->assertStringContainsString("'/visits/' + id + '/examine-now'", $api);
    }

    public function test_the_intake_control_drives_the_servers_pause_and_resume(): void
    {
        $api = $this->script('staff/api.js');
        $toggle = $this->functionBody($this->script('staff/dashboard.js'), 'toggleIntake');

        $this->assertStringContainsString("'/sessions/' + id + '/pause'", $api);
        $this->assertStringContainsString("'/sessions/' + id + '/resume'", $api);
        $this->assertStringContainsString('Api.pauseSession(', $toggle);
        $this->assertStringContainsString('Api.resumeSession(', $toggle);
        $this->assertStringContainsString("session.status === 'paused'", $toggle, 'The label follows the server, never a local toggle.');
        $this->assertStringContainsString('Ui.dialog(', $toggle, 'Pausing blocks bookings, so it asks first.');
    }

    public function test_the_intake_control_is_shown_only_while_the_session_is_running(): void
    {
        $controls = $this->functionBody($this->script('staff/dashboard.js'), 'renderSessionControls');

        $this->assertStringContainsString('session.is_started', $controls);
        $this->assertStringContainsString("session.status === 'open'", $controls);
        $this->assertStringContainsString("session.status === 'paused'", $controls);
    }

    public function test_the_shell_places_the_intake_control_above_the_current_patient_card_on_the_left(): void
    {
        $staff = ClinicStaff::factory()->create(['status' => 'active']);

        $html = $this->actingAs($staff, 'staff_web')
            ->get('/staff/dashboard')
            ->assertOk()
            ->assertSee('id="mlPauseButton"', false)
            ->getContent();

        $this->assertLessThan(strpos($html, 'id="mlNowCard"'), strpos($html, 'id="mlSessionControls"'));
        $this->assertLessThan(strpos($html, 'id="mlQueueCard"'), strpos($html, 'id="mlSessionControls"'));

        // RTL page: `ms-auto` is what puts it on the visual left.
        $this->assertMatchesRegularExpression('/class="ms-auto"\s+id="mlSessionControls"\s+hidden/', $html);
    }

    // --------------------------------------------------- numberless appointments

    public function test_a_number_is_explained_only_where_the_explanation_is_true(): void
    {
        $ui = $this->script('staff/ui.js');
        $note = $this->functionBody($ui, 'numberlessNote');

        $this->assertStringContainsString('WAITING_STATUSES.indexOf(visit.status) !== -1', $note);
        $this->assertStringContainsString('يُمنح رقمه عند المناداة', $note);
        $this->assertStringContainsString("visit.status === 'in_progress'", $note);
        $this->assertStringContainsString('internal_queue_number === null', $note);
        $this->assertStringContainsString('numberlessNote(visit)', $this->functionBody($ui, 'queueNumber'));
    }

    public function test_the_patient_page_promises_a_number_only_to_someone_still_waiting(): void
    {
        $confirmed = $this->script('patient/confirmed.js');

        $this->assertStringContainsString("visit.status === 'booked' || visit.status === 'late'", $confirmed);
        $this->assertStringContainsString("toggle('d-none', !waiting)", $confirmed);
    }
}
