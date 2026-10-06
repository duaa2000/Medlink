/**
 * Thin fetch wrapper for the session-authenticated staff/api/* endpoints
 * (routes/web/staff-api.php), which re-mount the same Api\V1\Staff
 * controllers the Flutter app calls over Sanctum. Every response here is the
 * same { success, message, errors, data } envelope documented in
 * docs/STAFF_API_DOCS.md §2.
 *
 * Nothing in this file decides a domain outcome. Queue order, queue numbers,
 * expected times, capacity and session state all arrive from the server and
 * are rendered as given — Scheduling Spec §4 forbids deriving any of them
 * client-side.
 */
window.MedLinkStaffApi = (function () {
  'use strict';

  const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || '';
  const root = document.body;

  const clinicId = Number(root.dataset.clinicId) || null;
  const timezone = root.dataset.clinicTimezone || undefined;

  function base(path) {
    return '/staff/api' + path;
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
      // Envelope shape: { success, message, data, errors: { code, details } }.
      // Branch on `code`, never on `message` — STAFF_API_DOCS.md §2.
      //
      // `details` carries everything an error wants to say beyond its code, and
      // ApiResponse::error always nests it one level down. Validation puts
      // { field: [messages] } there; the two confirmation exchanges put
      // { capacity: {...} } and { postponement: {...} }. Note that §7.7 and
      // §7.9 show those two at `errors.capacity` / `errors.postponement`; the
      // implementation nests them under `details`, and the API's own tests
      // assert the nested path.
      error.code = payload && payload.errors ? payload.errors.code : null;
      error.details = (payload && payload.errors && payload.errors.details) || null;
      error.fieldErrors = error.details;
      throw error;
    }

    return payload;
  }

  /**
   * One key per logical action, reused for that action's retries *and* for its
   * confirmation retry (STAFF_API_DOCS.md §7.7: only successful responses are
   * stored, so the 409 that asks for confirmation leaves no record and the
   * confirmed retry is not a payload conflict). A new logical action mints a
   * new key.
   */
  function newIdempotencyKey() {
    return (window.crypto && window.crypto.randomUUID)
      ? window.crypto.randomUUID()
      : 'idem-' + Date.now() + '-' + Math.random().toString(16).slice(2);
  }

  /**
   * A full ISO-8601 instant (expected_time, actual_started_at) in 12-hour
   * clinic-local time. Always the clinic's timezone, never the browser's, or
   * a receptionist working remotely reads the wrong hour.
   */
  function formatTime(iso) {
    if (!iso) return null;
    return new Date(iso).toLocaleTimeString('ar-SY', {
      hour: '2-digit', minute: '2-digit', hour12: true, timeZone: timezone,
    });
  }

  /**
   * A bare "HH:MM" wall-clock value (session start_time/end_time, template
   * hours — no date, no offset) in 12-hour Arabic form. Built without a Date
   * on purpose: these values carry no date to anchor a timezone conversion to,
   * so they are formatted as the clock reading they already are.
   */
  function formatClockTime(hhmm) {
    if (!hhmm) return null;
    const [h, m] = String(hhmm).split(':').map(Number);
    if (Number.isNaN(h) || Number.isNaN(m)) return hhmm;
    const period = h >= 12 ? 'م' : 'ص';
    const hour12 = (h % 12) || 12;
    return String(hour12).padStart(2, '0') + ':' + String(m).padStart(2, '0') + ' ' + period;
  }

  /** The clinic's own today, as YYYY-MM-DD. The browser's date may differ. */
  function clinicToday() {
    return new Date().toLocaleDateString('en-CA', { timeZone: timezone });
  }

  /**
   * A bare YYYY-MM-DD session date as a long Arabic date, or اليوم/غداً when it
   * lands on the clinic's own today/tomorrow. Parsed as local midnight, not
   * UTC — parsing a bare YYYY-MM-DD reads as UTC and shifts the day for a
   * browser west of it.
   */
  function formatSessionDate(dateOnly) {
    if (!dateOnly) return null;

    const today = clinicToday();
    const tomorrow = new Date(Date.now() + 86400000).toLocaleDateString('en-CA', { timeZone: timezone });

    if (dateOnly === today) return 'اليوم';
    if (dateOnly === tomorrow) return 'غداً';

    return new Date(dateOnly + 'T00:00:00').toLocaleDateString('ar-SY', {
      weekday: 'long', day: 'numeric', month: 'long',
    });
  }

  /** Weekday + day + month, always spelled out — the topbar's date line. */
  function formatLongDate(dateOnly) {
    if (!dateOnly) return null;
    return new Date(dateOnly + 'T00:00:00').toLocaleDateString('ar-SY', {
      weekday: 'long', day: 'numeric', month: 'long',
    });
  }

  /** Shift a YYYY-MM-DD by whole days without crossing a timezone. */
  function shiftDate(dateOnly, days) {
    const d = new Date(dateOnly + 'T00:00:00');
    d.setDate(d.getDate() + days);
    const pad = (n) => String(n).padStart(2, '0');
    return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
  }

  /** Minutes since midnight for an "HH:MM", for slot arithmetic. */
  function minutesOfDay(hhmm) {
    const [h, m] = String(hhmm).split(':').map(Number);
    return (Number.isNaN(h) || Number.isNaN(m)) ? null : h * 60 + m;
  }

  /** The inverse, for building a session's nominal slot times. */
  function clockFromMinutes(total) {
    const h = Math.floor(total / 60);
    const m = total % 60;
    return String(h).padStart(2, '0') + ':' + String(m).padStart(2, '0');
  }

  /**
   * Live updates for one clinic, per docs/STAFF_SSE_DOCS.md §4/§11: mint a
   * single-use ticket over the session cookie, open a native EventSource on
   * the canonical stream URL, and treat every event as a hint to refresh —
   * never as the final word. REST stays the source of truth.
   *
   * A ticket opens exactly one connection and the stream closes itself after
   * ~120s, so a drop is routine: reconnect with a *fresh* ticket rather than
   * letting EventSource retry the same consumed URL. Returns a cleanup
   * function.
   *
   * `onEvent` receives the parsed payload so a caller can narrow what it
   * re-fetches, but may ignore it entirely and just re-read.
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
        source = new EventSource('/api/v1/staff/events?ticket=' + encodeURIComponent(ticket));

        source.onmessage = (message) => {
          let payload = null;
          try {
            payload = JSON.parse(message.data);
          } catch (e) {
            payload = null;
          }
          // A heartbeat comment never reaches onmessage, so anything here is
          // a real event — but a malformed one is still just a refresh hint.
          onEvent(payload);
        };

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

  /*
   * One stream per page, shared by every subscriber.
   *
   * A page has at least two interested parties — the screen itself and the
   * notifications panel — and each ticket opens exactly one connection. Left
   * to themselves they would mint two tickets and hold two streams open per
   * tab, for identical events on the same clinic channel. So the stream is
   * opened lazily on the first subscriber and fanned out here.
   */
  let sharedStop = null;
  const handlers = new Set();

  function onLive(handler) {
    handlers.add(handler);

    if (!sharedStop) {
      sharedStop = subscribeLive((payload) => {
        handlers.forEach((fn) => {
          try {
            fn(payload);
          } catch (e) {
            // One bad subscriber must not silence the others.
          }
        });
      });
    }

    return function off() {
      handlers.delete(handler);
      if (handlers.size === 0 && sharedStop) {
        sharedStop();
        sharedStop = null;
      }
    };
  }

  /**
   * Collapses a burst of calls into one run, and never overlaps two.
   *
   * Events arrive in bursts — adding six walk-ins emits six `visit.changed`
   * plus a `session.queue_recalculated`, and the stream may deliver them in
   * one batch. Refreshing per event would fire a dozen requests for one
   * answer, which matters more than it looks: an open SSE stream already
   * occupies a php-fpm worker for its whole lifetime, so a burst of extra
   * requests competes with the streams for the same small pool.
   *
   * A trailing run is queued while one is in flight, so the last event in a
   * burst is always reflected — the refresh is never merely dropped.
   */
  function coalesce(run, waitMs) {
    let timer = null;
    let inFlight = false;
    let queued = false;

    function fire() {
      if (inFlight) {
        queued = true;
        return;
      }
      inFlight = true;
      Promise.resolve(run())
        .catch(() => {})
        .then(() => {
          inFlight = false;
          if (queued) {
            queued = false;
            fire();
          }
        });
    }

    return function schedule() {
      clearTimeout(timer);
      timer = setTimeout(fire, waitMs);
    };
  }

  /**
   * The standard live wiring for a screen: refresh now, refresh on any SSE
   * hint, refresh every 30s as a fallback for a dropped stream, and tear all
   * of it down on unload. Every screen here uses it, so the polling interval,
   * the coalescing and the teardown live in one place.
   *
   * 30s rather than the original 15s (lowered contention on the session row
   * lock every booking/cancel/status/postpone/lifecycle write also takes —
   * see SessionProvisioner::ensureSessionFor()): the SSE stream already
   * covers the "something changed, refresh sooner" case, so this interval is
   * only the fallback for a dropped connection or a missed event
   * (STAFF_SSE_DOCS.md §8, §13 — no delivery guarantee), not the primary
   * signal.
   */
  function live(refresh) {
    refresh();

    const schedule = coalesce(refresh, 400);
    const off = onLive(schedule);
    const poll = setInterval(schedule, 30000);

    const stop = () => {
      off();
      clearInterval(poll);
    };
    window.addEventListener('beforeunload', stop);
    return stop;
  }

  return {
    clinicId,
    timezone,

    get: (path) => request('GET', path),
    patch: (path, body) => request('PATCH', path, body),
    post: (path, body, idempotencyKey) =>
      request('POST', path, body, idempotencyKey ? { 'Idempotency-Key': idempotencyKey } : {}),
    del: (path) => request('DELETE', path),
    newIdempotencyKey,

    me: () => request('GET', '/me'),

    settings: () => request('GET', '/clinics/' + clinicId + '/settings'),
    updateSettings: (body) => request('PATCH', '/clinics/' + clinicId + '/settings', body),

    templates: () => request('GET', '/schedule-templates'),
    createTemplate: (body) => request('POST', '/schedule-templates', body),
    updateTemplate: (id, body) => request('PATCH', '/schedule-templates/' + id, body),
    deleteTemplate: (id) => request('DELETE', '/schedule-templates/' + id),

    sessionByDate: (date) => request('GET', '/sessions/by-date/' + date),
    session: (id) => request('GET', '/sessions/' + id),
    sessionVisits: (id, query) => request('GET', '/sessions/' + id + '/visits' + (query ? '?' + query : '')),
    startSession: (id, idempotencyKey) =>
      request('POST', '/sessions/' + id + '/start', {}, { 'Idempotency-Key': idempotencyKey }),
    // STAFF_API_DOCS.md §7.9a. A snapshot of the times a booking can take; the
    // booking (`slot_key` on addVisit) rechecks the chosen one under a lock.
    availableSlots: (sessionId) => request('GET', '/sessions/' + sessionId + '/available-slots'),
    addVisit: (sessionId, body, idempotencyKey) =>
      request('POST', '/sessions/' + sessionId + '/visits', body, { 'Idempotency-Key': idempotencyKey }),
    postpone: (sessionId, body, idempotencyKey) =>
      request('POST', '/sessions/' + sessionId + '/postpone', body, { 'Idempotency-Key': idempotencyKey }),

    updateVisitStatus: (id, status) => request('PATCH', '/visits/' + id + '/status', { status }),
    // STAFF_API_DOCS.md §8.1a. Each confirmation is sent only once the
    // employee has seen what it will do — the server answers 409 until then.
    examineNow: (id, confirmations) => {
      const body = {};
      if (confirmations && confirmations.confirmEndCurrent) body.confirm_end_current = true;
      if (confirmations && confirmations.confirmSessionActivation) body.confirm_session_activation = true;
      return request('POST', '/visits/' + id + '/examine-now', body);
    },
    // STAFF_API_DOCS.md §8.2. The reason is optional: it is left out of the
    // body when the employee wrote none, never sent as an empty string.
    cancelVisit: (id, reason) =>
      request('POST', '/visits/' + id + '/cancel', reason ? { cancellation_reason: reason } : {}),
    // STAFF_API_DOCS.md §8.3. `body` carries `phone`, optional
    // `attendee_name`, and `confirm_relink` once the two-step exchange is
    // confirmed — no idempotency key, this corrects existing state rather
    // than creating anything.
    correctIdentity: (id, body) => request('POST', '/visits/' + id + '/correct-identity', body),

    notifications: (query) => request('GET', '/notifications' + (query ? '?' + query : '')),

    formatTime,
    formatClockTime,
    formatSessionDate,
    formatLongDate,
    clinicToday,
    shiftDate,
    minutesOfDay,
    clockFromMinutes,
    subscribeLive,
    onLive,
    live,
    coalesce,
  };
})();
