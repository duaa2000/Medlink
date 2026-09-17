{{--
    Notification history (design 1j).

    Read-only. `notifications` records that a notification of a given purpose
    was requested and what became of its delivery — no title, no body, and no
    read state (NOTIFICATION_SYSTEM_PLAN.md §5.1, §3.6). So the panel lists
    what exists and derives each label from `purpose` server-side; the design's
    unread badge, "غير مقروء" filter and "تحديد الكل كمقروء" have nothing to
    read or write and are not rendered.

    The bell's dot marks "arrived while this page has been open", held in the
    browser only — see js/staff/notifications-panel.js.
--}}
<div class="offcanvas offcanvas-end ml-notif-panel" tabindex="-1" id="mlNotifications"
     aria-labelledby="mlNotificationsTitle">
    <div class="offcanvas-header">
        <span class="ml-ico fs-4 text-teal" aria-hidden="true" style="color: var(--ml-teal-dark)">notifications</span>
        <h2 class="offcanvas-title fs-5 fw-bold flex-fill ms-2" id="mlNotificationsTitle">الإشعارات</h2>
        <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="إغلاق"></button>
    </div>

    <div class="offcanvas-body p-0" id="mlNotificationsBody" aria-live="polite">
        <div class="p-4 text-center ml-topbar-count">جارٍ التحميل…</div>
    </div>

    <div class="border-top px-3 py-2 text-center ml-topbar-count d-none d-xl-block">
        أغلق بـ <span class="ml-kbd">Esc</span>
    </div>
</div>
