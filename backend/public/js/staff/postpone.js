/**
 * Postponement (design 1g), STAFF_API_DOCS.md §7.7.
 *
 * One route, four shapes, chosen by mode (single | group) and by whether a
 * target session is named:
 *
 *   single  + same day    visit_id, target_time
 *   single  + other day   visit_id, target_session_id, optional target_time
 *   group   + same day    from_time, optional to_time, shift_minutes
 *   group   + other day   from_time, optional to_time, target_session_id
 *
 * The exchange is: describe, then confirm. The first request carries
 * confirm: false and is expected to come back 409 with each appointment's
 * published expected_time as from/to. That is rendered and applied only on an
 * explicit click — it is never auto-retried with confirm: true.
 *
 * A different-day move is a real booking in the target session, so it can
 * additionally need confirm_over_capacity. The two flags stay separate on
 * purpose: one flag accepting both would make the capacity decision implicit.
 */
(function () {
  'use strict';

  const Api = window.MedLinkStaffApi;
  const Ui = window.MedLinkStaffUi;

  const modeSingle = document.getElementById('mlModeSingle');
  const modeGroup = document.getElementById('mlModeGroup');
  const modeSingleHint = document.getElementById('mlModeSingleHint');
  const targetOtherDay = document.getElementById('mlTargetOtherDay');
  const targetSameDay = document.getElementById('mlTargetSameDay');

  const sourceDate = document.getElementById('mlSourceDate');
  const sourceSummary = document.getElementById('mlSourceSummary');
  const groupRange = document.getElementById('mlGroupRange');
  const fromTime = document.getElementById('mlFromTime');
  const toTime = document.getElementById('mlToTime');

  const sameDayFields = document.getElementById('mlSameDayFields');
  const singleTargetTime = document.getElementById('mlSingleTargetTime');
  const targetTime = document.getElementById('mlTargetTime');
  const groupShift = document.getElementById('mlGroupShift');
  const shiftMinutes = document.getElementById('mlShiftMinutes');

  const otherDayFields = document.getElementById('mlOtherDayFields');
  const targetDayGrid = document.getElementById('mlTargetDayGrid');
  const targetExactDate = document.getElementById('mlTargetExactDate');

  const affectedList = document.getElementById('mlAffectedList');
  const affectedCount = document.getElementById('mlAffectedCount');
  const submit = document.getElementById('mlPostponeSubmit');
  const submitLabel = document.getElementById('mlPostponeSubmitLabel');
  const hint = document.getElementById('mlPostponeHint');

  const topbarDate = document.getElementById('mlTopbarDate');
  const topbarCount = document.getElementById('mlTopbarCount');

  const WEEKDAYS = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];

  const params = new URLSearchParams(window.location.search);
  const requestedVisitId = params.get('visit') ? Number(params.get('visit')) : null;

  let date = params.get('date') || Api.clinicToday();
  let mode = requestedVisitId ? 'single' : 'group';
  let differentDay = true;
  let templates = [];
  let session = null;
  let visits = [];
  let selectedVisit = null;
  let targetDate = null;
  let submitting = false;

  /* --------------------------------------------------------- helpers */

  function templateFor(day) {
    const weekday = WEEKDAYS[new Date(day + 'T00:00:00').getDay()];
    return templates.find((entry) => entry.day_of_week === weekday) || null;
  }

  /** The appointments a group request would touch, as a best-effort preview. */
  function previewGroup() {
    const from = fromTime.value ? Api.minutesOfDay(fromTime.value) : null;
    const to = toTime.value ? Api.minutesOfDay(toTime.value) : null;

    return visits.filter((visit) => {
      if (Ui.isTerminal(visit.status)) return false;
      if (!visit.expected_time) return false;
      if (from === null) return true;

      // expected_time is a full instant; compare it in the clinic's own clock.
      const clock = new Date(visit.expected_time).toLocaleTimeString('en-GB', {
        hour: '2-digit', minute: '2-digit', hour12: false, timeZone: Api.timezone,
      });
      const minutes = Api.minutesOfDay(clock);
      if (minutes === null) return false;
      return minutes >= from && (to === null || minutes <= to);
    });
  }

  function affected() {
    if (mode === 'single') return selectedVisit ? [selectedVisit] : [];
    return previewGroup();
  }

  /* --------------------------------------------------------- rendering */

  function renderModes() {
    modeSingle.setAttribute('aria-pressed', String(mode === 'single'));
    modeGroup.setAttribute('aria-pressed', String(mode === 'group'));

    modeSingleHint.textContent = selectedVisit
      ? (selectedVisit.attendee_name || (selectedVisit.patient && selectedVisit.patient.full_name) || '')
        + ' · ' + (Api.formatTime(selectedVisit.expected_time) || '')
      : 'يُفتح من إجراءات المريض في الجدول';

    modeSingle.disabled = !selectedVisit;
    groupRange.hidden = mode !== 'group';
  }

  function renderDestination() {
    targetOtherDay.setAttribute('aria-pressed', String(differentDay));
    targetSameDay.setAttribute('aria-pressed', String(!differentDay));
    targetOtherDay.className = 'btn flex-fill ' + (differentDay ? 'ml-btn-primary' : 'ml-btn-outline');
    targetSameDay.className = 'btn flex-fill ' + (differentDay ? 'ml-btn-outline' : 'ml-btn-primary');

    otherDayFields.hidden = !differentDay;
    sameDayFields.hidden = differentDay;
    singleTargetTime.hidden = mode !== 'single';
    groupShift.hidden = mode !== 'group';
  }

  function renderTargetDays() {
    targetDayGrid.textContent = '';

    // A target must be strictly later than the source (§7.7), so the strip
    // starts the day after it.
    for (let offset = 1; offset <= 6; offset += 1) {
      const day = Api.shiftDate(date, offset);
      const template = templateFor(day);

      const button = Ui.el('button', 'ml-day');
      button.type = 'button';
      button.disabled = !template;
      button.setAttribute('aria-pressed', String(day === targetDate));

      button.appendChild(Ui.el('strong', null,
        new Date(day + 'T00:00:00').toLocaleDateString('ar-SY', { weekday: 'long' })));
      button.appendChild(Ui.el('span', null, template
        ? new Date(day + 'T00:00:00').toLocaleDateString('ar-SY', { day: 'numeric', month: 'long' })
        : 'مغلق'));

      button.addEventListener('click', () => {
        targetDate = day;
        renderTargetDays();
        renderSummary();
      });
      targetDayGrid.appendChild(button);
    }
  }

  function renderAffected() {
    const rows = affected();
    affectedList.textContent = '';
    affectedCount.textContent = String(rows.length);

    if (!rows.length) {
      affectedList.appendChild(Ui.emptyState('group_off', 'لا مواعيد محددة',
        mode === 'single' ? 'افتح التأجيل من إجراءات المريض في الجدول.' : 'اختر فترة زمنية.'));
      return;
    }

    rows.forEach((visit) => {
      const row = Ui.el('div', 'ml-affected-row');
      row.appendChild(Ui.queueNumber(visit, true));
      row.appendChild(Ui.el('span', 'flex-fill fw-bold text-truncate',
        visit.attendee_name || (visit.patient && visit.patient.full_name) || '—'));
      row.appendChild(Ui.el('span', 'ml-cell-time', Api.formatTime(visit.expected_time) || '—'));
      affectedList.appendChild(row);
    });
  }

  function renderSummary() {
    const label = Api.formatLongDate(date) || date;
    topbarDate.textContent = label;
    if (sourceDate.value !== date) sourceDate.value = date;

    const remaining = visits.filter((visit) => !Ui.isTerminal(visit.status)).length;
    sourceSummary.textContent = session ? remaining + ' موعد متبقٍ' : 'لا دوام في هذا اليوم';
    topbarCount.textContent = session ? remaining + ' موعد متبقٍ' : '';

    const rows = affected();
    submitLabel.textContent = rows.length > 1 ? 'تأجيل الـ' + rows.length + ' مواعيد' : 'تأجيل الموعد';

    let blocker = null;
    if (!session) blocker = 'لا دوام في هذا اليوم.';
    else if (!rows.length) blocker = 'اختر الموعد أو الفترة أولاً.';
    else if (differentDay && !targetDate) blocker = 'اختر اليوم الجديد.';
    else if (!differentDay && mode === 'single' && !targetTime.value) blocker = 'اختر الوقت الجديد.';
    else if (!differentDay && mode === 'group' && !(Number(shiftMinutes.value) > 0)) blocker = 'أدخل عدد الدقائق.';
    else if (mode === 'group' && !fromTime.value) blocker = 'أدخل بداية الفترة.';

    hint.textContent = blocker || '';
    submit.disabled = submitting || Boolean(blocker);
  }

  function render() {
    renderModes();
    renderDestination();
    renderTargetDays();
    renderAffected();
    renderSummary();
  }

  /* --------------------------------------------------------- loading */

  function load() {
    return Api.sessionByDate(date)
      .then((res) => {
        session = res.data;
        return Api.sessionVisits(session.id);
      })
      .then((res) => {
        visits = res.data.items || [];
        selectedVisit = requestedVisitId
          ? visits.find((visit) => visit.id === requestedVisitId) || null
          : null;
        if (!selectedVisit && mode === 'single') mode = 'group';
        render();
      })
      .catch((error) => {
        if (error.status === 404) {
          session = null;
          visits = [];
          selectedVisit = null;
          render();
          return;
        }
        Ui.toastError(error);
      });
  }

  /* --------------------------------------------------------- submit */

  function basePayload() {
    const body = { mode };

    if (mode === 'single') {
      body.visit_id = selectedVisit.id;
    } else {
      body.from_time = fromTime.value;
      // Null means "to the end of the session" — the "everything from 12:00
      // onward" selection (§7.7).
      body.to_time = toTime.value || null;
    }

    if (differentDay) {
      // target_session_id is added by the caller, once the target date has
      // been resolved to a session id.
      if (mode === 'single' && targetTime.value) body.target_time = targetTime.value;
    } else if (mode === 'single') {
      body.target_time = targetTime.value;
    } else {
      body.shift_minutes = Number(shiftMinutes.value);
    }

    return body;
  }

  /** Resolving the target by date materializes its session, which is correct
   *  here: we are about to book into it. */
  function resolveTargetSession() {
    if (!differentDay) return Promise.resolve(null);
    return Api.sessionByDate(targetDate).then((res) => res.data.id);
  }

  function send(body, key) {
    return Api.postpone(session.id, body, key)
      .then((res) => {
        const count = res.data.affected_count;
        Ui.toast(res.message || ('تم تأجيل ' + count + (count === 1 ? ' موعد.' : ' مواعيد.')));
        // Every moved appointment has a new identity in the target; holding
        // the old ids would be wrong, so the screen reloads from the server.
        window.location.href = '/staff/schedule?date=' + (differentDay ? targetDate : date);
      })
      .catch((error) => {
        if (error.status === 409 && error.code === 'POSTPONE_CONFIRMATION_REQUIRED') {
          return Ui.confirmPostponement(error.details.postponement).then((confirmed) => {
            if (!confirmed) return null;
            // Same key: the 409 stored nothing, so this is not a conflict.
            return send(Object.assign({}, body, { confirm: true }), key);
          });
        }

        if (error.status === 409 && error.code === 'OVER_CAPACITY_CONFIRMATION_REQUIRED') {
          // A different-day move is an ordinary booking in the target and is
          // subject to its capacity. Deliberately a second, separate consent.
          return Ui.confirmOverCapacity(error.details.capacity).then((confirmed) => {
            if (!confirmed) return null;
            return send(Object.assign({}, body, { confirm_over_capacity: true }), key);
          });
        }

        Ui.toastError(error);
        return null;
      });
  }

  submit.addEventListener('click', () => {
    if (submitting || !session) return;
    submitting = true;
    renderSummary();

    const key = Api.newIdempotencyKey();

    resolveTargetSession()
      .then((targetSessionId) => {
        const body = basePayload();
        // Its presence is what distinguishes a different-day move from a
        // same-day one (§7.7), so it is added only in that case.
        if (differentDay) body.target_session_id = targetSessionId;
        body.confirm = false;
        return send(body, key);
      })
      .catch((error) => Ui.toastError(error))
      .then(() => {
        submitting = false;
        renderSummary();
      });
  });

  /* --------------------------------------------------------- wiring */

  modeSingle.addEventListener('click', () => {
    if (!selectedVisit) return;
    mode = 'single';
    render();
  });
  modeGroup.addEventListener('click', () => {
    mode = 'group';
    render();
  });

  targetOtherDay.addEventListener('click', () => { differentDay = true; render(); });
  targetSameDay.addEventListener('click', () => { differentDay = false; render(); });

  sourceDate.addEventListener('change', () => {
    if (!sourceDate.value) return;
    date = sourceDate.value;
    targetDate = null;
    load();
  });

  targetExactDate.addEventListener('change', () => {
    if (targetExactDate.value) {
      targetDate = targetExactDate.value;
      renderTargetDays();
      renderSummary();
    }
  });

  [fromTime, toTime, targetTime, shiftMinutes].forEach((input) => {
    input.addEventListener('input', () => {
      renderAffected();
      renderSummary();
    });
  });

  if (window.MedLinkStaffShortcuts) {
    window.MedLinkStaffShortcuts.bind({ escape: '/staff/schedule?date=' + date });
  }

  sourceDate.value = date;
  targetExactDate.min = Api.shiftDate(date, 1);

  Api.templates()
    .then((res) => {
      templates = (res.data && res.data.items) || [];
      return load();
    })
    .catch((error) => Ui.toastError(error));
})();
