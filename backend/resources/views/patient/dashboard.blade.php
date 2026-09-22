@extends('layouts.patient')

@section('title', 'ابحث عن طبيب | ميدلينك')

@section('content')
<div class="container-lg pt-3 pt-lg-4">
    <h2 id="ml-active-visit-title" class="h6 fw-bold mb-2 d-none">المواعيد المحجوزة</h2>
    <div id="ml-active-visit" class="d-flex flex-column gap-3 mb-4"></div>
</div>

<div class="ml-crown ml-crown-mobile d-lg-none py-3 px-3 mb-3">
    <h1 class="h5 fw-bold mb-3">ابحث عن طبيب</h1>
    <div class="ml-input-group bg-white mb-2">
        <i class="bi bi-search text-teal"></i>
        <input id="ml-search-q-mobile" type="text" class="form-control-plaintext ml-input-value" placeholder="التخصص أو اسم الطبيب">
    </div>
</div>

<div class="container-lg py-3 py-lg-4">
    <div class="d-none d-lg-block ml-crown rounded-4 p-4 mb-4">
        <h1 class="h3 fw-bold mb-1">ابحث عن طبيب واحجز موعدك</h1>
        <p class="opacity-75 mb-3">اختر التخصص والمحافظة، وستظهر العيادات المتاحة للحجز اليوم.</p>
        <div class="ml-card d-flex gap-3 align-items-center p-3">
            <div class="ml-input-group flex-grow-1">
                <i class="bi bi-search text-teal"></i>
                <input id="ml-search-q" type="text" class="form-control-plaintext ml-input-value" placeholder="التخصص أو اسم الطبيب">
            </div>
            <div class="ml-input-group" style="min-width:220px">
                <i class="bi bi-geo-alt text-teal"></i>
                <select id="ml-search-gov" class="form-select-plaintext ml-input-value border-0 bg-transparent">
                    <option value="">كل المحافظات</option>
                </select>
            </div>
            <button id="ml-search-btn" class="btn ml-btn-primary px-4">بحث</button>
        </div>
    </div>

    <div id="ml-doctors-section" class="row g-4">
        <div class="col-lg-3 d-none d-lg-block">
            <div class="ml-card p-3">
                <h2 class="h6 fw-bold mb-3">تصفية النتائج</h2>
                <div class="small fw-bold text-muted mb-2">التخصص</div>
                <div id="ml-spec-chips-rail" class="d-flex flex-column gap-2"></div>
            </div>
        </div>

        <div class="col-lg-9">
            <div id="ml-spec-chips" class="d-flex flex-wrap gap-2 mb-3 d-lg-none"></div>
            <div class="d-flex justify-content-between align-items-baseline mb-3">
                <h2 id="ml-results-count" class="h6 fw-bold mb-0">جارٍ التحميل...</h2>
            </div>
            {{-- align-items-start: without it, Bootstrap's row stretches every
                 column to the tallest one, so expanding a single card visually
                 grows every card in its row instead of just its own. --}}
            <div id="ml-doctors" class="row g-3 align-items-start"></div>
            <div id="ml-doctors-empty" class="ml-empty d-none">
                <i class="bi bi-search fs-1 d-block mb-2"></i>
                لا يوجد أطباء مطابقون لبحثك حالياً.
            </div>
            <nav id="ml-pagination" class="mt-4"></nav>
        </div>
    </div>
</div>

<template id="ml-doctor-card-tpl">
    <div class="col-12 col-md-6 col-lg-4">
        <div class="ml-card p-3 d-flex flex-column gap-2 ml-doctor-card position-relative" role="button" tabindex="0">
            <span class="ml-doctor-availability position-absolute"></span>
            <div class="d-flex gap-3 align-items-start">
                <div class="ml-doctor-avatar"><i class="bi bi-person"></i></div>
                <div class="flex-grow-1">
                    <div class="fw-bold ml-doctor-name"></div>
                    <div class="text-teal small fw-bold ml-doctor-spec"></div>
                    <div class="text-muted small ml-doctor-city"></div>
                    <span class="ml-doctor-hint">اضغط للمزيد من التفاصيل</span>
                </div>
                <i class="bi bi-chevron-down ml-doctor-chevron align-self-end"></i>
            </div>
            <div class="ml-doctor-detail d-none border-top pt-2 small text-muted"></div>
        </div>
    </div>
</template>

@push('scripts')
<script src="{{ \App\Support\StaticAsset::url('js/patient/search.js') }}"></script>
@endpush
@endsection
