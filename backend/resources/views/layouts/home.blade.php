{{--
    Layout for the public marketing site.

    Deliberately separate from the staff and admin views: those are built on the
    project's Tailwind/Vite pipeline, this one loads Bootstrap from a CDN and
    never touches @vite. Neither stylesheet is ever present on the same page.
--}}
<!DOCTYPE html>
<html dir="rtl" lang="ar">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>@yield('title', 'ميدلينك | إدارة الدور وحجز المواعيد الطبية')</title>
    <meta name="description" content="@yield('description', 'ميدلينك — نظام رقمي لإدارة الدور وحجز المواعيد الطبية يربط المرضى بالعيادات والأطباء.')">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@300;400;500;700;800;900&display=swap" rel="stylesheet">

    {{-- Bootstrap RTL, to match the page's dir="rtl". --}}
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.rtl.min.css"
          integrity="sha384-dpuaG1suU0eT09tx5plTaGMLBsfDLzUCCUXOY2j/LSvXYuG6Bqs43ALlhIqAJVRb" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css"
          integrity="sha384-XGjxtQfXaH2tnPFa9x+ruJTuLE3Aa6LhHSWRr1XeTyhezb4abCG4ccI5AkVDxqC+" crossorigin="anonymous">

    {{-- Loaded last so the design's own type and colours win over Bootstrap Reboot. --}}
    <link rel="stylesheet" href="{{ asset('css/home/home.css') }}">
</head>
<body>
    @yield('content')

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"
            integrity="sha384-YvpcrYf0tY3lHB60NNkmXc5s9fDVZLESaAA55NDzOxhy9GkcIdslK1eN7N6jIeHz" crossorigin="anonymous" defer></script>
    <script src="{{ asset('js/home/home.js') }}" defer></script>
</body>
</html>
