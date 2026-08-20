<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>لوحة موظف العيادة</title>
</head>
<body>
    <h1>مرحبا، {{ $staff->full_name }}</h1>

    <form method="POST" action="{{ route('staff.logout') }}">
        @csrf
        <button type="submit">تسجيل الخروج</button>
    </form>
</body>
</html>
