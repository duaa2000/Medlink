{{--
    Layout for the clinic-staff (secretary) Blade dashboard — session/cookie
    auth, guard staff_web.

    Deliberately separate from the Filament admin and the patient portal, and
    following the same pattern as layouts/patient.blade.php: Bootstrap 5.3.3
    RTL from a CDN, never through @vite. Neither stylesheet is ever present on
    the same page as the Tailwind/Filament pipeline.

    The shell (sidebar, topbar, notifications panel) renders only when
    authenticated, so the login screen can use this same layout and still be a
    full-bleed page.
--}}
<!DOCTYPE html>
<html dir="rtl" lang="ar">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    <title>@yield('title', 'ميدلينك | لوحة العيادة')</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@300;400;500;700;800;900&display=swap" rel="stylesheet">
    {{-- The handoff names every icon from this set (person_add_alt_1, schedule_send, campaign, …). --}}
    <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Rounded:opsz,wght,FILL,GRAD@24,400,0,0&display=swap" rel="stylesheet">

    {{-- Bootstrap RTL, to match the page's dir="rtl". --}}
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.rtl.min.css"
          integrity="sha384-dpuaG1suU0eT09tx5plTaGMLBsfDLzUCCUXOY2j/LSvXYuG6Bqs43ALlhIqAJVRb" crossorigin="anonymous">

    {{-- Loaded last so the design's own type and colours win over Bootstrap Reboot. --}}
    <link rel="stylesheet" href="{{ \App\Support\StaticAsset::url('css/staff/staff.css') }}">
    @stack('styles')
</head>
{{--
    The clinic id and timezone seed js/staff/api.js: the id addresses the
    settings endpoint, and the timezone is what every time on screen is
    formatted in. A receptionist working from a different zone must still read
    the clinic's own clock (STAFF_API_DOCS.md §7.1).
--}}
<body class="ml-staff @yield('body-class')"
      @auth('staff_web')
          data-clinic-id="{{ auth('staff_web')->user()->clinic_id }}"
          data-clinic-timezone="{{ auth('staff_web')->user()->clinic?->timezone }}"
      @endauth>

@auth('staff_web')
    <div class="ml-shell">
        @include('staff.partials.sidebar')

        <div class="ml-main">
            @include('staff.partials.topbar')

            <main class="ml-content">
                @yield('content')
            </main>

            @include('staff.partials.shortcuts')
        </div>
    </div>

    @include('staff.partials.notifications-panel')
@else
    @yield('content')
@endauth

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"
        integrity="sha384-YvpcrYf0tY3lHB60NNkmXc5s9fDVZLESaAA55NDzOxhy9GkcIdslK1eN7N6jIeHz" crossorigin="anonymous"></script>
@auth('staff_web')
    <script src="{{ \App\Support\StaticAsset::url('js/staff/api.js') }}"></script>
    <script src="{{ \App\Support\StaticAsset::url('js/staff/ui.js') }}"></script>
    <script src="{{ \App\Support\StaticAsset::url('js/staff/notifications-panel.js') }}"></script>
    <script src="{{ \App\Support\StaticAsset::url('js/staff/sidebar.js') }}"></script>
@endauth
@stack('scripts')
</body>
</html>
