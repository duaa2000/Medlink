@extends('layouts.staff')

@section('title', 'ميدلينك | تأجيل المواعيد')
@section('heading', 'تأجيل المواعيد')

@section('content')
    {{--
        Postponement (design 1g), STAFF_API_DOCS.md §7.7.

        Four shapes on one route, chosen by two switches: mode (single or
        group) and destination (this day or another). The request is described
        first and applied only on an explicit confirmation — the dialog shows
        each appointment's published expected_time and what it becomes.

        A postponement only ever moves an appointment *later*.
    --}}
    <div class="d-flex flex-column gap-3 h-100" id="mlPostpone">

        {{-- Mode --}}
        <div class="row g-3">
            <div class="col-12 col-lg-6">
                <button type="button" class="ml-mode-card" id="mlModeSingle" aria-pressed="false">
                    <span class="ml-ico" aria-hidden="true">person</span>
                    <span>
                        <strong>موعد واحد</strong>
                        <span id="mlModeSingleHint">يُفتح من إجراءات المريض في الجدول</span>
                    </span>
                </button>
            </div>
            <div class="col-12 col-lg-6">
                <button type="button" class="ml-mode-card" id="mlModeGroup" aria-pressed="true">
                    <span class="ml-ico" aria-hidden="true">groups</span>
                    <span>
                        <strong>تأجيل جماعي</strong>
                        <span id="mlModeGroupHint">مجموعة مواعيد ضمن فترة زمنية</span>
                    </span>
                </button>
            </div>
        </div>

        <div class="row g-3 flex-fill">
            {{-- Affected preview --}}
            <div class="col-12 col-xl-4 d-flex">
                <section class="ml-card flex-fill d-flex flex-column overflow-hidden" aria-labelledby="mlAffectedTitle">
                    <div class="ml-card-head">
                        <h2 class="fs-6 fw-bold mb-0" id="mlAffectedTitle">المرضى المتأثرون</h2>
                        <span class="ml-count-chip" id="mlAffectedCount">0</span>
                    </div>
                    <div class="ml-table-wrap" id="mlAffectedList" aria-live="polite"></div>
                    <div class="ml-card-foot">
                        <span class="ml-topbar-count">القائمة النهائية تُحسب على الخادم عند التأكيد.</span>
                    </div>
                </section>
            </div>

            {{-- Destination --}}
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

                    {{--
                        Group selection. PostponementService::selectVisits()
                        still resolves a group by a from_time/to_time range
                        server-side (STAFF_API_DOCS.md §7.7) — there is no
                        visit_ids field on this endpoint. This checklist lets
                        staff pick the specific appointments they mean, each
                        showing its own actual time, and the from/to range sent
                        to the server is computed from that selection under the
                        hood (postpone.js). A non-contiguous pick — one that
                        would silently sweep in an appointment nobody checked —
                        is blocked rather than sent.
                    --}}
                    <div id="mlGroupPicker">
                        <label class="ml-field-label">المواعيد المراد تأجيلها</label>
                        <div class="ml-table-wrap" id="mlGroupPickerList" style="max-height: 14rem" aria-live="polite"></div>
                        <p class="ml-topbar-count mt-2 mb-0">
                            حدّد مواعيد متتالية في القائمة دون ترك موعد بينها غير محدد.
                        </p>
                    </div>

                    {{-- Same-day destination --}}
                    <div id="mlSameDayFields" hidden>
                        <div id="mlSingleTargetTime">
                            <label class="ml-field-label" for="mlTargetTime">الوقت الجديد</label>
                            <div class="ml-cfg-input" style="max-width: 12rem">
                                <span class="ml-ico" aria-hidden="true">schedule</span>
                                <input type="time" id="mlTargetTime" aria-label="الوقت الجديد">
                            </div>
                        </div>
                        <div id="mlGroupShift">
                            <label class="ml-field-label" for="mlShiftMinutes">التأخير بالدقائق</label>
                            <div class="ml-cfg-input" style="max-width: 12rem">
                                <span class="ml-ico" aria-hidden="true">more_time</span>
                                <input type="number" id="mlShiftMinutes" min="1" step="5" value="30"
                                       aria-label="عدد الدقائق التي ستتأخرها المواعيد">
                            </div>
                            <span class="ml-topbar-count">يُضاف نفس المقدار إلى وقت كل موعد، ويبقى ترتيبهم النسبي كما هو.</span>
                        </div>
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

                    <div class="ml-note ml-note-warn mt-auto">
                        <span class="ml-ico" aria-hidden="true">info</span>
                        {{--
                            Spec §11a / §7.7. The handoff's copy said the target
                            day's queue numbers would be re-ordered; the domain
                            forbids that. Only the moved appointments are
                            renumbered, and their old slots stay reserved so
                            nobody behind them advances.
                        --}}
                        <span>يحصل كل مريض مؤجَّل على رقم انتظار جديد، ولا يتغيّر رقم أي مريض آخر.
                            يبقى موضع الموعد القديم محجوزاً فلا يتقدّم أحد مكانه.</span>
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
