/**
 * Booking-confirmed screen (design 1e). Renders exactly what the visit
 * response carries — no client-side guess for queue_number or expected_time
 * (PATIENT_API_DOCS.md §7.5/§7.8: never compute either locally). Stays live
 * via MedLinkApi.subscribeLive so a delay that lands while the patient is
 * still on this screen updates the shown expected time immediately.
 */
(function () {
  'use strict';

  const visitId = document.querySelector('[data-visit-id]').dataset.visitId;
  let stopLive = null;
  let loaded = false;

  function fmtDate(dateOnly) {
    if (!dateOnly) return '—';
    // dateOnly is a bare YYYY-MM-DD (PATIENT_API_DOCS.md §8: dates carry no
    // time or offset) — parsing it directly would read as UTC midnight and
    // can display the wrong calendar day once converted to the local zone.
    return new Date(dateOnly + 'T00:00:00').toLocaleDateString('ar-SY', {
      weekday: 'long', day: 'numeric', month: 'long',
    });
  }

  function row(label, value) {
    const wrap = document.createElement('div');
    wrap.className = 'd-flex justify-content-between align-items-center py-2 border-bottom';
    const dt = document.createElement('span');
    dt.className = 'text-muted small';
    dt.textContent = label;
    const dd = document.createElement('span');
    dd.className = 'fw-bold';
    dd.textContent = value;
    wrap.appendChild(dt);
    wrap.appendChild(dd);
    return wrap;
  }

  function render(visit) {
    if (!loaded) {
      document.getElementById('ml-confirmed-loading').classList.add('d-none');
      document.getElementById('ml-confirmed-body').classList.remove('d-none');
      document.getElementById('ml-confirmed-sub').textContent =
        (MedLinkApi.formatDoctorName(visit.clinic?.doctor?.full_name) || '') + ' · ' + fmtDate(visit.session?.session_date);

      const list = document.getElementById('ml-detail-list');
      list.innerHTML = '';
      list.appendChild(row('المريض', visit.attendee_name || 'أنت'));
      list.appendChild(row('التاريخ', fmtDate(visit.session?.session_date)));
      list.appendChild(row('دوام العيادة',
        (MedLinkApi.formatClockTime(visit.session?.start_time) || '')
        + ' - ' + (MedLinkApi.formatClockTime(visit.session?.end_time) || '')));

      if (visit.status === 'booked') {
        document.getElementById('ml-cancel-btn').addEventListener('click', () => {
          MedLinkCancelVisit.promptAndCancelVisit(visit.id).then((cancelled) => {
            if (!cancelled) return;
            window.location.href = '/patient/dashboard';
          }).catch((e) => alert(e.message));
        });
      } else {
        document.getElementById('ml-cancel-btn').classList.add('d-none');
      }

      loaded = true;
    }

    // "Your number will be set when you are called" is true only of an
    // appointment still waiting (booked, or late). A visit with no number for
    // any other reason (in the room after being examined out of turn, or
    // finished) must not be told a number is still to come.
    const waiting = visit.status === 'booked' || visit.status === 'late';

    if (visit.queue_number !== null && visit.queue_number !== undefined) {
      document.getElementById('ml-number-block').classList.remove('d-none');
      document.getElementById('ml-waiting-block').classList.add('d-none');
      document.getElementById('ml-queue-number').textContent = visit.queue_number;
    } else {
      document.getElementById('ml-number-block').classList.add('d-none');
      document.getElementById('ml-waiting-block').classList.toggle('d-none', !waiting);
    }

    document.getElementById('ml-expected-time').textContent =
      MedLinkApi.formatTime(visit.expected_time, visit.clinic?.timezone) || '—';
  }

  function refresh() {
    MedLinkApi.visit(visitId).then((res) => render(res.data)).catch(() => {
      if (!loaded) {
        document.getElementById('ml-confirmed-loading').innerHTML =
          '<p class="text-danger">تعذّر تحميل بيانات الموعد.</p>';
      }
    });
  }

  refresh();
  stopLive = MedLinkApi.subscribeLive(refresh);

  // Fallback poll alongside the live subscription (same pattern as
  // queue.js) so a delay that lands while this screen is open is never
  // missed even if this particular SSE connection drops silently.
  const pollTimer = setInterval(refresh, 15000);

  window.addEventListener('beforeunload', () => {
    if (stopLive) stopLive();
    clearInterval(pollTimer);
  });
})();
