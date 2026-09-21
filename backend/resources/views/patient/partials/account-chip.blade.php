@php $patient = auth('patient_web')->user(); @endphp
<div class="d-flex align-items-center gap-2">
    <a href="{{ route('patient.profile') }}" class="ml-account-chip text-decoration-none d-flex align-items-center gap-2">
        <span class="ml-avatar">{{ mb_substr($patient->full_name ?? 'م', 0, 1) }}</span>
        <span class="ml-account-name">{{ $patient->full_name }}</span>
    </a>
    {{-- A class, not an id: this partial is included more than once per page
         (desktop nav + mobile offcanvas), and an id must stay unique. --}}
    <form method="POST" action="{{ route('patient.logout') }}" class="d-inline ml-logout-form">
        @csrf
        <button type="submit" class="btn btn-sm ml-logout-btn" title="تسجيل الخروج">
            <i class="bi bi-box-arrow-right"></i>
        </button>
    </form>
</div>
