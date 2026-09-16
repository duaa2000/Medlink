@extends('layouts.patient')

@section('title', 'الإشعارات | ميدلينك')

@section('content')
<div class="container-lg py-3 py-lg-4">
    <h1 class="h4 fw-bold mb-1">الإشعارات</h1>
    <p class="text-muted mb-4">كل الإشعارات التي أرسلناها لك حول مواعيدك.</p>

    <div id="ml-notifications-loading" class="text-center py-5">
        <div class="spinner-border text-teal" role="status"></div>
    </div>
    <div id="ml-notifications-list" class="d-flex flex-column gap-2"></div>
    <div id="ml-notifications-empty" class="ml-empty d-none">
        <i class="bi bi-bell-slash fs-1 d-block mb-2"></i>
        لا توجد إشعارات حتى الآن.
    </div>
</div>

<template id="ml-notification-row-tpl">
    <div class="ml-card p-3 d-flex align-items-center gap-3 ml-notification-row">
        <div class="ml-doctor-avatar" style="width:44px;height:44px;font-size:1.2rem">
            <i class="bi bi-bell"></i>
        </div>
        <div class="flex-grow-1">
            <div class="fw-bold ml-notification-label"></div>
            <div class="text-muted small ml-notification-time"></div>
        </div>
    </div>
</template>

@push('scripts')
<script src="{{ \App\Support\PatientAsset::url('js/patient/notifications.js') }}"></script>
@endpush
@endsection
