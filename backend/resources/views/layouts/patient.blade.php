{{--
    Layout for the patient Blade dashboard (session/cookie auth, guard
    patient_web).

    Deliberately separate from the staff and admin views, and following the
    exact same pattern as layouts/home.blade.php: Bootstrap 5.3.3 RTL loaded
    from a CDN, never through @vite. Neither stylesheet is ever present on
    the same page as the Tailwind/Filament pipeline.
--}}
<!DOCTYPE html>
<html dir="rtl" lang="ar">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    <title>@yield('title', 'ميدلينك | لوحة المريض')</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@300;400;500;700;800;900&display=swap" rel="stylesheet">

    {{-- Bootstrap RTL, to match the page's dir="rtl". --}}
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.rtl.min.css"
          integrity="sha384-dpuaG1suU0eT09tx5plTaGMLBsfDLzUCCUXOY2j/LSvXYuG6Bqs43ALlhIqAJVRb" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css"
          integrity="sha384-XGjxtQfXaH2tnPFa9x+ruJTuLE3Aa6LhHSWRr1XeTyhezb4abCG4ccI5AkVDxqC+" crossorigin="anonymous">

    {{-- Loaded last so the design's own type and colours win over Bootstrap Reboot. --}}
    <link rel="stylesheet" href="{{ \App\Support\StaticAsset::url('css/patient/patient.css') }}">
    @stack('styles')
</head>
<body class="ml-patient">
    @auth('patient_web')
        <nav class="navbar navbar-expand-lg ml-navbar sticky-top">
            <div class="container-fluid px-3 px-lg-4">
                <a class="navbar-brand d-flex align-items-center gap-2" href="{{ route('patient.dashboard') }}">
                    <img src="{{ asset('images/home/medlink-logo.png') }}" alt="MedLink" height="30">
                </a>

                {{--
                    Deliberately outside the offcanvas/collapse below, so it
                    never gets swept into the hamburger menu on small screens
                    — it must stay reachable in one tap at every breakpoint.
                --}}
                <a id="mlNavSearchDoctors" class="btn ml-btn-primary btn-sm d-flex align-items-center gap-1 ms-2 ms-lg-3"
                   href="{{ route('patient.dashboard') }}#ml-doctors-section">
                    <i class="bi bi-search"></i>
                    <span>البحث عن طبيب</span>
                </a>

                <button class="navbar-toggler" type="button" data-bs-toggle="offcanvas" data-bs-target="#mlNav" aria-controls="mlNav" aria-label="القائمة">
                    <span class="navbar-toggler-icon"></span>
                </button>

                <div class="offcanvas offcanvas-end d-lg-none" tabindex="-1" id="mlNav">
                    <div class="offcanvas-header">
                        <h5 class="offcanvas-title">القائمة</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="offcanvas"></button>
                    </div>
                    <div class="offcanvas-body">
                        @include('patient.partials.nav-links')
                    </div>
                </div>

                <div class="collapse navbar-collapse d-none d-lg-flex">
                    @include('patient.partials.nav-links')
                </div>

                <div class="d-none d-lg-flex align-items-center gap-2 ms-auto">
                    @include('patient.partials.account-chip')
                </div>
            </div>
        </nav>
    @endauth

    <main class="ml-main">
        @yield('content')
    </main>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"
            integrity="sha384-YvpcrYf0tY3lHB60NNkmXc5s9fDVZLESaAA55NDzOxhy9GkcIdslK1eN7N6jIeHz" crossorigin="anonymous"></script>
    <script src="{{ \App\Support\StaticAsset::url('js/patient/api.js') }}"></script>
    @auth('patient_web')
        <script src="{{ \App\Support\StaticAsset::url('js/patient/notifications-toast.js') }}"></script>
        <script src="{{ \App\Support\StaticAsset::url('js/patient/nav-search.js') }}"></script>
        <script src="{{ \App\Support\StaticAsset::url('js/patient/dialog.js') }}"></script>
        <script src="{{ \App\Support\StaticAsset::url('js/patient/cancel-visit.js') }}"></script>
        <script src="{{ \App\Support\StaticAsset::url('js/patient/account-chip.js') }}"></script>
    @endauth
    @stack('scripts')
</body>
</html>
