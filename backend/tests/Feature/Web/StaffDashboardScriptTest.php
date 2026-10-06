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

    public function test_the_home_page_no_longer_offers_to_stop_or_resume_reception(): void
    {
        $staff = ClinicStaff::factory()->create(['status' => 'active']);

        $html = $this->actingAs($staff, 'staff_web')
            ->get('/staff/dashboard')
            ->assertOk()
            ->assertDontSee('id="mlPauseButton"', false)
            ->assertDontSee('id="mlSessionControls"', false)
            ->assertDontSee('إيقاف الاستقبال مؤقتاً')
            ->assertDontSee('استئناف الاستقبال')
            ->getContent();

        // What the page is for is untouched.
        foreach (['mlSummaryRow', 'mlStartButton', 'mlNowCard', 'mlQueueCard'] as $id) {
            $this->assertStringContainsString('id="'.$id.'"', $html);
        }

        $dashboard = $this->script('staff/dashboard.js');

        foreach (['mlPauseButton', 'mlSessionControls', 'toggleIntake', 'renderSessionControls', 'Api.pauseSession', 'Api.resumeSession'] as $removed) {
            $this->assertStringNotContainsString($removed, $dashboard);
        }

        $api = $this->script('staff/api.js');
        $this->assertStringNotContainsString('pauseSession', $api);
        $this->assertStringNotContainsString('resumeSession', $api);
    }

    public function test_a_session_paused_elsewhere_is_still_shown_and_can_be_resumed_by_examining_a_patient(): void
    {
        $dashboard = $this->script('staff/dashboard.js');

        $this->assertStringContainsString("'الاستقبال متوقف مؤقتاً'", $this->functionBody($dashboard, 'renderTopbar'));

        $confirmation = $this->functionBody($dashboard, 'confirmationFor');
        $this->assertStringContainsString("'استئناف الجلسة ومعاينة المريض؟'", $confirmation);
        $this->assertStringContainsString("error.details.required_action === 'resume'", $confirmation);
    }

    // ------------------------------------------------- cancelling an appointment

    public function test_the_cancellation_dialog_makes_the_reason_optional(): void
    {
        $ask = $this->functionBody($this->script('staff/ui.js'), 'askCancellationReason');

        $this->assertStringNotContainsString('input.required', $ask);
        $this->assertStringNotContainsString('سبب الإلغاء مطلوب', $ask);
        $this->assertStringContainsString("'سبب الإلغاء (اختياري)'", $ask);
        $this->assertStringContainsString('confirmed ? input.value.trim() : null', $ask, 'Backing out is null; confirming without a reason is an empty string.');
    }

    public function test_both_cancel_buttons_treat_only_backing_out_as_no_cancellation(): void
    {
        foreach (['staff/dashboard.js', 'staff/schedule.js'] as $file) {
            $cancel = $this->functionBody($this->script($file), 'cancel');

            $this->assertStringContainsString('if (reason === null) return null;', $cancel, $file);
            $this->assertStringNotContainsString('if (!reason)', $cancel, $file.': an empty reason must not abort the cancellation.');
            $this->assertStringContainsString('Api.cancelVisit(visit.id, reason)', $cancel, $file);
        }
    }

    public function test_the_cancel_request_omits_the_reason_when_there_is_none(): void
    {
        $api = $this->script('staff/api.js');

        $this->assertStringContainsString(
            "request('POST', '/visits/' + id + '/cancel', reason ? { cancellation_reason: reason } : {})",
            $api,
        );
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
