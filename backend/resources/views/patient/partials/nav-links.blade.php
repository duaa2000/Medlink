@php
    $current = request()->route()?->getName();
@endphp
<ul class="navbar-nav ml-nav gap-1 mb-3 mb-lg-0">
    <li class="nav-item">
        <a class="nav-link ml-nav-link {{ $current === 'patient.dashboard' ? 'active' : '' }}" href="{{ route('patient.dashboard') }}">
            الرئيسية
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link ml-nav-link {{ $current === 'patient.notifications' ? 'active' : '' }}" href="{{ route('patient.notifications') }}">
            <i class="bi bi-bell"></i> الإشعارات
        </a>
    </li>
</ul>
<div class="d-lg-none">
    @include('patient.partials.account-chip')
</div>
