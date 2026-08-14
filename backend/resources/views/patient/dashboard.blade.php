<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>لوحة المريض</title>
</head>
<body>
    <h1>مرحبا، {{ $patient->full_name }}</h1>

    <form method="POST" action="{{ route('patient.logout') }}">
        @csrf
        <button type="submit">تسجيل الخروج</button>
    </form>
</body>
</html>
