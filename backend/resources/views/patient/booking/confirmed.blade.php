@extends('layouts.patient')

@section('title', 'تم تأكيد الحجز | ميدلينك')

@section('content')
<div class="container-lg py-3 py-lg-4" data-visit-id="{{ $visitId }}">
    <div id="ml-confirmed-loading" class="text-center py-5">
        <div class="spinner-border text-teal" role="status"></div>
    </div>

    <div id="ml-confirmed-body" class="d-none">
        <div class="ml-crown rounded-4 p-4 mb-4 text-center">
            <div class="ml-otp-icon bg-white bg-opacity-25 mx-auto mb-2"><i class="bi bi-check-lg"></i></div>
            <h1 class="h4 fw-bold mb-1">تم حجز موعدك بنجاح</h1>
            <p id="ml-confirmed-sub" class="opacity-75 mb-0"></p>
        </div>

        <div class="row g-4">
            <div class="col-lg-8">
                <div class="ml-card ml-card-lg p-4 text-center">
                    <div id="ml-number-block">
                        <div class="text-muted small">رقم دورك</div>
                        <div id="ml-queue-number" class="ml-queue-number display-1 my-2">—</div>
                    </div>
                    <div id="ml-waiting-block" class="d-none">
                        <div class="text-muted small">رقم دورك</div>
                        <div class="fw-bold fs-4 my-2">سيُحدَّد رقم دورك عند استدعائك</div>
                        <p class="text-muted small">تمت إضافتك إلى جلسة اليوم. لا نعرض رقماً مؤقتاً أبداً.</p>
                    </div>

                    <div class="ml-info-banner text-start mt-2">
                        <div class="text-muted small">الوقت المتوقع للدخول</div>
                        <div id="ml-expected-time" class="fw-bold fs-5">—</div>
                    </div>

                    <div class="d-flex gap-2 mt-4">
                        <a href="{{ route('patient.dashboard') }}" class="btn ml-btn-primary flex-grow-1 py-2">
                            <i class="bi bi-house me-1"></i> العودة إلى الرئيسية
                        </a>
                        <button id="ml-cancel-btn" class="btn ml-btn-danger-outline py-2 px-4">إلغاء الموعد</button>
                    </div>
                </div>
            </div>

            <div class="col-lg-4 d-flex flex-column gap-3">
                <div class="ml-card ml-card-lg p-4">
                    <h2 class="h6 fw-bold mb-3">تفاصيل الموعد</h2>
                    <div id="ml-detail-list"></div>
                </div>
                <div class="ml-info-banner d-flex gap-2">
                    <i class="bi bi-info-circle text-teal"></i>
                    <span class="small">الوقت المتوقع قد يتأخر ولن يتقدّم أبداً عن الوقت المعروض. سنحدّثه تلقائياً في صفحة تتبع الدور.</span>
                </div>
            </div>
        </div>
    </div>
</div>

@push('scripts')
<script src="{{ \App\Support\PatientAsset::url('js/patient/confirmed.js') }}"></script>
@endpush
@endsection
