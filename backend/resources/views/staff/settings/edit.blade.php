@extends('layouts.staff')

@section('title', 'ميدلينك | الإعدادات العامة')
@section('heading', 'الإعدادات العامة')
@section('body-class', 'ml-cfg')

@section('content')
    <form class="d-flex flex-column gap-3 h-100" id="mlSettingsForm" novalidate>

        <div class="ml-steps">
            <span class="ml-step is-done" aria-current="step">1</span>
            <span class="ml-step-line"></span>
            <span class="ml-step">2</span>
            <span class="ml-topbar-count ms-2">الخطوة ١ من ٢ — الإعدادات العامة</span>
        </div>

        {{-- Daily booking window --}}
        <section class="ml-panel">
            <div class="ml-panel-head">
                <span class="flex-fill">إعدادات المواعيد اليومية</span>
                <label class="form-check form-switch mb-0">
                    <input class="form-check-input" type="checkbox" id="mlDailyEnabled"
                           aria-label="قبول حجوزات نفس اليوم">
                </label>
            </div>
            <div class="p-3" id="mlDailyFields">
                <p class="ml-topbar-count mb-3">
                    متى يُفتح حجز مواعيد نفس اليوم للمرضى؟ الوقت ثابت لكل أيام الأسبوع،
                    مهما اختلف وقت بدء دوام كل يوم.
                </p>

                <div class="row g-3">
                    <div class="col-12 col-md-6">
                        <label class="ml-field-label" for="mlOpensAt">يُفتح الحجز الساعة</label>
                        <div class="ml-cfg-input">
                            <span class="ml-ico" aria-hidden="true">access_time</span>
                            <input type="time" id="mlOpensAt" aria-describedby="mlOpensAtHelp">
                        </div>
                        <span class="ml-topbar-count" id="mlOpensAtHelp">
                            اتركه فارغاً لاستخدام الإعداد القديم (قبل بدء الجلسة بمدة محددة).
                        </span>
                    </div>

                    <div class="col-12 col-md-6">
                        <label class="ml-field-label" for="mlOpensDaysBefore">في أي يوم</label>
                        <div class="ml-cfg-input">
                            <span class="ml-ico" aria-hidden="true">event</span>
                            <select id="mlOpensDaysBefore">
                                <option value="0">صباح اليوم نفسه</option>
                                <option value="1">مساء اليوم السابق</option>
                            </select>
                        </div>
                    </div>
                </div>

                {{--
                    Shown because you asked for it, and labelled for what it is.
                    Scheduling Spec §7.2 moved closure to the earliest of three
                    events; this field no longer decides any of them, and
                    STAFF_API_DOCS.md §5.1 records that whether it is repurposed
                    or retired is still open.
                --}}
                <div class="row g-3 mt-0">
                    <div class="col-12 col-md-6">
                        <label class="ml-field-label" for="mlClosesMinutes">
                            الإغلاق النظري قبل بدء الجلسة (دقيقة)
                        </label>
                        <div class="ml-cfg-input">
                            <span class="ml-ico" aria-hidden="true">timer_off</span>
                            <input type="number" id="mlClosesMinutes" min="0" max="2880" step="5"
                                   aria-describedby="mlClosesHelp">
                        </div>
                    </div>
                </div>

                <div class="ml-note mt-3" id="mlClosesHelp">
                    <span class="ml-ico" aria-hidden="true">info</span>
                    <span>
                        هذه القيمة لا توقف الحجز اليومي فعلياً. يتوقف قبول حجوزات نفس اليوم عند
                        <strong>أول</strong> ما يحدث من الثلاثة: بلوغ منتصف مدة الجلسة المخططة،
                        أو اكتمال السعة اليومية، أو إيقاف الموظف للاستقبال.
                    </span>
                </div>
            </div>
        </section>

        {{-- Fee and duration --}}
        <div class="row g-3">
            <div class="col-12 col-md-6">
                <label class="ml-cfg-stat w-100 mb-0" for="mlFee">
                    <span class="ml-ico" aria-hidden="true">account_balance_wallet</span>
                    <span class="flex-fill">
                        <span class="ml-cfg-stat-label d-block">كلفة المعاينة</span>
                        <input type="number" id="mlFee" min="0" step="500"
                               class="border-0 bg-transparent p-0 fw-bold fs-5 w-100"
                               style="color: var(--ml-cfg-ink)" aria-label="كلفة المعاينة بالليرة السورية">
                    </span>
                    <span class="ml-cfg-stat-label">ل.س</span>
                </label>
            </div>
            <div class="col-12 col-md-6">
                <label class="ml-cfg-stat w-100 mb-0" for="mlDuration">
                    <span class="ml-ico" aria-hidden="true">access_time</span>
                    <span class="flex-fill">
                        <span class="ml-cfg-stat-label d-block">مدة الموعد الافتراضية</span>
                        <input type="number" id="mlDuration" min="5" max="120" step="5"
                               class="border-0 bg-transparent p-0 fw-bold fs-5 w-100"
                               style="color: var(--ml-cfg-ink)" aria-label="مدة الموعد بالدقائق">
                    </span>
                    <span class="ml-cfg-stat-label">دقيقة</span>
                </label>
            </div>
        </div>

        {{-- Booking window --}}
        <section class="ml-panel">
            <div class="ml-panel-head">نافذة الحجز المسبق</div>
            <div class="p-3 d-flex flex-column gap-2">
                <label class="ml-cfg-row mb-0" for="mlAdvanceDays">
                    <span class="flex-fill">يسمح بالحجز حتى</span>
                    <input type="number" id="mlAdvanceDays" min="1" max="180"
                           class="border-0 bg-transparent p-0 fw-bold text-start"
                           style="width: 4rem; color: var(--ml-deep)"
                           aria-label="عدد الأيام المسموح الحجز خلالها">
                    <span class="fw-bold" style="color: var(--ml-deep)">يوماً مقدماً</span>
                </label>
                <p class="ml-topbar-count mb-0">
                    تُحسب أيام الدوام فقط؛ الأيام المغلقة لا تُحتسب ضمن هذا العدد.
                </p>
            </div>
        </section>

        {{-- Patient notes --}}
        <section class="ml-panel flex-fill d-flex flex-column">
            <div class="ml-panel-head">
                <span class="ml-ico" aria-hidden="true">people_alt</span>
                <span class="flex-fill">تعليمات للمرضى</span>
                <span class="ml-topbar-count">اختياري</span>
            </div>
            <textarea class="ml-textarea flex-fill" id="mlPatientNotes" maxlength="2000"
                      aria-label="تعليمات تظهر للمرضى"></textarea>
        </section>

        <div class="d-flex align-items-center gap-2 flex-wrap">
            <p class="ml-topbar-count mb-0" id="mlSettingsStatus"></p>
            <div class="d-flex gap-2 ms-auto">
                <a class="btn ml-btn-outline" href="{{ route('staff.schedule-templates') }}">
                    تخطٍّ إلى الجدول الأسبوعي
                </a>
                <button type="submit" class="btn ml-btn-cfg" id="mlSettingsSubmit">
                    حفظ ومتابعة
                    <span class="ml-ico align-middle me-1" aria-hidden="true">arrow_back</span>
                </button>
            </div>
        </div>
    </form>
@endsection

@push('scripts')
    <script src="{{ \App\Support\StaticAsset::url('js/staff/settings.js') }}"></script>
@endpush
