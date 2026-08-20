<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>تسجيل دخول موظف العيادة</title>
</head>
<body>
    <h1>تسجيل دخول موظف العيادة</h1>

    @if ($errors->any())
        <ul>
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    @endif

    <form method="POST" action="{{ route('staff.login.attempt') }}">
        @csrf
        <div>
            <label for="phone">رقم الهاتف</label>
            <input id="phone" name="phone" type="text" value="{{ old('phone') }}">
        </div>
        <div>
            <label for="password">كلمة المرور</label>
            <input id="password" name="password" type="password">
        </div>
        <button type="submit">تسجيل الدخول</button>
    </form>
</body>
</html>
