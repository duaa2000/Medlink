<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>تسجيل الدخول</title>
</head>
<body>
    <h1>تسجيل الدخول</h1>

    @if (session('status'))
        <p>{{ session('status') }}</p>
    @endif

    <form method="POST" action="{{ route('patient.request-otp') }}">
        @csrf
        <div>
            <label for="phone">رقم الهاتف</label>
            <input id="phone" name="phone" type="text" value="{{ old('phone', session('phone')) }}">
        </div>
        <div>
            <label for="full_name">الاسم</label>
            <input id="full_name" name="full_name" type="text" value="{{ old('full_name') }}">
        </div>
        <button type="submit">إرسال رمز التحقق</button>
    </form>

    @if (session('phone'))
        <form method="POST" action="{{ route('patient.verify-otp') }}">
            @csrf
            <input type="hidden" name="phone" value="{{ session('phone') }}">
            <div>
                <label for="code">رمز التحقق</label>
                <input id="code" name="code" type="text" maxlength="6" required>
            </div>
            <button type="submit">تأكيد الرمز</button>
        </form>
    @endif
</body>
</html>
