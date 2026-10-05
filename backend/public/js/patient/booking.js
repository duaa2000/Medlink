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
  const dailyNote = document.getElementById('ml-daily-note');
  const dailyNoteEl = document.getElementById('ml-daily-note-text');
  const modeMessage = document.getElementById('ml-mode-message');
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

  function clinicDate(iso) {
    return new Date(iso).toLocaleDateString('en-CA', { timeZone: clinicTimezone || undefined });
  }

  /**
   * When same-day booking is accepted, in plain words. Display only — the
   * server decides the channel and refuses what the window does not allow.
   */
  function dailyNoteText(sessions) {
    if (sessions.length === 0) {
      return 'لا توجد جلسة لهذه العيادة اليوم.';
    }
    const daily = sessions[0].daily_booking;
    if (!daily || !daily.enabled) {
      return 'الحجز في نفس اليوم غير متاح في هذه العيادة.';
    }
    const opensAt = fmtTime(daily.opens_at);
    const closesAt = fmtTime(daily.closes_at);
    const dayBefore = daily.opens_at && clinicDate(daily.opens_at) < today();
    const startsAt = opensAt
      ? ' الساعة ' + opensAt + (dayBefore ? ' من مساء اليوم السابق' : '')
      : '';
    // The window ends at the closing hour or when the places run out,
    // whichever comes first (DailyBookingWindow::describe).
    const until = closesAt ? ' حتى الساعة ' + closesAt + ' أو حتى اكتمال العدد' : ' حتى اكتمال العدد';
    if (daily.is_open_now) {
      return 'الحجز في نفس اليوم بدأ' + startsAt + ' وهو متاح الآن' + until + '.';
    }
    if (daily.has_opened) {
      return 'انتهى الحجز في نفس اليوم (بدأ' + startsAt + '، وانتهى ببلوغ الوقت المحدد أو باكتمال العدد).';
    }
    if (!opensAt) {
      return 'الحجز في نفس اليوم غير متاح حالياً.';
    }
    return 'الحجز في نفس اليوم يبدأ' + startsAt + ' ويستمر' + until
      + '. قبل ذلك يمكنك اختيار أحد الأيام التالية.';
  }

  function addDayTile(weekday, dateLabel, onPick) {
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'ml-day';
    btn.setAttribute('aria-pressed', 'false');
    const name = document.createElement('strong');
    name.textContent = weekday;
    const date = document.createElement('span');
    date.textContent = dateLabel;
    btn.appendChild(name);
    btn.appendChild(date);
    btn.addEventListener('click', () => {
      Array.from(daysGrid.querySelectorAll('.ml-day')).forEach((b) => {
        b.classList.remove('is-selected');
        b.setAttribute('aria-pressed', 'false');
      });
      btn.classList.add('is-selected');
      btn.setAttribute('aria-pressed', 'true');
      onPick();
    });
    daysGrid.appendChild(btn);
  }

  function localDate(dateString) {
    // A bare YYYY-MM-DD parsed as local midnight, not UTC, or a timezone west
    // of UTC shows the previous calendar day.
    return new Date(dateString + 'T00:00:00');
  }

  function loadDays() {
    daysGrid.innerHTML = '';
    daysEmpty.classList.add('d-none');

    Promise.all([
      MedLinkApi.availability(clinicId),
      MedLinkApi.availabilityForDate(clinicId, today()),
    ]).then(([availability, todayRes]) => {
      const todaySessions = (todayRes.data && todayRes.data.sessions) || [];
      dailyNoteEl.textContent = dailyNoteText(todaySessions);
      dailyNote.classList.remove('d-none');

      // Today is offered only through the open Daily window — never as an
      // Advance day, even though the API still lists it before that window opens.
      const openToday = todaySessions.find((s) => s.daily_booking && s.daily_booking.is_open_now);
      if (openToday) {
        addDayTile('اليوم', localDate(today()).toLocaleDateString('ar-SY', { day: 'numeric', month: 'long' }),
          () => selectDay(openToday.session_visit_id, 'اليوم', false));
      }

      const days = ((availability.data && availability.data.days) || [])
        .filter((day) => day.date !== today() && (day.sessions || [])[0]);
      days.forEach((day) => {
        const session = day.sessions[0];
        const date = localDate(day.date);
        addDayTile(
          date.toLocaleDateString('ar-SY', { weekday: 'long' }),
          date.toLocaleDateString('ar-SY', { day: 'numeric', month: 'long' }),
          () => pickAdvanceDay(day, session),
        );
      });

      if (daysGrid.children.length === 0) {
        daysEmpty.textContent = 'لا توجد مواعيد متاحة حالياً، يرجى المحاولة لاحقاً.';
        daysEmpty.classList.remove('d-none');
      }
    }).catch(() => showModeMessage('تعذّر تحميل الأيام المتاحة.'));
  }

  function pickAdvanceDay(day, session) {
    const label = localDate(day.date).toLocaleDateString('ar-SY', { weekday: 'long', day: 'numeric', month: 'long' });
    if (session.session_visit_id) {
      selectDay(session.session_visit_id, label, true);
      return;
    }
    // §7.3 may return a null id — resolve the real one via §7.4.
    MedLinkApi.availabilityForDate(clinicId, day.date).then((r2) => {
      const s2 = (r2.data.sessions || [])[0];
      if (s2) selectDay(s2.session_visit_id, label, true);
    }).catch(() => showModeMessage('تعذّر تحميل بيانات هذا اليوم.'));
  }

  function selectDay(sessionVisitId, label, isAdvance) {
    modeMessage.classList.add('d-none');
    if (!sessionVisitId) {
      showModeMessage('هذا اليوم غير قابل للحجز بعد. يرجى اختيار يوم آخر.');
      return;
    }
    selectedSessionVisitId = sessionVisitId;
    summaryDate.textContent = label + (isAdvance ? ' — حجز مسبق' : '');
    confirmBtn.disabled = false;
  }

  function showModeMessage(text) {
    modeMessage.textContent = text;
    modeMessage.classList.remove('d-none');
  }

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

  loadDays();
})();
