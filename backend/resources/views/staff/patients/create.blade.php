@extends('layouts.staff')

@section('title', 'ميدلينك | إضافة مريض')
@section('heading', 'إضافة مريض')

@section('content')
    <form class="ml-card p-3 p-xl-4 h-100 d-flex flex-column gap-4" id="mlAddPatientForm" novalidate>
        <div class="row g-4 flex-fill">

            {{-- Patient identity --}}
            <div class="col-12 col-xl-4 d-flex flex-column">
                <h2 class="fs-6 fw-bold mb-1">بيانات المريض</h2>
                <p class="ml-topbar-count mb-0">الاسم ورقم الهاتف فقط — الباقي اختياري.</p>

                <label class="ml-field-label mt-4" for="mlAttendeeName">اسم المريض</label>
                <div class="ml-input-group" id="mlAttendeeNameGroup">
                    <span class="ml-ico" aria-hidden="true">people_alt</span>
                    <input id="mlAttendeeName" name="attendee_name" type="text" maxlength="255"
                           required autocomplete="off" placeholder="الاسم الكامل" autofocus>
                </div>
                <span class="ml-field-error" id="mlAttendeeNameError" hidden></span>

                <label class="ml-field-label mt-3" for="mlPhone">رقم الهاتف</label>
                <div class="ml-input-group" id="mlPhoneGroup">
                    <span class="ml-ico" aria-hidden="true">phone_iphone</span>
                    <input id="mlPhone" name="phone" type="tel" inputmode="tel" dir="ltr"
                           maxlength="20" required autocomplete="off" placeholder="9xx xxx xxx">
                </div>
                <span class="ml-field-error" id="mlPhoneError" hidden></span>

                {{--
                    STAFF_API_DOCS.md §7.9: the phone is the identity. A known
                    phone reuses that patient and the name entered here is
                    stored on the appointment as attendee_name — it never
                    overwrites the patient's own registered name.
                --}}
                <div class="ml-note mt-4">
                    <span class="ml-ico" aria-hidden="true">badge</span>
                    <span>رقم الهاتف هو هوية المريض. إن كان الرقم معروفاً سيُستخدم سجل المريض نفسه،
                        ويُحفظ الاسم المُدخل على هذا الموعد دون تغيير اسم حسابه.</span>
                </div>

                <div class="ml-note mt-3" id="mlWalkInNote">
                    <span class="ml-ico" aria-hidden="true">bolt</span>
                    <span>مريض زائر الآن؟ اترك «تحديد وقت» مطفأً ليأخذ أول موعد متاح.</span>
                </div>
            </div>

            {{-- Date and time --}}
            <div class="col-12 col-xl-8 d-flex flex-column gap-3">
                <section class="ml-panel">
                    <div class="ml-panel-head">
                        <span class="flex-fill">اختر التاريخ</span>
                        <span class="ml-topbar-count" id="mlSelectedSessionInfo"></span>
                    </div>
                    <div class="p-3">
                        <div class="ml-daygrid" id="mlDayGrid"></div>
                        <div class="d-flex align-items-center gap-2 mt-3">
                            <label class="ml-topbar-count mb-0" for="mlExactDate">أو تاريخ آخر</label>
                            <input type="date" id="mlExactDate" class="ml-cfg-input px-2" style="max-width: 11rem"
                                   aria-label="تاريخ آخر">
                        </div>
                    </div>
                </section>

                <section class="ml-panel flex-fill">
                    <div class="ml-panel-head">
                        <span class="flex-fill">تحديد وقت</span>
                        <label class="form-check form-switch mb-0">
                            <input class="form-check-input" type="checkbox" id="mlTimeToggle"
                                   aria-label="تحديد وقت للموعد">
                        </label>
                    </div>
                    <div class="p-3" id="mlTimeSection" hidden>
                        {{--
                            These are the session's nominal times, offered as
                            shortcuts. They are not an availability list: the
                            server decides where the appointment actually lands
                            — a free slot, or an insertion between two
                            appointments (capped at 3 per gap) — and answers
                            with the real position. STAFF_API_DOCS.md §7.9.
                        --}}
                        <div class="ml-slotgrid" id="mlSlotGrid"></div>
                        <div class="d-flex align-items-center gap-2 mt-3">
                            <label class="ml-topbar-count mb-0" for="mlExactTime">أو وقت آخر</label>
                            <input type="time" id="mlExactTime" class="ml-cfg-input px-2" style="max-width: 9rem"
                                   aria-label="وقت آخر">
                        </div>
                        <p class="ml-topbar-count mt-3 mb-0">
                            يحدّد النظام الموضع النهائي في القائمة؛ قد يُدرج الموعد بين موعدين قائمين
                            دون تغيير أرقامهما.
                        </p>
                    </div>
                    <div class="p-3 ml-topbar-count" id="mlNoTimeHint">
                        سيأخذ المريض أول موعد متاح في اليوم المحدد.
                    </div>
                </section>
            </div>
        </div>

        {{-- Summary + submit --}}
        <div class="d-flex align-items-center gap-3 flex-wrap border-top pt-3">
            <div>
                <p class="fw-bold mb-0" id="mlSummaryLine">اختر اليوم لإضافة الموعد</p>
                <p class="ml-topbar-count mb-0" id="mlSummaryHint">سيتلقى المريض إشعاراً بالحجز.</p>
            </div>
            <div class="d-flex gap-2 ms-auto">
                <a class="btn ml-btn-outline" href="{{ route('staff.dashboard') }}">إلغاء</a>
                <button type="submit" class="btn ml-btn-primary" id="mlAddSubmit" disabled>
                    <span class="ml-ico align-middle ms-1" aria-hidden="true">person_add_alt_1</span>
                    إضافة
                </button>
            </div>
        </div>
    </form>
@endsection

@section('shortcuts')
    <span><span class="ml-kbd">Enter</span> إضافة وحفظ</span>
    <span><span class="ml-kbd">Tab</span> الحقل التالي</span>
    <span><span class="ml-kbd">Esc</span> رجوع للرئيسية</span>
@endsection

@push('scripts')
    <script src="{{ \App\Support\StaticAsset::url('js/staff/shortcuts.js') }}"></script>
    <script src="{{ \App\Support\StaticAsset::url('js/staff/add-patient.js') }}"></script>
@endpush
