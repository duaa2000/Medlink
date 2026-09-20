/**
 * Live queue screen (design 1f).
 *
 * Renders only what the API actually reports — queue_number, expected_time,
 * session_state (doctor_started/delay_minutes/message). There is no
 * "currently being examined" field in the Patient API (a documented gap —
 * see the implementation plan), so this screen does not attempt to guess or
 * derive one; Scheduling Spec §4 forbids computing queue/order state
 * client-side.
 *
 * Live updates via MedLinkApi.subscribeLive (docs/PATIENT_SSE_DOCS.md §11):
 * every event is a hint to re-fetch, never the final word.
 */
(function () {
  'use strict';

  const visitId = document.querySelector('[data-visit-id]').dataset.visitId;
  let stopLive = null;

  function stamp() {
    return 'آخر تحديث ' + new Date().toLocaleTimeString('ar-SY', { hour: '2-digit', minute: '2-digit', hour12: true });
  }

  function renderSteps(sessionState) {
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
    renderSteps(visit.session_state);
  }

  function refresh() {
    MedLinkApi.visit(visitId).then((res) => render(res.data)).catch(() => {});
  }

  refresh();
  stopLive = MedLinkApi.subscribeLive(refresh);

  // Fallback poll in case a live event is ever missed — matches the design's
  // own "يتم تحديث الصفحة تلقائياً كل ١٥ ثانية" copy.
  setInterval(refresh, 15000);

  window.addEventListener('beforeunload', () => {
    if (stopLive) stopLive();
  });
})();
