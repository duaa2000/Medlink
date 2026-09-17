@extends('layouts.staff')

@section('title', 'ميدلينك | تسجيل دخول العيادة')
@section('body-class', 'ml-login')

@section('content')
    <main class="ml-login-wrap">
        <div class="ml-login-brand">
            <img src="{{ asset('images/staff/medlink-logo.png') }}" alt="ميدلينك">
            <span>مدير العيادة الذكي</span>
        </div>

        <div class="ml-login-card">
            <h1 class="h4 fw-bold mb-0">تسجيل دخول العيادة</h1>

            {{--
                One generic message for every failure — not found, inactive and
                wrong password are deliberately indistinguishable
                (ClinicStaffAuthService), so the form must not narrate which.
            --}}
            @if ($errors->any())
                <div class="alert alert-danger mt-3 mb-0 py-2 px-3 small" role="alert">
                    {{ $errors->first() }}
                </div>
            @endif

            <form method="POST" action="{{ route('staff.login.attempt') }}" novalidate>
                @csrf

                <label class="ml-field-label mt-4" for="mlStaffPhone">رقم الهاتف</label>
                <div class="ml-input-group">
                    <span class="ml-ico" aria-hidden="true">phone_iphone</span>
                    <input id="mlStaffPhone" name="phone" type="tel" inputmode="tel" dir="ltr"
                           autocomplete="username" required maxlength="20"
                           placeholder="0912121212" value="{{ old('phone') }}" autofocus>
                </div>

                <label class="ml-field-label mt-3" for="mlStaffPassword">كلمة سر العيادة</label>
                <div class="ml-input-group">
                    <span class="ml-ico" aria-hidden="true">lock</span>
                    <input id="mlStaffPassword" name="password" type="password"
                           autocomplete="current-password" required>
                    <button type="button" class="ml-logout text-dark" id="mlTogglePassword"
                            aria-label="إظهار كلمة السر" aria-pressed="false">
                        <span class="ml-ico" aria-hidden="true">visibility_off</span>
                    </button>
                </div>

                <button type="submit" class="btn ml-btn-login w-100 mt-4">
                    <span class="ml-ico align-middle ms-1" aria-hidden="true">login</span>
                    دخول
                </button>
            </form>

            <p class="text-center small fw-semibold mt-4 mb-0">هل نسيت كلمة السر؟ تواصل مع الإدارة</p>
        </div>
    </main>
@endsection

@push('scripts')
<script>
    // The only script on this page: a show/hide toggle. Nothing is submitted
    // over fetch here — the credential post is an ordinary Blade form so the
    // browser's password manager and the CSRF token behave normally.
    (function () {
        'use strict';
        var toggle = document.getElementById('mlTogglePassword');
        var field = document.getElementById('mlStaffPassword');
        if (!toggle || !field) return;

        toggle.addEventListener('click', function () {
            var shown = field.type === 'text';
            field.type = shown ? 'password' : 'text';
            toggle.setAttribute('aria-pressed', String(!shown));
            toggle.setAttribute('aria-label', shown ? 'إظهار كلمة السر' : 'إخفاء كلمة السر');
            toggle.firstElementChild.textContent = shown ? 'visibility_off' : 'visibility';
        });
    })();
</script>
@endpush
