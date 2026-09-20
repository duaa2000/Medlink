@extends('layouts.patient')

@section('title', 'حجز موعد | ميدلينك')

@section('content')
<div class="container-lg py-3 py-lg-4" data-clinic-id="{{ $clinic->id }}" data-clinic-timezone="{{ $clinic->timezone }}">
    <div class="d-flex align-items-center gap-2 mb-3">
        <a href="{{ route('patient.dashboard') }}" class="btn ml-btn-outline d-inline-flex align-items-center justify-content-center" style="width:42px;height:42px;padding:0;border-radius:50%" title="العودة إلى الرئيسية">
            <i class="bi bi-arrow-right"></i>
        </a>
        <div>
            <h1 class="h4 fw-bold mb-1">حجز موعد</h1>
            <p class="text-muted mb-0">
                {{ \App\Support\DoctorDisplay::name($clinic->doctor?->full_name) }} ·
                {{ $clinic->governorate?->name_ar }}{{ $clinic->address_text ? ' — '.$clinic->address_text : '' }}
            </p>
        </div>
    </div>

    <div class="row g-4">
        <div class="col-lg-8 d-flex flex-column gap-3">
            <div class="ml-card ml-card-lg p-3 p-lg-4">
                <div class="d-flex align-items-center gap-2 mb-3">
                    <span class="ml-step-num">١</span>
                    <h2 class="h6 fw-bold mb-0">اسم المريض</h2>
                </div>
                <div class="ml-input-group bg-white">
                    <i class="bi bi-person text-teal"></i>
                    <input id="ml-attendee-name" type="text" class="form-control-plaintext ml-input-value" placeholder="اسم المريض">
                </div>
                <div class="small text-muted mt-2">غيّر الاسم إذا كنت تحجز لشخص آخر.</div>
            </div>

            <div class="ml-card ml-card-lg p-3 p-lg-4">
                <div class="d-flex align-items-center gap-2 mb-3">
                    <span class="ml-step-num">٢</span>
                    <h2 class="h6 fw-bold mb-0">نوع الحجز</h2>
                </div>
                <div class="row g-3">
                    <div class="col-md-6">
                        <button id="ml-mode-today" type="button" class="ml-mode-card">
                            <div class="d-flex align-items-center gap-2">
                                <i class="bi bi-lightning-charge"></i>
                                <span class="fw-bold">موعد اليوم</span>
                            </div>
                            <div class="ml-mode-sub mt-2">تُضاف مباشرة إلى دور اليوم عند توفر الحجز اليومي.</div>
                            <div id="ml-today-status" class="small fw-bold mt-2"></div>
                        </button>
                    </div>
                    <div class="col-md-6">
                        <button id="ml-mode-advance" type="button" class="ml-mode-card">
                            <div class="d-flex align-items-center gap-2">
                                <i class="bi bi-calendar-event"></i>
                                <span class="fw-bold">حجز مسبق</span>
                            </div>
                            <div class="ml-mode-sub mt-2">اختر يوماً من الأيام المتاحة للحجز. الحجز باليوم فقط دون وقت محدد.</div>
                        </button>
                    </div>
                </div>
                <div id="ml-mode-message" class="ml-info-banner mt-3 d-none"></div>
            </div>

            <div id="ml-days-card" class="ml-card ml-card-lg p-3 p-lg-4 d-none">
                <div class="d-flex align-items-center gap-2 mb-3">
                    <span class="ml-step-num">٣</span>
                    <h2 class="h6 fw-bold mb-0">اختر اليوم</h2>
                </div>
                <div id="ml-days-grid" class="row g-2"></div>
                <div id="ml-days-empty" class="ml-empty d-none">لا توجد أيام متاحة للحجز المسبق حالياً.</div>
            </div>
        </div>

        <div class="col-lg-4">
            <div class="ml-card ml-card-lg p-3 p-lg-4 position-sticky" style="top:90px">
                <h2 class="h6 fw-bold mb-3">ملخص الحجز</h2>
                <dl class="ml-summary mb-3">
                    <div class="d-flex justify-content-between py-2 border-bottom">
                        <dt class="text-muted small">الطبيب</dt>
                        <dd class="fw-bold mb-0">{{ \App\Support\DoctorDisplay::name($clinic->doctor?->full_name) }}</dd>
                    </div>
                    <div class="d-flex justify-content-between py-2 border-bottom">
                        <dt class="text-muted small">العيادة</dt>
                        <dd class="fw-bold mb-0">{{ $clinic->governorate?->name_ar }}</dd>
                    </div>
                    <div class="d-flex justify-content-between py-2">
                        <dt class="text-muted small">اليوم المحجوز</dt>
                        <dd id="ml-summary-date" class="fw-bold mb-0">—</dd>
                    </div>
                </dl>
                <button id="ml-confirm-btn" class="btn ml-btn-primary w-100 py-2" disabled>
                    <i class="bi bi-check-circle me-1"></i> تأكيد الحجز
                </button>
                <div id="ml-booking-error" class="text-danger small mt-2 d-none"></div>
            </div>
            <div class="ml-info-banner d-flex gap-2 mt-3">
                <i class="bi bi-info-circle text-teal"></i>
                <span class="small">الوقت الذي تراه تقديري: رقم دورك يحدده تسلسل العيادة، وقد يتأخر وقت الدخول ولن يتقدّم أبداً.</span>
            </div>
        </div>
    </div>
</div>

@push('scripts')
<script src="{{ \App\Support\StaticAsset::url('js/patient/booking.js') }}"></script>
@endpush
@endsection
