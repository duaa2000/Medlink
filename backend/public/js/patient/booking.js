/**
 * Booking screen (design 1d). No time-slot picker anywhere — booking is a
 * day only (Scheduling Spec §7.7/§8.4). Channel (today/advance) is decided
 * server-side from the session picked and the moment of the request; this
 * script only narrows which session_visit_id gets submitted.
 */
(function () {
  'use strict';

  const page = document.querySelector('[data-clinic-id]');
  const clinicId = page.dataset.clinicId;
  const clinicTimezone = page.dataset.clinicTimezone;
  const todayBtn = document.getElementById('ml-mode-today');
  const advanceBtn = document.getElementById('ml-mode-advance');
  const todayStatus = document.getElementById('ml-today-status');
  const modeMessage = document.getElementById('ml-mode-message');
  const daysCard = document.getElementById('ml-days-card');
  const daysGrid = document.getElementById('ml-days-grid');
  const daysEmpty = document.getElementById('ml-days-empty');
  const summaryDate = document.getElementById('ml-summary-date');
  const confirmBtn = document.getElementById('ml-confirm-btn');
  const errorEl = document.getElementById('ml-booking-error');
  const attendeeNameInput = document.getElementById('ml-attendee-name');

  function fmtTime(iso) {
    return MedLinkApi.formatTime(iso, clinicTimezone);
  }

  let selectedSessionVisitId = null;
  let selectedLabel = null;
  let accountName = '';
  const idempotencyKey = MedLinkApi.newIdempotencyKey();

  // US-P09: the account holder's own name, auto-filled and editable for
  // booking on someone else's behalf (StoreVisitRequest's attendee_name).
  MedLinkApi.me().then((res) => {
    accountName = res.data.full_name || '';
    attendeeNameInput.value = accountName;
  }).catch(() => {});

  function today() {
    // The clinic's local calendar date, not UTC's — matches how the backend
    // computes "today" (AvailabilityController::parseDate uses
    // Carbon::now($clinic->timezone)), or a request near local midnight in a
    // timezone ahead of UTC gets rejected with 422 for a stale UTC date.
    return new Date().toLocaleDateString('en-CA', { timeZone: clinicTimezone || undefined });
  }

  function selectMode(mode) {
    todayBtn.classList.toggle('is-selected', mode === 'today');
    advanceBtn.classList.toggle('is-selected', mode === 'advance');
    daysCard.classList.toggle('d-none', mode !== 'advance');
    modeMessage.classList.add('d-none');
    selectedSessionVisitId = null;
    confirmBtn.disabled = true;
    summaryDate.textContent = '—';

    if (mode === 'today') {
      loadToday();
    } else {
      loadAdvanceDays();
    }
  }

  /**
   * Explicit permission + the exact time it starts/started — never a
   * "window" reference, and never left implicit.
   */
  function dailyStatusText(session) {
    const daily = session.daily_booking;

    if (!daily || !daily.enabled) {
      return 'الحجز اليومي غير متاح لهذه الجلسة.';
    }
    if (daily.is_open_now) {
      return 'الحجز اليومي مسموح به الآن.';
    }
    const opensAt = fmtTime(daily.opens_at);
    return opensAt
      ? 'الحجز اليومي غير مسموح به حالياً — يُسمح به الساعة ' + opensAt + '.'
      : 'الحجز اليومي غير مسموح به حالياً.';
  }

  function loadToday() {
    todayStatus.textContent = '';

    MedLinkApi.availabilityForDate(clinicId, today()).then((res) => {
      const sessions = (res.data && res.data.sessions) || [];

      if (sessions.length === 0) {
        todayStatus.textContent = 'لا توجد جلسة لهذه العيادة اليوم.';
        showModeMessage('لا توجد جلسة لهذه العيادة اليوم. جرّب الحجز المسبق.');
        return;
      }

      todayStatus.textContent = sessions.map(dailyStatusText).join(' ');

      const open = sessions.find((s) => s.daily_booking && s.daily_booking.is_open_now);
      const advanceOpen = sessions.find((s) => s.accepting_bookings);

      if (open) {
        selectDay(open.session_visit_id, 'اليوم');
        return;
      }
      if (advanceOpen) {
        selectDay(advanceOpen.session_visit_id, 'اليوم');
        return;
      }
      showModeMessage('لا يمكن حجز موعد اليوم الآن. جرّب الحجز المسبق.');
    }).catch(() => showModeMessage('تعذّر تحميل بيانات اليوم.'));
  }

  function loadAdvanceDays() {
    daysGrid.innerHTML = '';
    daysEmpty.classList.add('d-none');

    MedLinkApi.availability(clinicId).then((res) => {
      const days = (res.data && res.data.days) || [];
      if (res.data && res.data.no_availability) {
        daysEmpty.textContent = 'لا توجد مواعيد متاحة حالياً، يرجى المحاولة لاحقاً.';
        daysEmpty.classList.remove('d-none');
        return;
      }
      if (days.length === 0) {
        daysEmpty.classList.remove('d-none');
        return;
      }

      days.forEach((day) => {
        const session = (day.sessions || [])[0];
        if (!session) return;

        const col = document.createElement('div');
        col.className = 'col-4 col-md-2';
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'ml-day';
        const dayName = document.createElement('div');
        dayName.className = 'fw-bold small';
        // day.date is a bare YYYY-MM-DD — parse as local midnight, not UTC,
        // or a timezone west of UTC shows the previous calendar day.
        dayName.textContent = new Date(day.date + 'T00:00:00').toLocaleDateString('ar-SY', { weekday: 'long' });
        const dayDate = document.createElement('div');
        dayDate.className = 'small';
        dayDate.textContent = day.date;
        btn.appendChild(dayName);
        btn.appendChild(dayDate);

        btn.addEventListener('click', () => {
          Array.from(daysGrid.querySelectorAll('.ml-day')).forEach((b) => b.classList.remove('is-selected'));
          btn.classList.add('is-selected');

          if (session.session_visit_id) {
            selectDay(session.session_visit_id, day.date, true);
          } else {
            // §7.3 may return a null id — resolve the real one via §7.4.
            MedLinkApi.availabilityForDate(clinicId, day.date).then((r2) => {
              const s2 = (r2.data.sessions || [])[0];
              if (s2) selectDay(s2.session_visit_id, day.date, true);
            }).catch(() => showModeMessage('تعذّر تحميل بيانات هذا اليوم.'));
          }
        });

        col.appendChild(btn);
        daysGrid.appendChild(col);
      });
    }).catch(() => showModeMessage('تعذّر تحميل الأيام المتاحة.'));
  }

  function selectDay(sessionVisitId, label, isAdvance) {
    if (!sessionVisitId) {
      showModeMessage('هذا اليوم غير قابل للحجز بعد. يرجى اختيار يوم آخر.');
      return;
    }
    selectedSessionVisitId = sessionVisitId;
    selectedLabel = label;
    summaryDate.textContent = label + (isAdvance ? ' — حجز مسبق' : '');
    confirmBtn.disabled = false;
  }

  function showModeMessage(text) {
    modeMessage.textContent = text;
    modeMessage.classList.remove('d-none');
  }

  todayBtn.addEventListener('click', () => selectMode('today'));
  advanceBtn.addEventListener('click', () => selectMode('advance'));

  confirmBtn.addEventListener('click', () => {
    if (!selectedSessionVisitId) return;
    confirmBtn.disabled = true;
    errorEl.classList.add('d-none');

    // Only sent when it actually differs from the account name — booking
    // for yourself is signalled by omitting attendee_name entirely
    // (PATIENT_API_DOCS.md §7.8), not by resending your own name back.
    const typedName = attendeeNameInput.value.trim();
    const attendeeName = (typedName && typedName !== accountName.trim()) ? typedName : null;

    MedLinkApi.createVisit(selectedSessionVisitId, attendeeName, idempotencyKey).then((res) => {
      window.location.href = '/patient/appointments/' + res.data.id + '/confirmed';
    }).catch((e) => {
      confirmBtn.disabled = false;
      errorEl.textContent = e.message || 'تعذّر إتمام الحجز.';
      errorEl.classList.remove('d-none');
    });
  });

  selectMode('today');
})();
