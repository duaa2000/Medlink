{{--
    The clinic-staff navigation.

    One markup tree, three presentations (public/css/staff/staff.css): an
    off-canvas drawer below md, a 76px icon rail from md, and a 250px labelled
    column from xl. Bootstrap's own offcanvas classes stay on the element at
    every size; the stylesheet pins it open and cancels the transform from md
    up, so the same nodes serve all three without a JS breakpoint watcher.

    Active state comes from the route name, exactly as the patient portal's
    nav-links partial does.
--}}
@php
    $staff = auth('staff_web')->user();
    $current = request()->route()?->getName();

    $items = [
        ['route' => 'staff.dashboard', 'icon' => 'home', 'label' => 'الرئيسية'],
        ['route' => 'staff.schedule', 'icon' => 'calendar_month', 'label' => 'جدول المواعيد'],
        ['route' => 'staff.patients.add', 'icon' => 'person_add_alt_1', 'label' => 'إضافة مريض'],
        ['route' => 'staff.postpone', 'icon' => 'schedule_send', 'label' => 'تأجيل المواعيد'],
        ['route' => 'staff.settings', 'icon' => 'settings', 'label' => 'الإعدادات العامة'],
        ['route' => 'staff.schedule-templates', 'icon' => 'event_repeat', 'label' => 'الجدول الأسبوعي'],
    ];

    // Two initials from the clinic's display name, for the avatar bubble.
    $clinicName = $staff->clinic?->doctor?->full_name
        ? 'عيادة الطبيب '.$staff->clinic->doctor->full_name
        : 'العيادة';
    $initials = collect(explode(' ', trim($staff->full_name)))
        ->filter()
        ->take(2)
        ->map(fn (string $part) => mb_substr($part, 0, 1))
        ->implode('.');
@endphp

<nav class="ml-sidebar offcanvas offcanvas-end" tabindex="-1" id="mlStaffNav" aria-label="القائمة الرئيسية">
    <div class="offcanvas-header d-md-none">
        <span class="ml-brand-name">القائمة</span>
        <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="إغلاق"></button>
    </div>

    <a class="ml-brand" href="{{ route('staff.dashboard') }}">
        <img src="{{ asset('images/staff/medlink-logo.png') }}" alt="ميدلينك">
        <span class="ml-brand-text">
            <span class="ml-brand-name">ميدلينك</span>
            <span class="ml-brand-sub">مدير العيادة الذكي</span>
        </span>
    </a>

    {{--
        Tablet only (md–xl): the rail is icon-only by default, and this is its
        expand/collapse handle (js/staff/sidebar.js). Irrelevant below md,
        where the drawer already shows full labels, and at xl, which is
        always the labelled column.
    --}}
    <button type="button" class="ml-nav-item ml-sidebar-toggle d-none d-md-inline-flex d-xl-none"
            id="mlSidebarToggle" aria-expanded="false" aria-controls="mlStaffNav"
            aria-label="توسيع القائمة الجانبية">
        <span class="ml-ico" aria-hidden="true">chevron_left</span>
    </button>

    @foreach ($items as $item)
        <a class="ml-nav-item {{ $current === $item['route'] ? 'active' : '' }}"
           href="{{ route($item['route']) }}"
           @if ($current === $item['route']) aria-current="page" @endif
           title="{{ $item['label'] }}">
            <span class="ml-ico" aria-hidden="true">{{ $item['icon'] }}</span>
            <span class="ml-nav-label">{{ $item['label'] }}</span>
        </a>
    @endforeach

    <div class="ml-sidebar-foot">
        <span class="ml-avatar" aria-hidden="true">{{ $initials }}</span>
        <span class="ml-sidebar-id">
            <span class="ml-sidebar-clinic">{{ $clinicName }}</span>
            <span class="ml-sidebar-role">{{ $staff->role === 'doctor' ? 'الطبيب' : 'سكرتير الاستقبال' }}</span>
        </span>
        <form method="POST" action="{{ route('staff.logout') }}" class="d-flex">
            @csrf
            <button type="submit" class="ml-logout" title="تسجيل الخروج" aria-label="تسجيل الخروج">
                <span class="ml-ico" aria-hidden="true">logout</span>
            </button>
        </form>
    </div>
</nav>
