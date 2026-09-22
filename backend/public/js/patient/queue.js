/**
 * Live queue screen (design 1f).
 *
 * Renders session_state (doctor_started/delay_minutes/message) plus the
 * per-visit `status` field on the same response (PATIENT_API_DOCS.md §7.6),
 * which does report whether this particular visit is currently being
 * examined or has reached a terminal state — Scheduling Spec §4 only
 * forbids deriving/guessing that state client-side, not rendering the value
 * the API already sends.
 *
 * Live updates via MedLinkApi.subscribeLive (docs/PATIENT_SSE_DOCS.md §11):
 * every event is a hint to re-fetch, never the final word.
 */
(function () {
  'use strict';

  const visitId = document.querySelector('[data-visit-id]').dataset.visitId;
  let stopLive = null;
  let pollTimer = null;

  function stamp() {
    return 'آخر تحديث ' + new Date().toLocaleTimeString('ar-SY', { hour: '2-digit', minute: '2-digit', hour12: true });
  }

  function renderSteps(sessionState, visitStatus) {
    const container = document.getElementById('ml-track-steps');
    container.innerHTML = '';

    const started = !!(sessionState && sessionState.doctor_started);

    container.appendChild(step(
      'بدأ الطبيب باستقبال المرضى',
      started ? 'تم' : 'لم يبدأ بعد',
      started ? 'is-done' : 'is-pending'
    ));

    container.appendChild(step(
      started ? 'الجلسة جارية الآن' : 'بانتظار بدء الجلسة',
      (sessionState && sessionState.message) || '',
      'is-current'
    ));

    if (visitStatus === 'in_progress') {
      container.appendChild(step(
        'أنت الآن مع الطبيب',
        'تم استدعاؤك وجاري الكشف عليك حالياً',
        'is-done'
      ));
    }
  }

  function stopUpdates() {
    if (stopLive) { stopLive(); stopLive = null; }
    if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }
  }

  const TERMINAL_COPY = {
    completed: { icon: 'bi-check-circle', text: 'اكتمل موعدك. نتمنى لك دوام الصحة.' },
    cancelled: { icon: 'bi-x-circle', text: 'تم إلغاء هذا الموعد.' },
    no_show: { icon: 'bi-calendar-x', text: 'تم تسجيل هذا الموعد كغياب.' },
  };

  function renderTerminal(status) {
    const copy = TERMINAL_COPY[status];
    const container = document.getElementById('ml-track-steps');
    container.innerHTML = '';

    const wrap = document.createElement('div');
    wrap.className = 'ml-empty';
    wrap.appendChild((() => {
      const icon = document.createElement('i');
      icon.className = 'bi ' + copy.icon + ' fs-1 d-block mb-2';
      return icon;
    })());
    wrap.appendChild(document.createTextNode(copy.text));

    const link = document.createElement('div');
    link.className = 'mt-3';
    const a = document.createElement('a');
    a.href = document.getElementById('ml-dashboard-link').getAttribute('href');
    a.className = 'btn ml-btn-primary px-4';
    a.textContent = 'العودة إلى الرئيسية';
    link.appendChild(a);
    wrap.appendChild(link);

    container.appendChild(wrap);
  }

  function step(title, sub, cls) {
    const wrap = document.createElement('div');
    wrap.className = 'ml-track-step';
    const dot = document.createElement('div');
    dot.className = 'ml-track-dot ' + cls;
    dot.innerHTML = cls === 'is-done' ? '<i class="bi bi-check"></i>' : '';
    const text = document.createElement('div');
    const t = document.createElement('div');
    t.className = 'fw-bold small';
    t.textContent = title;
    const s = document.createElement('div');
    s.className = 'text-muted small';
    s.textContent = sub;
    text.appendChild(t);
    text.appendChild(s);
    wrap.appendChild(dot);
    wrap.appendChild(text);
    return wrap;
  }

  function render(visit) {
    if (TERMINAL_COPY[visit.status]) {
      stopUpdates();
      document.getElementById('ml-live-stamp').textContent = stamp();
      renderTerminal(visit.status);
      return;
    }

    document.getElementById('ml-queue-sub').textContent =
      (MedLinkApi.formatDoctorName(visit.clinic?.doctor?.full_name) || '') + ' · ' + (visit.clinic?.address?.text || '');
    document.getElementById('ml-queue-date').textContent =
      MedLinkApi.formatSessionDate(visit.session?.session_date, visit.clinic?.timezone) || '';
    document.getElementById('ml-live-number').textContent =
      (visit.queue_number !== null && visit.queue_number !== undefined) ? visit.queue_number : '—';
    document.getElementById('ml-live-expected').textContent =
      MedLinkApi.formatTime(visit.expected_time, visit.clinic?.timezone) || '—';
    document.getElementById('ml-live-session-msg').textContent =
      (visit.session_state && visit.session_state.message) || '';
    document.getElementById('ml-live-stamp').textContent = stamp();
    renderSteps(visit.session_state, visit.status);
  }

  function refresh() {
    MedLinkApi.visit(visitId).then((res) => render(res.data)).catch(() => {});
  }

  refresh();
  stopLive = MedLinkApi.subscribeLive(refresh);

  // Fallback poll in case a live event is ever missed — matches the design's
  // own "يتم تحديث الصفحة تلقائياً كل ١٥ ثانية" copy. Cleared by stopUpdates()
  // once the visit reaches a terminal status, so a finished visit stops
  // refreshing itself.
  pollTimer = setInterval(refresh, 15000);

  window.addEventListener('beforeunload', () => {
    stopUpdates();
  });
})();
