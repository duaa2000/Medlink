@extends('layouts.patient')

@section('title', 'تتبع دورك المباشر | ميدلينك')

@section('content')
<div class="container-lg py-3 py-lg-4" data-visit-id="{{ $visitId }}">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
        <div class="d-flex align-items-center gap-2">
            <a href="{{ route('patient.dashboard') }}" class="btn ml-btn-outline d-inline-flex align-items-center justify-content-center" style="width:42px;height:42px;padding:0;border-radius:50%" title="العودة إلى الرئيسية">
                <i class="bi bi-arrow-right"></i>
            </a>
            <div>
                <h1 class="h4 fw-bold mb-1">تتبع دورك المباشر</h1>
                <p id="ml-queue-sub" class="text-muted mb-0"></p>
                <p id="ml-queue-date" class="text-muted small mb-0"></p>
            </div>
        </div>
        <div class="d-inline-flex align-items-center gap-2 bg-white rounded-pill px-3 py-2 shadow-sm">
            <span class="ml-live-dot"></span>
            <span id="ml-live-stamp" class="fw-bold small">—</span>
        </div>
    </div>

    <div class="row g-4">
        <div class="col-lg-8">
            <div class="ml-crown rounded-4 p-4 p-lg-5 d-flex flex-wrap align-items-center gap-4">
                <div class="text-center">
                    <div class="small opacity-75">رقم دورك الحالي</div>
                    <div id="ml-live-number" class="display-1 fw-bold my-2">—</div>
                </div>
                <div class="flex-grow-1 d-flex flex-column gap-3">
                    <div class="bg-white bg-opacity-10 rounded-4 p-3">
                        <div class="small opacity-75">الوقت المتوقع للدخول</div>
                        <div id="ml-live-expected" class="fs-4 fw-bold">—</div>
                        <div id="ml-live-session-msg" class="small opacity-75 mt-1"></div>
                    </div>
                    <span class="ml-lock-pill align-self-start"><i class="bi bi-lock"></i> رقمك ثابت ولن يتغيّر حتى نهاية الجلسة</span>
                </div>
            </div>
        </div>

        <div class="col-lg-4 d-flex flex-column gap-3">
            <div class="ml-card ml-card-lg p-4">
                <h2 class="h6 fw-bold mb-3">حالة الجلسة</h2>
                <div id="ml-track-steps" class="d-flex flex-column gap-3"></div>
            </div>
            <a id="ml-dashboard-link" href="{{ route('patient.dashboard') }}" class="btn ml-btn-outline py-2">
                <i class="bi bi-house me-1"></i> العودة إلى الرئيسية
            </a>
        </div>
    </div>
</div>

@push('scripts')
<script src="{{ \App\Support\StaticAsset::url('js/patient/queue.js') }}"></script>
@endpush
@endsection
