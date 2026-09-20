/**
 * Thin fetch wrapper for the session-authenticated patient/api/* endpoints
 * (routes/web/patient-api.php), which re-mount the same Api\V1\Patient
 * controllers the Flutter app calls over Sanctum. Every response here is the
 * same { success, message, errors, data } envelope documented in
 * docs/PATIENT_API_DOCS.md.
 */
window.MedLinkApi = (function () {
  'use strict';

  const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || '';

  function base(path) {
    return '/patient/api' + path;
  }

  async function request(method, path, body, extraHeaders) {
    const headers = Object.assign(
      {
        Accept: 'application/json',
        'X-CSRF-TOKEN': csrfToken,
        'X-Requested-With': 'XMLHttpRequest',
      },
      extraHeaders || {}
    );

    const init = { method, headers, credentials: 'same-origin' };

    if (body !== undefined) {
      headers['Content-Type'] = 'application/json';
      init.body = JSON.stringify(body);
    }

    const response = await fetch(base(path), init);
    let payload = null;
    try {
      payload = await response.json();
    } catch (e) {
      payload = null;
    }

    if (!response.ok) {
      const error = new Error((payload && payload.message) || 'حدث خطأ غير متوقع.');
      error.status = response.status;
      error.payload = payload;
      // envelope shape: { success, message, data, errors: { code, details } }
      error.code = payload && payload.errors ? payload.errors.code : null;
      error.fieldErrors = (payload && payload.errors && payload.errors.details) || null;
      throw error;
    }

    return payload;
  }

  /** Reused for the same submit's retry, discarded on a new logical booking attempt. */
  function newIdempotencyKey() {
    return (window.crypto && window.crypto.randomUUID)
      ? window.crypto.randomUUID()
      : 'idem-' + Date.now() + '-' + Math.random().toString(16).slice(2);
  }

  /**
   * A full ISO-8601 instant (e.g. expected_time) in 12-hour Arabic format.
   * PATIENT_API_DOCS.md §8: always in the clinic's timezone, never the
   * device's, or a patient in a different zone sees the wrong hour.
   */
  function formatTime(iso, timezone) {
    if (!iso) return null;
    return new Date(iso).toLocaleTimeString('ar-SY', {
      hour: '2-digit', minute: '2-digit', hour12: true, timeZone: timezone || undefined,
    });
  }

  /**
   * A bare "HH:MM" wall-clock value (working_hours, session start/end —
   * no date, no offset) in 12-hour Arabic format. Built without a Date/
   * timezone conversion on purpose: these values carry no date to anchor a
   * timezone conversion to, so they are formatted as the clock reading they
   * already are.
   */
  function formatClockTime(hhmm) {
    if (!hhmm) return null;
    const [h, m] = hhmm.split(':').map(Number);
    if (Number.isNaN(h) || Number.isNaN(m)) return hhmm;
    const period = h >= 12 ? 'م' : 'ص';
    const hour12 = ((h % 12) || 12);
    const ar = (n) => String(n).replace(/[0-9]/g, (d) => '٠١٢٣٤٥٦٧٨٩'[+d]);
    return ar(String(hour12)) + ':' + ar(String(m).padStart(2, '0')) + ' ' + period;
  }

  /**
   * A bare YYYY-MM-DD session date (no time, no offset — PATIENT_API_DOCS.md
   * §8) as a long Arabic date, or "اليوم"/"غداً" when it lands on the
   * clinic's own today/tomorrow. Parsed as local midnight, not UTC, or a
   * timezone west of UTC reads back the previous calendar day.
   */
  function formatSessionDate(dateOnly, timezone) {
    if (!dateOnly) return null;

    const todayStr = new Date().toLocaleDateString('en-CA', { timeZone: timezone || undefined });
    const tomorrowStr = new Date(Date.now() + 86400000).toLocaleDateString('en-CA', { timeZone: timezone || undefined });

    if (dateOnly === todayStr) return 'اليوم';
    if (dateOnly === tomorrowStr) return 'غداً';

    return new Date(dateOnly + 'T00:00:00').toLocaleDateString('ar-SY', {
      weekday: 'long', day: 'numeric', month: 'long',
    });
  }

  /**
   * Presentation-only "د." title prefix for a doctor's name, mirroring
   * App\Support\DoctorDisplay::name() used by server-rendered Blade views.
   * Never sent back to the API — the underlying full_name is never mutated.
   */
  function formatDoctorName(fullName) {
    if (!fullName) return fullName;
    const trimmed = fullName.trim();
    if (/^(د\.|دكتور|طبيب|dr\.?|prof\.?)\s*/iu.test(trimmed)) return trimmed;
    return 'د. ' + trimmed;
  }

  /**
   * Live updates for one patient, per docs/PATIENT_SSE_DOCS.md §11: mint a
   * single-use ticket, open a native EventSource, and treat every event as a
   * hint to refresh — never as the final word. Reconnects with a fresh
   * ticket on any drop, since a ticket is single-use and the stream itself
   * has a ~120s lifetime. Returns a cleanup function.
   */
  function subscribeLive(onEvent) {
    let source = null;
    let reconnectTimer = null;
    let stopped = false;

    function connect() {
      if (stopped) return;
      request('POST', '/events/ticket').then((res) => {
        if (stopped) return;
        const ticket = res.data.ticket;
        source = new EventSource('/api/v1/patient/events?ticket=' + encodeURIComponent(ticket));

        source.onmessage = () => onEvent();

        source.onerror = () => {
          source.close();
          clearTimeout(reconnectTimer);
          if (!stopped) reconnectTimer = setTimeout(connect, 3000);
        };
      }).catch(() => {
        clearTimeout(reconnectTimer);
        if (!stopped) reconnectTimer = setTimeout(connect, 5000);
      });
    }

    connect();

    return function stop() {
      stopped = true;
      if (source) source.close();
      clearTimeout(reconnectTimer);
    };
  }

  return {
    get: (path) => request('GET', path),
    patch: (path, body) => request('PATCH', path, body),
    post: (path, body, idempotencyKey) =>
      request('POST', path, body, idempotencyKey ? { 'Idempotency-Key': idempotencyKey } : {}),
    newIdempotencyKey,

    doctors: (query) => request('GET', '/doctors' + (query ? '?' + query : '')),
    doctor: (id) => request('GET', '/doctors/' + id),
    governorates: () => request('GET', '/governorates'),
    specializations: () => request('GET', '/specializations'),

    me: () => request('GET', '/me'),
    updateMe: (body) => request('PATCH', '/me', body),

    availability: (clinicId) => request('GET', '/clinics/' + clinicId + '/availability'),
    availabilityForDate: (clinicId, date) => request('GET', '/clinics/' + clinicId + '/availability/' + date),

    visits: (query) => request('GET', '/visits' + (query ? '?' + query : '')),
    visit: (id) => request('GET', '/visits/' + id),
    cancelVisit: (id, reason) => request('POST', '/visits/' + id + '/cancel', { reason: reason || null }),
    createVisit: (sessionVisitId, attendeeName, idempotencyKey) =>
      request('POST', '/visits', {
        session_visit_id: sessionVisitId,
        attendee_name: attendeeName || null,
      }, { 'Idempotency-Key': idempotencyKey }),

    mintEventTicket: () => request('POST', '/events/ticket'),
    notifications: (query) => request('GET', '/notifications' + (query ? '?' + query : '')),

    formatTime,
    formatClockTime,
    formatSessionDate,
    formatDoctorName,
    subscribeLive,
  };
})();
