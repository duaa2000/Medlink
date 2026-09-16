@extends('layouts.patient')

@section('title', 'تسجيل الدخول | ميدلينك')

@section('content')
<div class="ml-auth-wrap d-flex align-items-center justify-content-center min-vh-100 py-4">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-12 col-md-8 col-lg-5">
                <div class="ml-crown ml-crown-mobile text-center py-4 px-3 mb-0">
                    <img src="{{ asset('images/home/medlink-logo.png') }}" alt="MedLink" height="30" class="bg-white rounded-3 p-2 mb-3">
                    <h1 class="fw-bold h4 mb-2">مرحباً بك في MedLink</h1>
                    <p class="small mb-0 opacity-75">سجل دخولك للبدء في تنظيم مواعيدك الطبية بكل سهولة</p>
                </div>

                <div class="ml-card ml-card-lg p-4 mt-n2 position-relative">
                    @if (session('status'))
                        <div class="alert alert-success py-2 small">{{ session('status') }}</div>
                    @endif

                    @if (! session('phone'))
                        <form method="POST" action="{{ route('patient.request-otp') }}" novalidate>
                            @csrf
                            <div class="mb-3">
                                <label for="full_name" class="form-label fw-bold small text-navy">الاسم بالكامل</label>
                                <div class="ml-input-group @error('full_name') border border-danger @enderror">
                                    <i class="bi bi-person text-teal"></i>
                                    <input id="full_name" name="full_name" type="text" class="form-control-plaintext ml-input-value"
                                           placeholder="ادخل اسمك الكامل" value="{{ old('full_name') }}" autocomplete="name">
                                </div>
                                @error('full_name')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
                            </div>
                            <div class="mb-4">
                                <label for="phone" class="form-label fw-bold small text-navy">رقم الهاتف</label>
                                <div class="ml-input-group @error('phone') border border-danger @enderror">
                                    <i class="bi bi-telephone text-teal"></i>
                                    <input id="phone" name="phone" type="tel" class="form-control-plaintext ml-input-value" dir="ltr"
                                           placeholder="0999999999" value="{{ old('phone') }}" required autocomplete="tel">
                                </div>
                                @error('phone')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
                            </div>
                            <button type="submit" class="btn ml-btn-primary w-100 py-2">متابعة</button>
                            <p class="text-center small text-muted mt-3 mb-0">
                                بالمتابعة أنت توافق على شروط الاستخدام وسياسة الخصوصية
                            </p>
                        </form>
                    @else
                        <form method="POST" action="{{ route('patient.verify-otp') }}" novalidate>
                            @csrf
                            <input type="hidden" name="phone" value="{{ session('phone') }}">
                            <div class="text-center mb-3">
                                <div class="ml-otp-icon mx-auto mb-2"><i class="bi bi-chat-dots"></i></div>
                                <p class="small text-muted mb-1">لقد أرسلنا رمز التحقق إلى رقمك</p>
                                <p class="fw-bold text-navy mb-0" dir="ltr">{{ session('phone') }}</p>
                            </div>
                            <div class="mb-3">
                                <label for="code" class="form-label fw-bold small text-navy text-center d-block">رمز التحقق</label>
                                <input id="code" name="code" type="text" inputmode="numeric" maxlength="6" required autofocus
                                       class="form-control text-center fs-3 fw-bold @error('code') is-invalid @enderror"
                                       style="letter-spacing:.4em;" dir="ltr">
                                @error('code')<div class="text-danger small mt-1 text-center">{{ $message }}</div>@enderror
                            </div>
                            <button type="submit" class="btn ml-btn-primary w-100 py-2">تحقق الآن</button>
                            <div class="ml-info-banner d-flex gap-2 mt-3">
                                <i class="bi bi-info-circle text-teal"></i>
                                <span class="small">لم يصلك الرمز؟ تأكد من تغطية الشبكة. الرمز صالح لمدة عشر دقائق.</span>
                            </div>
                        </form>
                        <form method="POST" action="{{ route('patient.request-otp') }}" class="mt-2">
                            @csrf
                            <input type="hidden" name="phone" value="{{ session('phone') }}">
                            <button type="submit" class="btn btn-link w-100 fw-bold text-muted text-decoration-none">إعادة إرسال الرمز</button>
                        </form>
                    @endif
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
