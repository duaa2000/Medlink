/**
 * Add a walk-in or phone booking (design 1e).
 *
 * POST /staff/api/sessions/{id}/visits, which is the only way to create an
 * appointment — a booking always belongs to exactly one session and the
 * session is never inferred (STAFF_API_DOCS.md §10).
 *
 * The employee chooses *where* in one of two ways: a time from the list of
 * available times (GET /staff/api/sessions/{id}/available-slots, sent back as
 * `slot_key`), or an exact time typed by hand (`requested_time`). They exclude
 * each other. The list is times only and the earliest is preselected, so a
 * walk-in is one click (Scheduling Spec v12, STAFF_API_DOCS.md §7.9a).
 *
 * Things this screen deliberately does not do:
 *
 *  - It does not decide the appointment's channel. `booking_channel` is
 *    determined server-side by when the booking is created relative to the
 *    Daily window; a staff booking is never automatically Daily (§7.9).
 *  - It does not decide placement or availability. The list is a snapshot, not
 *    a reservation: the server rechecks the chosen place under a lock and
 *    answers 409 SLOT_NO_LONGER_AVAILABLE when it has gone. It also answers
 *    with the real position and queue number — which may be null when the
 *    appointment lands between two numbered neighbours.
 *  - It does not explain why a time is on the list.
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
  const slotGrid = document.getElementById('mlSlotGrid');
  const slotsHint = document.getElementById('mlSlotsHint');
  const timeToggle = document.getElementById('mlTimeToggle');
  const timeSection = document.getElementById('mlTimeSection');
  const exactTime = document.getElementById('mlExactTime');
  const submit = document.getElementById('mlAddSubmit');
  const summaryLine = document.getElementById('mlSummaryLine');
  const summaryHint = document.getElementById('mlSummaryHint');
  const sessionInfo = document.getElementById('mlSelectedSessionInfo');

  const topbarDate = document.getElementById('mlTopbarDate');
  const topbarCount = document.getElementById('mlTopbarCount');

  const params = new URLSearchParams(window.location.search);
  const today = Api.clinicToday();

  let templates = [];
  let selectedDate = params.get('date') || today;
  let selectedTime = null;
  let session = null;
  let submitting = false;

  // The offered times, as the server last said (`slot_key` + `time` only).
  let slots = [];
  let defaultSlotKey = null;
  let selectedSlotKey = null;
  // Only the newest list request may update the screen: an older answer that
  // arrives late must not overwrite a newer one.
  let slotsRequest = 0;

  /**
   * One key per logical booking attempt, reused across that attempt's retries
   * *and* across its over-capacity confirmation. It is replaced after a success
   * and whenever the chosen place or typed time changes, so a different request
   * is never sent under a key already used for another (§2, §7.9).
   */
  let idempotencyKey = Api.newIdempotencyKey();

  /* --------------------------------------------------------- day picker */

  function templateFor(date) {
    return Ui.templateForDate(templates, date);
  }

  // The next seven calendar days, kept only where the weekly templates
  // schedule a working day — a closed day earns no button at all rather
  // than a disabled "مغلق" one. Reading templates rather than probing each
  // date keeps this picker free of side effects — asking for a session by
  // date materializes it (§7.1), and merely drawing a calendar must not.
  // Shared with the postpone screen via Ui.renderDayGrid().
  function renderDays() {
    Ui.renderDayGrid(dayGrid, {
      templates,
      fromDate: today,
      selected: selectedDate,
      zeroLabel: 'اليوم',
      onSelect: selectDate,
    });
  }

  function selectDate(date) {
    selectedDate = date;
    selectedTime = null;
    exactTime.value = '';
    selectedSlotKey = null;
    slots = [];
    defaultSlotKey = null;
    renderDays();
    renderSlots();
    loadSession();
  }

  /* --------------------------------------------------------- the offered times */

  function selectedSlot() {
    return slots.find((slot) => slot.slot_key === selectedSlotKey) || null;
  }

  function renderSlots() {
    Ui.renderOfferedSlots(slotGrid, {
      slots,
      // Typing a time and choosing one are exclusive: while the typed time is
      // in use no listed time is shown as chosen.
      selected: timeToggle.checked ? null : selectedSlotKey,
      onSelect: selectSlot,
    });
  }

  function showSlotsHint(message) {
    slotsHint.hidden = !message;
    slotsHint.textContent = message || '';
  }

  function selectSlot(slotKey) {
    selectedSlotKey = slotKey;
    timeToggle.checked = false;
    idempotencyKey = Api.newIdempotencyKey();
    renderTimeSection();
  }

  /**
   * Reads the current list. Never throws into the screen: a list that cannot be
   * read leaves the form able to add the patient automatically, as before.
   */
  function loadSlots() {
    if (!session) return Promise.resolve();

    const request = ++slotsRequest;

    return Api.availableSlots(session.id)
      .then((res) => {
        if (request !== slotsRequest) return;

        const data = res.data || {};
        slots = data.slots || [];
        defaultSlotKey = typeof data.default_slot_key === 'number' ? data.default_slot_key : null;

        // Keep the employee's choice while it is still offered; otherwise fall
        // back to the earliest time (unless a time is being typed by hand).
        if (!slots.some((slot) => slot.slot_key === selectedSlotKey)) {
          selectedSlotKey = timeToggle.checked ? null : defaultSlotKey;
        }

        showSlotsHint(null);
        renderSlots();
        renderSummary();
      })
      .catch((error) => {
        if (request !== slotsRequest) return;

        slots = [];
        defaultSlotKey = null;
        selectedSlotKey = null;
        renderSlots();

        if (error.status === 409 && error.code === 'SESSION_NOT_ACTIVE') {
          showSlotsHint('لا يمكن إضافة مواعيد على هذه الجلسة الآن.');
        } else {
          Ui.toastError(error);
        }

        renderSummary();
      });
  }

  /* --------------------------------------------------------- time picker */

  function renderTimeSection() {
    const on = timeToggle.checked;
    timeSection.hidden = !on;

    if (on) {
      selectedSlotKey = null;
    } else {
      selectedTime = null;
      exactTime.value = '';
      if (selectedSlotKey === null) selectedSlotKey = defaultSlotKey;
    }

    renderSlots();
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

    const slot = selectedSlot();
    let when = ' في أول موعد متاح';

    if (selectedTime) {
      when = ' الساعة ' + Api.formatClockTime(selectedTime);
    } else if (slot) {
      when = ' الساعة ' + Api.formatTime(slot.time);
    }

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
    // Whatever list was still on its way belonged to the session just dropped.
    slotsRequest += 1;
    renderSummary();

    if (!templateFor(selectedDate)) {
      return Promise.resolve();
    }

    return Api.sessionByDate(selectedDate)
      .then((res) => {
        session = res.data;
        renderSummary();
        return loadSlots();
      })
      .catch((error) => {
        if (error.status === 404) {
          renderSummary();
          return;
        }
        Ui.toastError(error);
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

  /**
   * `flags` are the confirmations the employee has already given for this
   * exact submission. Each is set only after the server asked for it and the
   * employee agreed; none is ever sent on a first attempt.
   * `placementTime` is the time the placement confirmation was shown for, so
   * the server honours the confirmation only for that outcome.
   *
   * Where the appointment goes: a typed time (`requested_time`) or a listed one
   * (`slot_key`) — never both. Neither leaves it to the server (automatic).
   */
  function payload(flags) {
    const body = {
      phone: phoneInput.value.trim(),
      attendee_name: nameInput.value.trim(),
      confirm_over_capacity: Boolean(flags.overCapacity),
    };

    if (timeToggle.checked) {
      body.requested_time = selectedTime || null;
    } else if (selectedSlotKey !== null) {
      body.slot_key = selectedSlotKey;
    } else {
      body.requested_time = null;
    }

    if (flags.scheduleDrift) {
      body.confirm_schedule_drift = true;
      body.confirmed_placement_time = flags.placementTime;
    }
    if (flags.advanceQuota) body.confirm_advance_quota = true;

    return body;
  }

  /**
   * `expected_time`'s clock reading in the clinic's own timezone, as 24-hour
   * "HH:MM" — the same normalisation `postpone.js`'s `clockOf()` uses, so it
   * can be compared against the requested "HH:MM" wall-clock value directly.
   * Comparing the two *display* strings instead (12-hour Arabic vs. bare
   * "HH:MM") would differ on digits/format even for the identical instant
   * and falsely flag every booking as diverging.
   */
  function clockOf(iso) {
    return new Date(iso).toLocaleTimeString('en-GB', {
      hour: '2-digit', minute: '2-digit', hour12: false, timeZone: Api.timezone,
    });
  }

  /**
   * `requestedTime` is the "HH:MM" staff typed for this exact submission
   * (captured in `send()` before the form resets it), never re-read from
   * current form state — by the time a slow request resolves, the form may
   * already be cleared for the next patient. It is absent for a listed time.
   *
   * A directed booking is placed at the time typed. Its Expected Time can
   * still come out later when the patient ahead of it is running over
   * (Spec §12.2a); that is expected behaviour, not a fault, so surfacing both
   * values together with a short reason is a UI clarification only.
   */
  function announce(visit, requestedTime) {
    // A gap insertion has no number of its own and receives one when called
    // (§7.9). The employee is told that rather than shown a placeholder.
    const where = visit.queue_number === null || visit.queue_number === undefined
      ? 'وسيحصل على رقمه عند المناداة'
      : 'بالرقم ' + visit.queue_number;
    const expected = Api.formatTime(visit.expected_time);

    let message = 'تمت إضافة الموعد ' + where + (expected ? ' — الوقت المتوقع ' + expected : '') + '.';

    if (requestedTime && visit.expected_time && requestedTime !== clockOf(visit.expected_time)) {
      message += ' (تم طلب الساعة ' + Api.formatClockTime(requestedTime) + '، لكن الدوام الفعلي تأخر فصار الموعد المتوقع أبعد.)';
    }

    Ui.toast(message);
  }

  function send(flags) {
    flags = flags || {};
    submitting = true;
    submit.disabled = true;

    const body = payload(flags);

    return Api.addVisit(session.id, body, idempotencyKey)
      .then((res) => {
        announce(res.data, body.requested_time);
        // A new logical booking gets a new key; the form resets for the next
        // patient rather than navigating away, which is how a queue of
        // walk-ins is actually entered.
        idempotencyKey = Api.newIdempotencyKey();
        form.reset();
        selectedTime = null;
        selectedSlotKey = null;
        timeToggle.checked = false;
        renderTimeSection();
        clearFieldErrors();
        nameInput.focus();
        return loadSession();
      })
      .catch((error) => {
        if (error.status === 409 && error.code === 'SLOT_NO_LONGER_AVAILABLE') {
          // The list was a snapshot and the place has gone: someone else took
          // it, or its time passed. Nothing was created. Say so, show the
          // current list and let the employee choose again — never a retry
          // with the same place.
          Ui.toastError(error);
          selectedSlotKey = null;
          return loadSlots();
        }

        if (error.status === 409 && error.code === 'OVER_CAPACITY_CONFIRMATION_REQUIRED') {
          // Warn, then confirm. Never an automatic retry with the flag set:
          // the employee decides, against the server's own figures (§7.9).
          return Ui.confirmOverCapacity(error.details.capacity).then((confirmed) => {
            if (confirmed) return send(Object.assign({}, flags, { overCapacity: true }));
            return null;
          });
        }

        if (error.status === 409 && error.code === 'SCHEDULE_DRIFT_CONFIRMATION_REQUIRED') {
          // The server says in clinic language exactly what will happen. The
          // confirmation is bound to the time it was shown for.
          return Ui.confirmPlacement(error.message).then((confirmed) => {
            if (!confirmed) return null;
            return send(Object.assign({}, flags, {
              scheduleDrift: true,
              placementTime: error.details.placement_time,
            }));
          });
        }

        if (error.status === 409 && error.code === 'ADVANCE_QUOTA_CONFIRMATION_REQUIRED') {
          return Ui.confirmAdvanceQuota(error.message).then((confirmed) => {
            if (!confirmed) return null;
            return send(Object.assign({}, flags, { advanceQuota: true }));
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

    send({});
  });

  nameInput.addEventListener('input', renderSummary);
  phoneInput.addEventListener('input', renderSummary);

  timeToggle.addEventListener('change', () => {
    idempotencyKey = Api.newIdempotencyKey();
    renderTimeSection();
  });

  exactTime.addEventListener('change', () => {
    selectedTime = exactTime.value || null;
    idempotencyKey = Api.newIdempotencyKey();
    renderSummary();
  });

  exactDate.addEventListener('change', () => {
    if (exactDate.value) selectDate(exactDate.value);
  });

  // The list is a snapshot: coming back to the tab is a good moment to read it
  // again, since the queue may have moved while the employee was away.
  window.addEventListener('focus', () => {
    if (session && !submitting) loadSlots();
  });

  if (window.MedLinkStaffShortcuts) {
    window.MedLinkStaffShortcuts.bind({ escape: '/staff/dashboard' });
  }

  exactDate.min = today;

  Api.templates()
    .then((res) => {
      templates = (res.data && res.data.items) || [];
      renderDays();
      return loadSession();
    })
    .catch((error) => Ui.toastError(error));
})();
