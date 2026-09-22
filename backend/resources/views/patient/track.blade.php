@extends('layouts.patient')

@section('title', 'تتبع دوري | ميدلينك')

@section('content')
<div class="container-lg py-5">
    <div id="ml-track-loading" class="text-center py-5">
        <div class="spinner-border text-teal" role="status"></div>
        <p class="text-muted mt-3">جارٍ البحث عن موعدك الحالي...</p>
    </div>
    <div id="ml-track-empty" class="ml-empty d-none">
        <i class="bi bi-calendar-x fs-1 d-block mb-2"></i>
        لا يوجد لديك موعد نشط حالياً.
        <div class="mt-3">
            <a href="{{ route('patient.dashboard') }}" class="btn ml-btn-primary px-4">ابحث عن طبيب</a>
        </div>
    </div>
</div>

@push('scripts')
<script>
MedLinkApi.visits().then((res) => {
    const items = (res.data && res.data.items) || [];
    if (items.length > 0) {
        window.location.replace('/patient/queue/' + items[0].id);
        return;
    }
    document.getElementById('ml-track-loading').classList.add('d-none');
    document.getElementById('ml-track-empty').classList.remove('d-none');
}).catch(() => {
    document.getElementById('ml-track-loading').classList.add('d-none');
    document.getElementById('ml-track-empty').classList.remove('d-none');
});
</script>
@endpush
@endsection
