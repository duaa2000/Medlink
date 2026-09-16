/**
 * Notifications history (patient/api/notifications). No title/body text is
 * stored anywhere (NOTIFICATION_SYSTEM_PLAN.md §5.1 — the FCM payload is
 * data-only and never persisted), so each row shows the purpose label the
 * backend derives, plus when it was sent — nothing invented client-side.
 */
(function () {
  'use strict';

  const loading = document.getElementById('ml-notifications-loading');
  const list = document.getElementById('ml-notifications-list');
  const empty = document.getElementById('ml-notifications-empty');
  const tpl = document.getElementById('ml-notification-row-tpl');

  function fmtDateTime(iso) {
    if (!iso) return '';
    const d = new Date(iso);
    return d.toLocaleDateString('ar-SY', { day: 'numeric', month: 'long', year: 'numeric' })
      + ' · ' + d.toLocaleTimeString('ar-SY', { hour: '2-digit', minute: '2-digit', hour12: true });
  }

  MedLinkApi.notifications().then((res) => {
    loading.classList.add('d-none');
    const items = (res.data && res.data.items) || [];

    if (items.length === 0) {
      empty.classList.remove('d-none');
      return;
    }

    items.forEach((n) => {
      const node = tpl.content.cloneNode(true);
      node.querySelector('.ml-notification-label').textContent = n.label;
      node.querySelector('.ml-notification-time').textContent = fmtDateTime(n.sent_at || n.requested_at);
      list.appendChild(node);
    });
  }).catch(() => {
    loading.classList.add('d-none');
    empty.textContent = 'تعذّر تحميل الإشعارات.';
    empty.classList.remove('d-none');
  });
})();
