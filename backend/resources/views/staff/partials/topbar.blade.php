{{--
    The page header.

    Below md it is the design's navy "crown"; from md it is the white bar
    (public/css/staff/staff.css decides, so there is one element rather than
    two kept in sync).

    Every value in it is filled by the page's own script from the session
    payload — the date line, the appointment count, the live-session chip. The
    chip is driven by `is_started`, never by the clock: `is_started` is the
    only signal that examinations have begun (STAFF_API_DOCS.md §7.8).
--}}
<header class="ml-topbar">
    <button class="ml-crown-btn d-md-none" type="button"
            data-bs-toggle="offcanvas" data-bs-target="#mlStaffNav"
            aria-controls="mlStaffNav" aria-label="القائمة">
        <span class="ml-ico fs-4" aria-hidden="true">menu</span>
    </button>

    <h1 class="ml-page-title">@yield('heading', 'الرئيسية')</h1>

    <span class="ml-state-chip d-none d-md-inline-flex" id="mlSessionChip" hidden>
        <span class="ml-live-dot" aria-hidden="true"></span>
        <span id="mlSessionChipText">جلسة استقبال جارية</span>
    </span>

    @hasSection('topbar-search')
        @yield('topbar-search')
    @endif

    <div class="ml-topbar-meta ms-auto d-none d-sm-flex">
        <span class="ml-topbar-date" id="mlTopbarDate">—</span>
        <span class="ml-topbar-count" id="mlTopbarCount"></span>
    </div>

    <button class="ml-bell ms-auto ms-sm-0" type="button"
            data-bs-toggle="offcanvas" data-bs-target="#mlNotifications"
            aria-controls="mlNotifications" aria-label="الإشعارات">
        <span class="ml-ico" aria-hidden="true">notifications</span>
        <span class="ml-bell-dot" id="mlBellDot" hidden></span>
    </button>
</header>
