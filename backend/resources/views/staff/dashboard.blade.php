@extends('layouts.staff')

@section('title', 'ميدلينك | الرئيسية')
@section('heading', 'الرئيسية')

@section('topbar-search')
    <label class="ml-search d-none d-md-flex" for="mlQueueSearch">
        <span class="ml-ico" aria-hidden="true">search</span>
        <input id="mlQueueSearch" type="search" placeholder="بحث في مواعيد اليوم…"
               aria-label="بحث في مواعيد اليوم بالاسم أو رقم الهاتف">
        <span class="ml-kbd d-none d-xl-inline" aria-hidden="true">/</span>
    </label>
@endsection

@section('content')
    {{--
        One page, four states, decided by the session payload — never by the
        browser clock:

          no session for today   → nothing scheduled this weekday
          booked_count === 0     → the day exists but nobody is booked
          is_started === false   → the Start banner, driven by can_start
          is_started === true    → the current-patient card

        See js/staff/dashboard.js.
    --}}
    <div class="d-flex flex-column gap-3 h-100" id="mlDashboard">

        {{--
            Top row: the session summary (total booked vs. already examined) and
            the intake control. The page is RTL, so `ms-auto` puts the control on
            the visual left, directly above the current-patient card.
        --}}
        <div class="d-flex flex-wrap align-items-center gap-2">
            <div class="d-flex flex-wrap gap-2" id="mlSummaryRow" hidden></div>

            <div class="ms-auto" id="mlSessionControls" hidden>
                <button type="button" class="btn ml-btn-outline" id="mlPauseButton">
                    <span class="ml-ico align-middle ms-1" aria-hidden="true" id="mlPauseIcon">pause_circle</span>
                    <span id="mlPauseLabel">إيقاف الاستقبال مؤقتاً</span>
                </button>
            </div>
        </div>

        {{-- State: no session, or no patients (design 1b) --}}
        <div class="ml-card flex-fill d-flex" id="mlDashboardEmpty" hidden>
            <div class="ml-empty flex-fill" id="mlDashboardEmptyBody"></div>
        </div>

        {{-- State: ready to start (design 1c) --}}
        <section class="ml-start-card" id="mlStartBanner" hidden aria-labelledby="mlStartTitle">
            <div class="d-flex align-items-center gap-3">
                <span class="ml-ico ml-start-icon" aria-hidden="true">play_circle</span>
                <div>
                    <h2 class="ml-start-title mb-0" id="mlStartTitle">قائمة اليوم جاهزة</h2>
                    <p class="ml-start-sub mb-0" id="mlStartSub"></p>
                </div>
            </div>
            <button type="button" class="btn ml-btn-start w-100 mt-3" id="mlStartButton">
                <span class="ml-ico align-middle ms-1" aria-hidden="true">play_arrow</span>
                ابدأ باستقبال المواعيد
            </button>
            <p class="ml-start-sub mb-0 mt-2 text-center" id="mlStartHint" hidden></p>
        </section>

        {{-- State: session running, room free, nobody admitted (e.g. after "Did not attend") --}}
        <section class="ml-start-card" id="mlRoomFreeCard" hidden>
            <div class="d-flex align-items-center gap-3">
                <span class="ml-ico ml-start-icon" aria-hidden="true">meeting_room</span>
                <div>
                    <h2 class="ml-start-title mb-0">لا يوجد مريض قيد المعاينة</h2>
                    <p class="ml-start-sub mb-0">اضغط "معاينة الآن" على المريض الذي تريد البدء بمعاينته من القائمة أدناه.</p>
                </div>
            </div>
        </section>

        {{-- State: a session is running (design 1d) --}}
        <section class="ml-now-card" id="mlNowCard" hidden aria-labelledby="mlNowName">
            <div class="d-flex flex-column flex-xl-row align-items-xl-center gap-3">
                <div class="d-flex align-items-center gap-3">
                    <span class="ml-now-number" id="mlNowNumber" aria-hidden="true">—</span>
                    <div>
                        <div class="d-flex align-items-center gap-2 flex-wrap">
                            <span class="fw-bold" style="color: var(--ml-teal-dark)">المريض الحالي</span>
                            <span class="ml-topbar-count" id="mlNowSince"></span>
                        </div>
                        <h2 class="ml-now-name" id="mlNowName">—</h2>
                        <div class="d-flex align-items-center gap-3 flex-wrap">
                            <span dir="ltr" id="mlNowPhone"></span>
                            <span class="fw-semibold" style="color: var(--ml-teal-dark)" id="mlNowExpected"></span>
                        </div>
                    </div>
                </div>

                <div class="d-flex gap-2 flex-wrap ms-xl-auto">
                    <button type="button" class="btn ml-btn-finish flex-fill flex-xl-grow-0" id="mlFinishButton">
                        <span class="ml-ico align-middle ms-1" aria-hidden="true">check_circle</span>
                        انتهت المعاينة
                    </button>
                    <button type="button" class="btn ml-btn-outline" id="mlNoShowButton">
                        <span class="ml-ico align-middle ms-1" aria-hidden="true">person_off</span>
                        لم يحضر
                    </button>
                    <a class="btn ml-btn-outline" id="mlNowPostponeLink" href="{{ route('staff.postpone') }}">
                        <span class="ml-ico align-middle ms-1" aria-hidden="true">schedule_send</span>
                        تأجيل
                    </a>
                </div>
            </div>
        </section>

        {{-- The queue itself --}}
        <section class="ml-card flex-fill d-flex flex-column overflow-hidden" id="mlQueueCard" hidden
                 aria-labelledby="mlQueueTitle">
            <div class="ml-card-head">
                <h2 class="mb-0 fs-6 fw-bold" id="mlQueueTitle">قائمة المواعيد</h2>
                <span class="ml-topbar-count d-none d-md-inline ms-auto" id="mlQueueNext"></span>
            </div>

            <div class="ml-thead" role="row">
                <span>#</span>
                <span>اسم المريض</span>
                <span class="ml-cell-phone">رقم الهاتف</span>
                <span>الوقت المتوقع</span>
                <span>الحالة</span>
                <span>إجراءات</span>
            </div>

            <div class="ml-table-wrap" id="mlQueueBody" aria-live="polite"></div>
        </section>
    </div>
@endsection

@section('shortcuts')
    <span><span class="ml-kbd">Enter</span> انتهت المعاينة</span>
    <span><span class="ml-kbd">N</span> مريض جديد</span>
    <span><span class="ml-kbd">/</span> بحث</span>
@endsection

@push('scripts')
    <script src="{{ \App\Support\StaticAsset::url('js/staff/shortcuts.js') }}"></script>
    <script src="{{ \App\Support\StaticAsset::url('js/staff/dashboard.js') }}"></script>
@endpush
