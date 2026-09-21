@extends('layouts.staff')

@section('title', 'ميدلينك | تأجيل المواعيد')
@section('heading', 'تأجيل المواعيد')

@section('content')
    {{--
        Postponement (selection-driven), STAFF_API_DOCS.md §7.7.

        No mode switch: staff check the specific appointments to postpone
        directly in the "المرضى المتأثرون" list, which doubles as the
        selection control and its own preview. `mode` (single | group) is
        still sent to the API, but postpone.js derives it purely from how
        many appointments end up checked — one checked row is `single`, more
        than one is `group` — never from a UI toggle. The checked set must
        form one unbroken run in that day's eligible appointments (no gap),
        exactly what contiguousGroupRun() in postpone.js enforces; a gap
        disables submission with an explanation rather than being silently
        widened into a wider from_time/to_time range.

        The request is still described first and applied only on an explicit
        confirmation — the dialog shows each appointment's published
        expected_time and what it becomes. A postponement only ever moves an
        appointment *later*.

        Target time, per destination: a different-day move (single or group)
        offers the same "specify a time, or let the system place it" toggle
        as the add-patient screen — off by default, target_time then omitted
        entirely so the target session's own placement decides. A same-day
        single move keeps its plain, required time input with no toggle:
        there is no approved same-day, no-time-given placement rule for a
        single postponement (see postpone.js's header comment). A same-day
        group move is unaffected — it uses a uniform delay, not a time.

        Both day pickers (source-day's own template lookup aside) only ever
        show working days: a day with no weekly template earns no button at
        all, never a disabled "مغلق" one.

        Layout note: this page is dir="rtl" (layouts/staff.blade.php). With
        Bootstrap's flex grid, the FIRST column in DOM order renders on the
        RIGHT here, not the left — verified directly in a browser, not
        assumed. The selection panel below is therefore placed first in DOM
        (col-xl-4) to land on the right, and the destination panel second
        (col-xl-8) to land on the left.
    --}}
    <div class="d-flex flex-column gap-3 h-100" id="mlPostpone">
        <div class="row g-3 flex-fill">
            {{-- Affected / selection panel — right-hand side (see note above) --}}
            <div class="col-12 col-xl-4 d-flex">
                <section class="ml-card flex-fill d-flex flex-column overflow-hidden" aria-labelledby="mlAffectedTitle">
                    <div class="ml-card-head">
                        <h2 class="fs-6 fw-bold mb-0" id="mlAffectedTitle">المرضى المتأثرون</h2>
                        <span class="ml-count-chip" id="mlAffectedCount">0</span>
                    </div>
                    <div class="ml-table-wrap" id="mlAffectedList" aria-live="polite"></div>
                    <div class="ml-card-foot">
                        <span class="ml-topbar-count">
                            حدّد مواعيد متتالية دون ترك موعد بينها غير محدد؛ القائمة النهائية تُحسب على الخادم عند التأكيد.
                        </span>
                    </div>
                </section>
            </div>

            {{-- Destination panel — left-hand side (see note above) --}}
            <div class="col-12 col-xl-8 d-flex">
                <section class="ml-card flex-fill p-3 p-xl-4 d-flex flex-column gap-3">
                    <div class="d-flex gap-2">
                        <button type="button" class="btn ml-btn-primary flex-fill" id="mlTargetOtherDay"
                                aria-pressed="true">
                            <span class="ml-ico align-middle ms-1" aria-hidden="true">event_repeat</span>
                            ليوم آخر
                        </button>
                        <button type="button" class="btn ml-btn-outline flex-fill" id="mlTargetSameDay"
                                aria-pressed="false">
                            <span class="ml-ico align-middle ms-1" aria-hidden="true">schedule</span>
                            لوقت آخر في نفس اليوم
                        </button>
                    </div>

                    {{-- Source-day navigator --}}
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        <label class="ml-topbar-count mb-0" for="mlSourceDate">مواعيد يوم</label>
                        <input type="date" id="mlSourceDate" class="ml-cfg-input px-2" style="max-width: 11rem"
                               aria-label="يوم المواعيد المراد تأجيلها">
                        <span class="ml-topbar-count" id="mlSourceSummary"></span>
                    </div>

                    {{-- Different-day destination --}}
                    <div id="mlOtherDayFields">
                        <span class="ml-field-label">اختر التاريخ الجديد</span>
                        <div class="ml-daygrid" id="mlTargetDayGrid"></div>
                        <div class="d-flex align-items-center gap-2 mt-3">
                            <label class="ml-topbar-count mb-0" for="mlTargetExactDate">أو تاريخ آخر</label>
                            <input type="date" id="mlTargetExactDate" class="ml-cfg-input px-2"
                                   style="max-width: 11rem" aria-label="تاريخ آخر">
                        </div>
                    </div>

                    {{--
                        Same-day + single destination — the one case that
                        keeps a plain, required, always-visible time input
                        with no toggle. PostponeSessionRequest::rules() makes
                        target_time REQUIRED here (target_session_id absent,
                        mode single), and PostponementService::
                        moveWithinTheDay() has no "nearest available slot"
                        fallback for this case — there is no approved
                        same-day, no-time-given placement rule for a single
                        postponement (CLAUDE.md §7; see postpone.js's header
                        comment for the full stop-and-report). Do not add a
                        toggle here without that backend decision.
                    --}}
                    <div id="mlSameDayTargetTime" hidden>
                        <label class="ml-field-label" for="mlTargetTime">الوقت الجديد</label>
                        <div class="ml-cfg-input" style="max-width: 12rem">
                            <span class="ml-ico" aria-hidden="true">schedule</span>
                            <input type="time" id="mlTargetTime" aria-label="الوقت الجديد">
                        </div>
                    </div>

                    {{-- Same-day group destination: a uniform delay instead of an absolute time --}}
                    <div id="mlGroupShift" hidden>
                        <label class="ml-field-label" for="mlShiftMinutes">التأخير بالدقائق</label>
                        <div class="ml-cfg-input" style="max-width: 12rem">
                            <span class="ml-ico" aria-hidden="true">more_time</span>
                            <input type="number" id="mlShiftMinutes" min="1" step="5" value="30"
                                   aria-label="عدد الدقائق التي ستتأخرها المواعيد">
                        </div>
                        <span class="ml-topbar-count">يُضاف نفس المقدار إلى وقت كل موعد، ويبقى ترتيبهم النسبي كما هو.</span>
                    </div>

                    {{--
                        Different-day destination (single or group alike) —
                        the same "specify a time, or let the system place it"
                        toggle already used on the add-patient screen
                        (resources/views/staff/patients/create.blade.php,
                        public/js/staff/add-patient.js — copied from there,
                        not reinvented). Off by default: target_time is then
                        left out of the request entirely, and
                        PostponementService::moveToAnotherDay() places the
                        appointment(s) at the target session's own next
                        available slot, exactly like an ordinary booking with
                        no requested_time (STAFF_API_DOCS.md §7.9). Valid for
                        a group too — PostponeSessionRequest::rules() makes
                        target_time nullable whenever target_session_id is
                        present, for both modes.
                    --}}
                    <div id="mlOtherDayTimeField">
                        <div class="d-flex align-items-center gap-2">
                            <span class="ml-field-label mb-0 flex-fill">تحديد وقت في اليوم الجديد</span>
                            <label class="form-check form-switch mb-0">
                                <input class="form-check-input" type="checkbox" id="mlPostponeTimeToggle"
                                       aria-label="تحديد وقت في الجلسة الجديدة">
                            </label>
                        </div>
                        <div class="mt-2" id="mlPostponeTimeSection" hidden>
                            <div class="ml-slotgrid" id="mlPostponeSlotGrid"></div>
                            <div class="d-flex align-items-center gap-2 mt-3">
                                <label class="ml-topbar-count mb-0" for="mlPostponeExactTime">أو وقت آخر</label>
                                <input type="time" id="mlPostponeExactTime" class="ml-cfg-input px-2"
                                       style="max-width: 9rem" aria-label="وقت آخر">
                            </div>
                        </div>
                        <p class="ml-topbar-count mb-0 mt-2" id="mlPostponeNoTimeHint">
                            سيُحجز في أقرب موعد فارغ ضمن الجلسة الجديدة.
                        </p>
                    </div>

                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        <p class="ml-topbar-count mb-0" id="mlPostponeHint"></p>
                        <div class="d-flex gap-2 ms-auto">
                            <a class="btn ml-btn-outline" href="{{ route('staff.schedule') }}">تراجع</a>
                            <button type="button" class="btn ml-btn-warn" id="mlPostponeSubmit" disabled>
                                <span class="ml-ico align-middle ms-1" aria-hidden="true">schedule_send</span>
                                <span id="mlPostponeSubmitLabel">تأجيل</span>
                            </button>
                        </div>
                    </div>
                </section>
            </div>
        </div>
    </div>
@endsection

@section('shortcuts')
    <span><span class="ml-kbd">Esc</span> تراجع</span>
@endsection

@push('scripts')
    <script src="{{ \App\Support\StaticAsset::url('js/staff/shortcuts.js') }}"></script>
    <script src="{{ \App\Support\StaticAsset::url('js/staff/postpone.js') }}"></script>
@endpush
