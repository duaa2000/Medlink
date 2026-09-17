/**
 * The notifications panel (design 1j), loaded on every authenticated page.
 *
 * `notifications` stores that a notification of a given purpose was requested
 * and what became of its delivery — no title, no body, and no read state
 * (NOTIFICATION_SYSTEM_PLAN.md §3.6, §5.1). So this lists what exists, with
 * each label derived server-side from `purpose`, and offers no unread filter
 * and no "mark all read": there is nothing to mark.
 *
 * The bell's dot is the one "new" signal that can be produced honestly. It
 * means "something arrived while this page has been open", seeded from the
 * first read so a page load never re-announces history, and held nowhere but
 * this tab. It is not an unread count.
 */
(function () {
  'use strict';

  const Api = window.MedLinkStaffApi;
  const Ui = window.MedLinkStaffUi;

  const panel = document.getElementById('mlNotifications');
  const body = document.getElementById('mlNotificationsBody');
  const dot = document.getElementById('mlBellDot');

  if (!panel || !body) return;

  /**
   * A glyph per purpose. Purely presentational: the four staff purposes are
   * the only ones that can reach a staff member's own history.
   */
  const ICONS = {
    staff_patient_cancelled: 'event_busy',
    staff_consultation_open: 'timer',
    staff_session_not_started: 'play_circle',
    staff_capacity_reached: 'groups',
  };

  let latestSeenId = null;
  let seeded = false;
  let loading = false;

  function render(items) {
    body.textContent = '';

    if (!items.length) {
      body.appendChild(Ui.emptyState('notifications_off', 'لا إشعارات بعد',
        'ستظهر هنا تنبيهات العيادة: إلغاء مريض لموعده، معاينة لم تُغلق، تأخر بدء الاستقبال، واكتمال السعة.'));
      return;
    }

    items.forEach((item) => {
      const row = Ui.el('div', 'ml-notif-row');

      const iconWrap = Ui.el('span', 'ml-notif-icon');
      iconWrap.appendChild(Ui.icon(ICONS[item.purpose] || 'notifications'));
      row.appendChild(iconWrap);

      const text = Ui.el('div', 'flex-fill min-w-0');
      text.appendChild(Ui.el('p', 'ml-notif-text', item.label));

      // `sent_at` is when it actually went out; `requested_at` is when the
      // dispatcher recorded it. A pending or failed row has no sent_at, so
      // requested_at is the honest timestamp to show.
      const when = item.sent_at || item.requested_at;
      const meta = Ui.el('span', 'ml-notif-time', when ? formatWhen(when) : '');
      text.appendChild(meta);

      if (item.status === 'failed') {
        text.appendChild(Ui.el('span', 'ml-notif-time d-block', 'تعذّر الإرسال إلى الجهاز'));
      }

      row.appendChild(text);
      body.appendChild(row);
    });
  }

  function formatWhen(iso) {
    const then = new Date(iso);
    const minutes = Math.round((Date.now() - then.getTime()) / 60000);

    if (minutes < 1) return 'الآن';
    if (minutes < 60) return 'قبل ' + minutes + ' دقيقة';
    if (minutes < 60 * 24) return 'قبل ' + Math.round(minutes / 60) + ' ساعة';

    return then.toLocaleString('ar-SY', {
      day: 'numeric', month: 'long', hour: '2-digit', minute: '2-digit',
      hour12: true, timeZone: Api.timezone,
    });
  }

  function refresh(openPanel) {
    if (loading) return Promise.resolve();
    loading = true;

    return Api.notifications('per_page=30')
      .then((res) => {
        const items = (res.data && res.data.items) || [];
        const newest = items.length ? items[0].id : null;

        if (!seeded) {
          // Baseline: whatever already existed is not "new".
          latestSeenId = newest;
          seeded = true;
        } else if (newest !== null && newest !== latestSeenId) {
          latestSeenId = newest;
          if (!panel.classList.contains('show')) dot.hidden = false;
        }

        if (openPanel || panel.classList.contains('show')) render(items);
      })
      .catch(() => {
        // A missed refresh is caught by the next SSE hint or the next open.
        if (openPanel) {
          body.textContent = '';
          body.appendChild(Ui.emptyState('cloud_off', 'تعذّر تحميل الإشعارات', 'أعد المحاولة بعد قليل.'));
        }
      })
      .then(() => {
        loading = false;
      });
  }

  panel.addEventListener('show.bs.offcanvas', () => {
    dot.hidden = true;
    refresh(true);
  });

  // No notification listener publishes to the staff SSE channel yet
  // (NOTIFICATION_SYSTEM_PLAN.md §5.2 describes it; the wiring does not
  // exist), so any event is taken as a cue to re-read rather than a
  // notification-specific one.
  refresh(false);
  Api.onLive(() => refresh(false));
})();
