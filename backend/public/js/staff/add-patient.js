/**
 * Add a walk-in or phone booking (design 1e).
 *
 * POST /staff/api/sessions/{id}/visits, which is the only way to create an
 * appointment — a booking always belongs to exactly one session and the
 * session is never inferred (STAFF_API_DOCS.md §10).
 *
 * Two things this screen deliberately does not do:
 *
 *  - It does not decide the appointment's channel. `booking_channel` is
 *    determined server-side by when the booking is created relative to the
 *    Daily window; a staff booking is never automatically Daily (§7.9).
 *  - It does not decide placement. `requested_time` is a request, and the
 *    server answers with the real position and queue number — which may be
 *    null when the appointment lands between two numbered neighbours.
 */
(function () {
  'use strict';

  const Api = window.MedLinkStaffApi;
  const Ui = window.MedLinkStaffUi;

  const form = document.getElementById('mlAddPatientForm');
  const nameInput = document.getElementById('mlAttendeeName');
  const phoneInput = document.getElementById('mlPhone');
  const dayGrid = document.getElementById('mlDayGrid');
  const exactDate = document.getElementById('mlExactDate');
  const timeToggle = document.getElementById('mlTimeToggle');
  const timeSection = document.getElementById('mlTimeSection');
  const noTimeHint = document.getElementById('mlNoTimeHint');
  const slotGrid = document.getElementById('mlSlotGrid');
  const exactTime = document.getElementById('mlExactTime');
  const submit = document.getElementById('mlAddSubmit');
  const summaryLine = document.getElementById('mlSummaryLine');
  const summaryHint = document.getElementById('mlSummaryHint');
  const sessionInfo = document.getElementById('mlSelectedSessionInfo');

  const topbarDate = document.getElementById('mlTopbarDate');
  const topbarCount = document.getElementById('mlTopbarCount');

  const WEEKDAYS = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];

  const params = new URLSearchParams(window.location.search);
  const today = Api.clinicToday();

  let templates = [];
  let selectedDate = params.get('date') || today;
  let selectedTime = null;
  let session = null;
  let duration = 15;
  let submitting = false;

  /**
   * One key per logical booking attempt, reused across that attempt's retries
   * *and* across its over-capacity confirmation. It is cleared after a
   * success so the next patient is a new logical action (§2, §7.9).
   */
  let idempotencyKey = Api.newIdempotencyKey();

  /* --------------------------------------------------------- day picker */

  function templateFor(date) {
    const weekday = WEEKDAYS[new Date(date + 'T00:00:00').getDay()];
    return templates.find((entry) => entry.day_of_week === weekday) || null;
  }

  function renderDays() {
    dayGrid.textContent = '';

    // The next seven calendar days, kept only where the weekly templates
    // schedule a working day — a closed day earns no button at all rather
    // than a disabled "مغلق" one. Reading templates rather than probing each
    // date keeps this picker free of side effects — asking for a session by
    // date materializes it (§7.1), and merely drawing a calendar must not.
    const days = [];
    for (let offset = 0; offset < 7; offset += 1) {
      const date = Api.shiftDate(today, offset);
      if (templateFor(date)) days.push({ date, offset });
    }

    if (!days.length) {
      dayGrid.appendChild(Ui.emptyState('event_busy', 'لا أيام دوام ضمن الأسبوع القادم',
        'استخدم «أو تاريخ آخر» لاختيار يوم لاحق.'));
      return;
    }

    days.forEach(({ date, offset }) => {
      const button = Ui.el('button', 'ml-day');
      button.type = 'button';
      button.setAttribute('aria-pressed', String(date === selectedDate));

      const weekdayName = new Date(date + 'T00:00:00').toLocaleDateString('ar-SY', { weekday: 'long' });
      button.appendChild(Ui.el('strong', null, offset === 0 ? 'اليوم' : weekdayName));
      button.appendChild(Ui.el('span', null,
        new Date(date + 'T00:00:00').toLocaleDateString('ar-SY', { day: 'numeric', month: 'long' })));

      button.addEventListener('click', () => selectDate(date));
      dayGrid.appendChild(button);
    });
  }

  function selectDate(date) {
    selectedDate = date;
    selectedTime = null;
    exactTime.value = '';
    renderDays();
    loadSession();
  }

  /* --------------------------------------------------------- time picker */

  function renderSlots() {
    slotGrid.textContent = '';
    if (!session) return;

    const start = Api.minutesOfDay(session.start_time);
    const end = Api.minutesOfDay(session.end_time);
    if (start === null || end === null) return;

    for (let minute = start; minute < end; minute += duration) {
      const clock = Api.clockFromMinutes(minute);
      const button = Ui.el('button', 'ml-slot', Api.formatClockTime(clock));
      button.type = 'button';
      button.setAttribute('aria-pressed', String(clock === selectedTime));
      button.addEventListener('click', () => {
        selectedTime = clock;
        exactTime.value = clock;
        renderSlots();
        renderSummary();
      });
      slotGrid.appendChild(button);
    }
  }

  function renderTimeSection() {
    const on = timeToggle.checked;
    timeSection.hidden = !on;
    noTimeHint.hidden = on;
    if (!on) {
      selectedTime = null;
      exactTime.value = '';
    }
    renderSummary();
  }

  /* --------------------------------------------------------- summary */

  function renderSummary() {
    topbarDate.textContent = Api.formatLongDate(selectedDate) || selectedDate;

    if (!session) {
      sessionInfo.textContent = '';
      topbarCount.textContent = '';
      summaryLine.textContent = templateFor(selectedDate)
        ? 'جارٍ تحميل بيانات اليوم…'
        : 'لا دوام في هذا اليوم';
      submit.disabled = true;
      return;
    }

    const capacity = session.capacity || {};
    sessionInfo.textContent = Api.formatClockTime(session.start_time) + ' — ' + Api.formatClockTime(session.end_time);
    topbarCount.textContent = (capacity.booked_count || 0) + ' موعد محجوز';

    const when = selectedTime
      ? ' الساعة ' + Api.formatClockTime(selectedTime)
      : ' في أول موعد متاح';
    summaryLine.textContent = 'سيُضاف إلى ' + (Api.formatSessionDate(selectedDate) || selectedDate) + when;

    // remaining_capacity may be negative when over-capacity bookings exist —
    // that is correct and expected (§7.2), so it is shown as a warning rather
    // than clamped to zero and hidden.
    const remaining = capacity.remaining_capacity;
    summaryHint.textContent = typeof remaining === 'number' && remaining <= 0
      ? 'اكتملت السعة المخططة (' + capacity.booked_count + ' من ' + capacity.max_patients + ') — ستُطلب موافقتك.'
      : 'سيتلقى المريض إشعاراً بالحجز.';

    submit.disabled = submitting || !nameInput.value.trim() || !phoneInput.value.trim();
  }

  /* --------------------------------------------------------- loading */

  function loadSession() {
    session = null;
    renderSummary();

    if (!templateFor(selectedDate)) {
      slotGrid.textContent = '';
      return Promise.resolve();
    }

    return Api.sessionByDate(selectedDate)
      .then((res) => {
        session = res.data;
        renderSlots();
        renderSummary();
      })
      .catch((error) => {
        if (error.status === 404) {
          renderSummary();
          return;
        }
        Ui.toastError(error);
      });
  }

  function loadSettings() {
    return Api.settings().then((res) => {
      duration = res.data.standard_appointment_duration_minutes || 15;
    }).catch(() => {
      // A missing duration only affects the shortcut chips; the time input
      // and the server's own placement are unaffected.
    });
  }

  /* --------------------------------------------------------- submit */

  function fieldError(groupId, errorId, message) {
    document.getElementById(groupId).classList.toggle('is-invalid', Boolean(message));
    const node = document.getElementById(errorId);
    node.textContent = message || '';
    node.hidden = !message;
  }

  function clearFieldErrors() {
    fieldError('mlAttendeeNameGroup', 'mlAttendeeNameError', null);
    fieldError('mlPhoneGroup', 'mlPhoneError', null);
  }

  function applyFieldErrors(error) {
    const details = error.fieldErrors;
    if (!details) return false;
    let shown = false;
    if (details.attendee_name) {
      fieldError('mlAttendeeNameGroup', 'mlAttendeeNameError', details.attendee_name[0]);
      shown = true;
    }
    if (details.phone) {
      fieldError('mlPhoneGroup', 'mlPhoneError', details.phone[0]);
      shown = true;
    }
    return shown;
  }

  function payload(confirmOverCapacity) {
    return {
      phone: phoneInput.value.trim(),
      attendee_name: nameInput.value.trim(),
      requested_time: timeToggle.checked && selectedTime ? selectedTime : null,
      confirm_over_capacity: Boolean(confirmOverCapacity),
    };
  }

  function announce(visit) {
    // A gap insertion has no number of its own and receives one when called
    // (§7.9). The employee is told that rather than shown a placeholder.
    const where = visit.queue_number === null || visit.queue_number === undefined
      ? 'وسيحصل على رقمه عند المناداة'
      : 'بالرقم ' + visit.queue_number;
    const expected = Api.formatTime(visit.expected_time);

    Ui.toast('تمت إضافة الموعد ' + where + (expected ? ' — الوقت المتوقع ' + expected : '') + '.');
  }

  function send(confirmOverCapacity) {
    submitting = true;
    submit.disabled = true;

    return Api.addVisit(session.id, payload(confirmOverCapacity), idempotencyKey)
      .then((res) => {
        announce(res.data);
        // A new logical booking gets a new key; the form resets for the next
        // patient rather than navigating away, which is how a queue of
        // walk-ins is actually entered.
        idempotencyKey = Api.newIdempotencyKey();
        form.reset();
        selectedTime = null;
        timeToggle.checked = false;
        renderTimeSection();
        clearFieldErrors();
        nameInput.focus();
        return loadSession();
      })
      .catch((error) => {
        if (error.status === 409 && error.code === 'OVER_CAPACITY_CONFIRMATION_REQUIRED') {
          // Warn, then confirm. Never an automatic retry with the flag set:
          // the employee decides, against the server's own figures (§7.9).
          return Ui.confirmOverCapacity(error.details.capacity).then((confirmed) => {
            if (confirmed) return send(true);
            return null;
          });
        }

        if (!applyFieldErrors(error)) Ui.toastError(error);
        return null;
      })
      .then((result) => {
        submitting = false;
        renderSummary();
        return result;
      });
  }

  /* --------------------------------------------------------- wiring */

  form.addEventListener('submit', (event) => {
    event.preventDefault();
    clearFieldErrors();

    if (!session || submitting) return;

    if (!nameInput.value.trim()) {
      fieldError('mlAttendeeNameGroup', 'mlAttendeeNameError', 'اسم المريض مطلوب.');
      nameInput.focus();
      return;
    }
    if (!phoneInput.value.trim()) {
      fieldError('mlPhoneGroup', 'mlPhoneError', 'رقم الهاتف مطلوب.');
      phoneInput.focus();
      return;
    }

    send(false);
  });

  nameInput.addEventListener('input', renderSummary);
  phoneInput.addEventListener('input', renderSummary);
  timeToggle.addEventListener('change', renderTimeSection);

  exactTime.addEventListener('change', () => {
    selectedTime = exactTime.value || null;
    renderSlots();
    renderSummary();
  });

  exactDate.addEventListener('change', () => {
    if (exactDate.value) selectDate(exactDate.value);
  });

  if (window.MedLinkStaffShortcuts) {
    window.MedLinkStaffShortcuts.bind({ escape: '/staff/dashboard' });
  }

  exactDate.min = today;

  loadSettings()
    .then(() => Api.templates())
    .then((res) => {
      templates = (res.data && res.data.items) || [];
      renderDays();
      return loadSession();
    })
    .catch((error) => Ui.toastError(error));
})();
