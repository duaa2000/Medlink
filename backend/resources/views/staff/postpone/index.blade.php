@extends('layouts.staff')

@section('title', 'ميدلينك | تأجيل المواعيد')
@section('heading', 'تأجيل المواعيد')

@section('content')
    {{--
        Postponement (selection-driven), STAFF_API_DOCS.md §7.7.

        No mode switch: staff check the specific appointments to postpone
        directly in the "المحدَّد للتأجيل" list, which doubles as the
        selection control and its own preview. `mode` is still sent to the
        API, but postpone.js derives it purely from how many appointments end
        up checked — one checked row is `single`, more than one is `group` —
        never from a UI toggle. The checked set must form one unbroken run in
        that day's eligible appointments (no gap), exactly what
        contiguousGroupRun() in postpone.js enforces; a gap disables
        submission with an explanation rather than being silently widened
        into a wider from_time/to_time range.

        Destination: there is no same-day/other-day toggle either. The day
        picker below is the SAME day-grid + manual-date pattern the
        add-patient screen uses (Ui.renderDayGrid(), shared), except it also
        offers the source day itself as its first button — picking it is a
        same-day move, picking any other day is a different-day move.
        postpone.js derives which one purely from whether the picked date
        equals the source day; there is nothing left to switch by hand.

        The request is still described first and applied only on an explicit
        confirmation — the dialog shows each appointment's published
        expected_time and what it becomes. A postponement only ever moves an
        appointment *later*.

        Target time, per destination:

          - Same day + single: a plain required time input. There is no
            approved same-day, no-time-given placement rule for a single
            postponement (see postpone.js's header comment).
          - Same day + group: ONE time input, described as the first
            selected appointment's new time. postpone.js converts it
            client-side into the `shift_minutes` the backend already expects
            — the wire contract is unchanged, only the input presented to
            staff is friendlier than a raw minute count.
          - Different day (single or group alike): the same "specify a
            time, or let the system place it" toggle as the add-patient
            screen — off by default, target_time then omitted entirely so
            the target session's own placement decides. When on, the time
            is typed directly (a plain time input, same as the same-day
            panels above) — there is no slot-grid of shortcuts to choose
            from here.

        Both day pickers only ever show working days: a day with no weekly
        template earns no button at all, never a disabled "مغلق" one.

        Layout note: this page is dir="rtl" (layouts/staff.blade.php). With
        Bootstrap's flex grid, the FIRST column in DOM order renders on the
        RIGHT here, not the left. The affected-patients panel is therefore
        placed first in DOM (col-xl-4) to land on the right — the same slot
        add-patient gives its identity panel — and the day/time picker
        second (col-xl-8) to land on the left, mirroring add-patient's own
        date/time column.
    --}}
    <div class="d-flex flex-column gap-3 h-100" id="mlPostpone">
        <div class="row g-3 flex-fill">
            {{-- Affected / selection panel — right-hand side (see note above) --}}
            <div class="col-12 col-xl-4 d-flex flex-column">
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <label class="ml-field-label mb-0" for="mlSourceDate">مواعيد يوم</label>
                    <input type="date" id="mlSourceDate" class="ml-cfg-input px-2" style="max-width: 11rem"
                           aria-label="يوم المواعيد المراد تأجيلها">
                </div>
                <span class="ml-topbar-count mt-1" id="mlSourceSummary"></span>

                <section class="ml-card flex-fill d-flex flex-column overflow-hidden mt-3" aria-labelledby="mlAffectedTitle">
                    <div class="ml-card-head">
                        <span class="fs-6 fw-bold mb-0" id="mlAffectedTitle">المحدَّد للتأجيل</span>
                        <span class="ml-count-chip" id="mlAffectedCount">0</span>
                    </div>
                    <div class="ml-table-wrap" id="mlAffectedList" aria-live="polite"></div>
                </section>
            </div>

            {{-- Date and time — left-hand side (see note above) --}}
            <div class="col-12 col-xl-8 d-flex flex-column gap-3">
                <section class="ml-panel">
                    <div class="ml-panel-head">
                        <span class="flex-fill">اختر التاريخ الجديد</span>
                        <span class="ml-topbar-count" id="mlSelectedSessionInfo"></span>
                    </div>
                    <div class="p-3">
                        <div class="ml-daygrid" id="mlTargetDayGrid"></div>
                        <div class="d-flex align-items-center gap-2 mt-3">
                            <label class="ml-topbar-count mb-0" for="mlTargetExactDate">أو تاريخ آخر</label>
                            <input type="date" id="mlTargetExactDate" class="ml-cfg-input px-2"
                                   style="max-width: 11rem" aria-label="تاريخ آخر">
                        </div>
                    </div>
                </section>

                {{--
                    Same-day + single destination — the one case that keeps a
                    plain, required, always-visible time input with no
                    toggle. PostponeSessionRequest::rules() makes target_time
                    REQUIRED here (target_session_id absent, mode single),
                    and PostponementService::moveWithinTheDay() has no
                    "nearest available slot" fallback for this case — there
                    is no approved same-day, no-time-given placement rule for
                    a single postponement (CLAUDE.md §7). Do not add a toggle
                    here without that backend decision.
                --}}
                <section class="ml-panel" id="mlSameDayTargetTime" hidden>
                    <div class="ml-panel-head"><span class="flex-fill">الوقت الجديد</span></div>
                    <div class="p-3">
                        <div class="ml-cfg-input" style="max-width: 12rem">
                            <span class="ml-ico" aria-hidden="true">schedule</span>
                            <input type="time" id="mlTargetTime" aria-label="الوقت الجديد">
                        </div>
                    </div>
                </section>

                {{--
                    Same-day + group destination. The backend still takes a
                    uniform `shift_minutes` offset (PostponementService::
                    moveWithinTheDay() — unchanged), but staff enter it as a
                    time for the first selected appointment instead of a raw
                    minute count; postpone.js computes the difference against
                    that appointment's own currently published expected_time
                    and sends the result as shift_minutes. A result under one
                    minute is refused client-side before it ever reaches the
                    network — the backend's min:1 rule (§11a.3 rule 1, "never
                    earlier") is the authoritative backstop either way.
                --}}
                <section class="ml-panel" id="mlGroupFirstTime" hidden>
                    <div class="ml-panel-head"><span class="flex-fill">وقت الموعد الأول (الجديد)</span></div>
                    <div class="p-3">
                        <div class="ml-cfg-input" style="max-width: 12rem">
                            <span class="ml-ico" aria-hidden="true">schedule</span>
                            <input type="time" id="mlGroupFirstTimeInput" aria-label="الوقت الجديد لأول موعد محدد">
                        </div>
                        <span class="ml-topbar-count d-block mt-2" id="mlGroupShiftPreview"></span>
                        <span class="ml-topbar-count d-block">
                            يُطبَّق نفس المقدار على كل المواعيد المحدَّدة، ويبقى ترتيبها النسبي كما هو.
                        </span>
                    </div>
                </section>

                {{--
                    Different-day destination (single or group alike) — the
                    same "specify a time, or let the system place it" toggle
                    already used on the add-patient screen. Off by default:
                    target_time is then left out of the request entirely, and
                    PostponementService::moveToAnotherDay() places the
                    appointment(s) at the target session's own next available
                    slot, exactly like an ordinary booking with no
                    requested_time (STAFF_API_DOCS.md §7.9). Valid for a group
                    too — PostponeSessionRequest::rules() makes target_time
                    nullable whenever target_session_id is present, for both
                    modes, and the service loops the same per-visit booking
                    call for each appointment in the group.

                    When on, the time is typed directly — the same plain
                    input as the same-day panels above, not a grid of slot
                    shortcuts to pick from.
                --}}
                <section class="ml-panel flex-fill" id="mlOtherDayTimeField">
                    <div class="ml-panel-head">
                        <span class="flex-fill">تحديد وقت في اليوم الجديد</span>
                        <label class="form-check form-switch mb-0">
                            <input class="form-check-input" type="checkbox" id="mlPostponeTimeToggle"
                                   aria-label="تحديد وقت في الجلسة الجديدة">
                        </label>
                    </div>
                    <div class="p-3" id="mlPostponeTimeSection" hidden>
                        <div class="ml-cfg-input" style="max-width: 12rem">
                            <span class="ml-ico" aria-hidden="true">schedule</span>
                            <input type="time" id="mlPostponeExactTime" aria-label="الوقت الجديد">
                        </div>
                    </div>
                    <p class="p-3 pt-0 ml-topbar-count mb-0" id="mlPostponeNoTimeHint">
                        سيُحجز في أقرب موعد فارغ ضمن الجلسة الجديدة.
                    </p>
                </section>

                <div class="d-flex align-items-center gap-2 flex-wrap border-top pt-3">
                    <p class="ml-topbar-count mb-0" id="mlPostponeHint"></p>
                    <div class="d-flex gap-2 ms-auto">
                        <a class="btn ml-btn-outline" href="{{ route('staff.schedule') }}">تراجع</a>
                        <button type="button" class="btn ml-btn-warn" id="mlPostponeSubmit" disabled>
                            <span class="ml-ico align-middle ms-1" aria-hidden="true">schedule_send</span>
                            <span id="mlPostponeSubmitLabel">تأجيل</span>
                        </button>
                    </div>
                </div>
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
