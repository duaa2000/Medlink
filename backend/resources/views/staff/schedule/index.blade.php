@extends('layouts.staff')

@section('title', 'ميدلينك | جدول المواعيد')
@section('heading', 'جدول المواعيد')

@section('topbar-search')
    <label class="ml-search d-none d-md-flex" for="mlScheduleSearch">
        <span class="ml-ico" aria-hidden="true">search</span>
        <input id="mlScheduleSearch" type="search" placeholder="البحث باسم المريض أو رقم الهاتف…"
               aria-label="البحث باسم المريض أو رقم الهاتف">
        <span class="ml-kbd d-none d-xl-inline" aria-hidden="true">/</span>
    </label>
@endsection

@section('content')
    <div class="d-flex flex-column gap-3 h-100">

        {{-- Day navigator --}}
        <div class="d-flex align-items-center gap-2 flex-wrap">
            <div class="d-flex align-items-center bg-white rounded-3 shadow-sm px-1">
                {{-- RTL: chevron_right points at the earlier day. --}}
                <button type="button" class="ml-logout text-dark px-2 py-2" id="mlPrevDay"
                        aria-label="اليوم السابق">
                    <span class="ml-ico fs-5" aria-hidden="true">chevron_right</span>
                </button>
                <span class="fw-bold px-2" id="mlDayLabel">—</span>
                <button type="button" class="ml-logout text-dark px-2 py-2" id="mlNextDay"
                        aria-label="اليوم التالي">
                    <span class="ml-ico fs-5" aria-hidden="true">chevron_left</span>
                </button>
            </div>

            <label class="btn ml-btn-outline py-2 px-3 d-flex align-items-center gap-2 mb-0">
                <span class="ml-ico" aria-hidden="true">calendar_month</span>
                <span class="d-none d-sm-inline">اختر تاريخ</span>
                <input type="date" id="mlDatePicker" class="border-0 bg-transparent p-0"
                       style="width: 8.5rem" aria-label="اختر تاريخاً">
            </label>

            <button type="button" class="ml-row-btn ml-row-btn-plain" id="mlTodayButton">
                اليوم
                <span class="ml-kbd d-none d-xl-inline ms-1" aria-hidden="true">T</span>
            </button>

            <span class="ml-topbar-count ms-auto" id="mlDaySummary"></span>
        </div>

        {{--
            Status filters. The counts come from the API's own `counts` block,
            never from counting the rendered rows — cancelled appointments are
            excluded from `items` by default but still counted.
        --}}
        <div class="d-flex align-items-center gap-2 flex-wrap" id="mlFilters" role="group"
             aria-label="تصفية حسب الحالة"></div>

        <section class="ml-card flex-fill d-flex flex-column overflow-hidden" aria-label="مواعيد اليوم">
            <div class="ml-thead" role="row">
                <span>#</span>
                <span>اسم المريض</span>
                <span class="ml-cell-phone">رقم الهاتف</span>
                <span>الوقت المتوقع</span>
                <span>الحالة</span>
                <span>إجراءات</span>
            </div>

            <div class="ml-table-wrap" id="mlScheduleBody" aria-live="polite"></div>

            <div class="ml-card-foot">
                <span id="mlScheduleFoot"></span>
                <label class="form-check form-switch d-flex align-items-center gap-2 mb-0 ms-auto">
                    <input class="form-check-input" type="checkbox" id="mlShowCancelled">
                    <span class="ml-topbar-count">إظهار الملغاة</span>
                </label>
            </div>
        </section>
    </div>
@endsection

@section('shortcuts')
    <span><span class="ml-kbd">/</span> بحث</span>
    <span><span class="ml-kbd">← →</span> تغيير اليوم</span>
    <span><span class="ml-kbd">T</span> العودة لليوم</span>
    <span><span class="ml-kbd">N</span> مريض جديد</span>
@endsection

@push('scripts')
    <script src="{{ \App\Support\StaticAsset::url('js/staff/shortcuts.js') }}"></script>
    <script src="{{ \App\Support\StaticAsset::url('js/staff/schedule.js') }}"></script>
@endpush
