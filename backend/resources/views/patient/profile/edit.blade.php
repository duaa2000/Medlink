@extends('layouts.patient')

@section('title', 'ملفي الشخصي | ميدلينك')

@section('content')
<div class="container-lg py-3 py-lg-4">
    <h1 class="h4 fw-bold mb-1">ملفي الشخصي</h1>
    <p class="text-muted mb-4">بياناتك تُستخدم في حجز المواعيد وتنبيهات الدور فقط.</p>

    <div class="row g-4">
        <div class="col-lg-9">
            <form id="ml-profile-form" class="ml-card ml-card-lg p-4">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label fw-bold small text-navy">الاسم بالكامل</label>
                        <div class="ml-input-group bg-white border border-2" style="border-color:var(--ml-teal)!important">
                            <i class="bi bi-person text-teal"></i>
                            <input id="ml-full-name" type="text" class="form-control-plaintext ml-input-value" required>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-bold small text-navy">رقم الهاتف</label>
                        <div class="ml-input-group">
                            <i class="bi bi-telephone text-muted"></i>
                            <span id="ml-phone" class="ml-input-value" dir="ltr"></span>
                            <i class="bi bi-lock text-muted"></i>
                        </div>
                        <div class="small text-muted mt-1">رقم الهاتف هو هويتك في MedLink ولا يمكن تغييره من هنا.</div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-bold small text-navy">تاريخ الميلاد</label>
                        <div class="ml-input-group bg-white">
                            <i class="bi bi-cake2 text-muted"></i>
                            <input id="ml-dob" type="date" class="form-control-plaintext ml-input-value">
                        </div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-bold small text-navy">المحافظة</label>
                        <div class="ml-input-group bg-white">
                            <i class="bi bi-geo-alt text-muted"></i>
                            <select id="ml-governorate" class="form-select-plaintext ml-input-value border-0 bg-transparent">
                                <option value="">— غير محدد —</option>
                            </select>
                        </div>
                    </div>
                </div>

                <hr class="my-4">

                <h2 class="h6 fw-bold mb-2">تنبيهات الدور</h2>
                <div class="d-flex align-items-center gap-3 bg-light rounded-4 p-3">
                    <div class="flex-grow-1">
                        <div class="fw-bold small">تنبيهي قبل دوري</div>
                        <div class="text-muted small">قريباً — هذه الميزة قيد التطوير.</div>
                    </div>
                    <div class="form-check form-switch m-0">
                        <input class="form-check-input" type="checkbox" disabled>
                    </div>
                </div>

                <div id="ml-profile-feedback" class="small mt-3 d-none"></div>

                <div class="d-flex gap-2 mt-4">
                    <button type="submit" class="btn ml-btn-primary px-4 py-2">حفظ التعديلات</button>
                    <button type="button" id="ml-profile-reset" class="btn ml-btn-outline px-4 py-2">تراجع</button>
                </div>
            </form>
        </div>

        <div class="col-lg-3">
            <div class="ml-card ml-card-lg p-4 text-center">
                <div class="ml-avatar mx-auto" style="width:80px;height:80px;font-size:2rem" id="ml-avatar-initial">م</div>
                <div id="ml-display-name" class="fw-bold fs-5 mt-2">—</div>
            </div>
        </div>
    </div>
</div>

@push('scripts')
<script src="{{ \App\Support\PatientAsset::url('js/patient/profile.js') }}"></script>
@endpush
@endsection
