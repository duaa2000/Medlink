@extends('layouts.staff')

@section('title', 'ميدلينك | الجدول الأسبوعي')
@section('heading', 'الجدول الأسبوعي')
@section('body-class', 'ml-cfg')

@section('content')
    <div class="d-flex flex-column gap-3 h-100">

        <div class="ml-steps">
            <span class="ml-step is-done">1</span>
            <span class="ml-step-line is-done"></span>
            <span class="ml-step is-done" aria-current="step">2</span>
            <span class="ml-topbar-count ms-2">الخطوة ٢ من ٢ — الجدول الأسبوعي</span>
        </div>

        <p class="ml-topbar-count ml-cfg-hint mb-0">
            كل الحقول قابلة للتعديل. «العدد الكلي» هو سعة اليوم كاملة ويشمل المرضى الزائرين،
            و«الحد الأقصى للحجز المسبق» سقف لا يحجز مكاناً — ما لا يُستخدم منه يعود للحجز اليومي.
        </p>

        {{--
            One card per weekday. A day with no template is closed: turning its
            switch on creates one, turning it off soft-deletes it. Already
            generated sessions keep their own snapshot of capacity, so editing a
            template never changes a day that is already running or booked
            (STAFF_API_DOCS.md §6.2).
        --}}
        <div class="d-flex flex-column gap-2 flex-fill" id="mlWeekGrid" aria-live="polite"></div>

        <div class="d-flex align-items-center gap-2 flex-wrap">
            <p class="ml-topbar-count mb-0" id="mlTemplatesStatus"></p>
            <div class="d-flex gap-2 ms-auto">
                <a class="btn ml-btn-outline" href="{{ route('staff.settings') }}">
                    <span class="ml-ico align-middle ms-1" aria-hidden="true">arrow_forward</span>
                    رجوع للإعدادات
                </a>
                <a class="btn ml-btn-cfg" href="{{ route('staff.dashboard') }}">إنهاء</a>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
    <script src="{{ \App\Support\StaticAsset::url('js/staff/schedule-templates.js') }}"></script>
@endpush
