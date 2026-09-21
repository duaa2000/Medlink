/**
 * Postponement (selection-driven), STAFF_API_DOCS.md §7.7.
 *
 * No mode switch in the UI. Staff build the set of appointments to postpone
 * by checking rows directly in the "المرضى المتأثرون" list; `mode` is derived
 * from that selection when the payload is built — one checked appointment is
 * `single`, more than one is `group` — never from a toggle. Whatever is
 * checked must form one unbroken run in that day's eligible appointments
 * (contiguousGroupRun()); a gap disables submission rather than being
 * silently widened into a wider from_time/to_time range.
 *
 * The wire shapes this derived `mode` still produces, by destination:
 *
 *   single  + same day    visit_id, target_time
 *   single  + other day   visit_id, target_session_id, optional target_time
 *   group   + same day    from_time, optional to_time, shift_minutes
 *   group   + other day   from_time, optional to_time, target_session_id, optional target_time
 *
 * Target time, by destination: a different-day move (either size) offers the
 * "specify a time, or let the system place it" toggle copied from the
 * add-patient screen (mlPostponeTimeToggle/mlPostponeTimeSection) — off by
 * default, in which case target_time is left out of the payload entirely so
 * the target session's own placement decides. A same-day single move keeps
 * its own plain, required #mlTargetTime input with no toggle: there is no
 * approved same-day, no-time-given placement rule for a single postponement.
 * PostponeSessionRequest::rules() requires target_time there (target_session_id
 * absent, mode single) and PostponementService::moveWithinTheDay() has no
 * fallback for a null one — adding a toggle to that case would need a backend
 * decision this change does not have (CLAUDE.md §7). A same-day group move is
 * untouched — it uses a uniform delay, not a discrete time, so no toggle
 * applies to it either.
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

  const targetOtherDay = document.getElementById('mlTargetOtherDay');
  const targetSameDay = document.getElementById('mlTargetSameDay');

  const sourceDate = document.getElementById('mlSourceDate');
  const sourceSummary = document.getElementById('mlSourceSummary');

  const sameDayTargetTime = document.getElementById('mlSameDayTargetTime');
  const targetTime = document.getElementById('mlTargetTime');
  const groupShift = document.getElementById('mlGroupShift');
  const shiftMinutes = document.getElementById('mlShiftMinutes');

  const otherDayFields = document.getElementById('mlOtherDayFields');
  const targetDayGrid = document.getElementById('mlTargetDayGrid');
  const targetExactDate = document.getElementById('mlTargetExactDate');

  const otherDayTimeField = document.getElementById('mlOtherDayTimeField');
  const postponeTimeToggle = document.getElementById('mlPostponeTimeToggle');
  const postponeTimeSection = document.getElementById('mlPostponeTimeSection');
  const postponeSlotGrid = document.getElementById('mlPostponeSlotGrid');
  const postponeExactTime = document.getElementById('mlPostponeExactTime');
  const postponeNoTimeHint = document.getElementById('mlPostponeNoTimeHint');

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
  let differentDay = true;
  let templates = [];
  let session = null;
  let visits = [];
  let targetDate = null;
  let submitting = false;
  /** Ids of the appointments checked in the "المرضى المتأثرون" list. */
  let selectedIds = new Set();
  /** The `?visit=` pre-check is applied once, the first time it loads. */
  let visitPreselectionApplied = false;
  /** The target day's own session, loaded once a target date is chosen — for
   *  the different-day "specify a time" slot grid only. */
  let targetSession = null;
  /** The clinic's standard appointment duration, for that same slot grid. */
  let duration = 15;
  /** The time picked in the different-day toggle's slot grid or manual input. */
  let otherDaySelectedTime = null;

  /* --------------------------------------------------------- helpers */

  function templateFor(day) {
    const weekday = WEEKDAYS[new Date(day + 'T00:00:00').getDay()];
    return templates.find((entry) => entry.day_of_week === weekday) || null;
  }

  /** The appointments that may be picked, in queue order. */
  function eligibleVisits() {
    return visits.filter((visit) => !Ui.isTerminal(visit.status) && visit.expected_time);
  }

  /**
   * The checked appointments, only if they form one unbroken run in the
   * eligible list — i.e. no unchecked eligible appointment sits between two
   * checked ones. `null` when nothing is checked or the pick has a gap: a
   * gap has no from_time/to_time range that reproduces it (§7.7), so it must
   * never be silently rounded up to a wider range than what was checked. A
   * single checked row trivially satisfies this.
   */
  function contiguousGroupRun() {
    const eligible = eligibleVisits();
    const indices = [];
    eligible.forEach((visit, index) => {
      if (selectedIds.has(visit.id)) indices.push(index);
    });
    if (!indices.length) return null;

    const min = Math.min(...indices);
    const max = Math.max(...indices);
    if (max - min + 1 !== indices.length) return null;

    return eligible.slice(min, max + 1);
  }

  /** expected_time's clock reading in the clinic's own timezone, as "HH:MM". */
  function clockOf(visit) {
    return new Date(visit.expected_time).toLocaleTimeString('en-GB', {
      hour: '2-digit', minute: '2-digit', hour12: false, timeZone: Api.timezone,
    });
  }

  /* --------------------------------------------------------- rendering */

  /**
   * The one list that is both the preview and the selection control: every
   * eligible appointment of the source day, each a checkbox row. Rebuilt
   * only when the underlying set of appointments changes (load, date
   * change) — a checkbox's own change handler calls renderSummary() alone,
   * so ticking a box never rebuilds the row it lives on.
   */
  function renderAffectedList() {
    const eligible = eligibleVisits();
    affectedList.textContent = '';

    if (!eligible.length) {
      affectedList.appendChild(Ui.emptyState('group_off', 'لا مواعيد متاحة للتأجيل',
        'لا مواعيد قابلة للتأجيل في هذا اليوم.'));
      return;
    }

    eligible.forEach((visit) => {
      const row = Ui.el('label', 'ml-affected-row');

      const checkbox = document.createElement('input');
      checkbox.type = 'checkbox';
      checkbox.className = 'form-check-input flex-shrink-0';
      checkbox.setAttribute('aria-label', 'تحديد موعد '
        + (visit.attendee_name || (visit.patient && visit.patient.full_name) || ''));
      checkbox.checked = selectedIds.has(visit.id);
      checkbox.addEventListener('change', () => {
        if (checkbox.checked) selectedIds.add(visit.id);
        else selectedIds.delete(visit.id);
        renderSummary();
      });
      row.appendChild(checkbox);

      row.appendChild(Ui.queueNumber(visit, true));
      row.appendChild(Ui.el('span', 'flex-fill fw-bold text-truncate',
        visit.attendee_name || (visit.patient && visit.patient.full_name) || '—'));
      row.appendChild(Ui.el('span', 'ml-cell-time', Api.formatTime(visit.expected_time) || '—'));
      affectedList.appendChild(row);
    });
  }

  function renderDestination() {
    targetOtherDay.setAttribute('aria-pressed', String(differentDay));
    targetSameDay.setAttribute('aria-pressed', String(!differentDay));
    targetOtherDay.className = 'btn flex-fill ' + (differentDay ? 'ml-btn-primary' : 'ml-btn-outline');
    targetSameDay.className = 'btn flex-fill ' + (differentDay ? 'ml-btn-outline' : 'ml-btn-primary');

    otherDayFields.hidden = !differentDay;

    const run = contiguousGroupRun();
    const isGroup = Boolean(run && run.length > 1);

    // Exactly one of the three is ever shown: same-day single keeps its
    // plain required input; same-day group uses the uniform delay; any
    // different-day pick, either size, gets the specify-or-nearest toggle.
    sameDayTargetTime.hidden = differentDay || isGroup;
    groupShift.hidden = differentDay || !isGroup;
    otherDayTimeField.hidden = !differentDay;
  }

  /**
   * The different-day "specify a time" slot grid, scoped to whatever session
   * the currently chosen target date resolves to. Mirrors add-patient.js's
   * renderSlots() through the shared Ui.renderSlotGrid() helper.
   */
  function renderPostponeSlots() {
    Ui.renderSlotGrid(postponeSlotGrid, {
      session: targetSession,
      duration,
      selected: otherDaySelectedTime,
      onSelect: (clock) => {
        otherDaySelectedTime = clock;
        postponeExactTime.value = clock;
        renderPostponeSlots();
        renderSummary();
      },
    });
  }

  /** Mirrors add-patient.js's renderTimeSection() for the same toggle. */
  function renderPostponeTimeToggle() {
    const on = postponeTimeToggle.checked;
    postponeTimeSection.hidden = !on;
    postponeNoTimeHint.hidden = on;
    if (!on) {
      otherDaySelectedTime = null;
      postponeExactTime.value = '';
    }
    renderSummary();
  }

  function renderTargetDays() {
    targetDayGrid.textContent = '';

    // A target must be strictly later than the source (§7.7), so the strip
    // starts the day after it. Kept only where the weekly templates schedule
    // a working day — a closed day earns no button at all rather than a
    // disabled "مغلق" one.
    const days = [];
    for (let offset = 1; offset <= 6; offset += 1) {
      const day = Api.shiftDate(date, offset);
      if (templateFor(day)) days.push(day);
    }

    if (!days.length) {
      targetDayGrid.appendChild(Ui.emptyState('event_busy', 'لا أيام دوام ضمن الأسبوع القادم',
        'استخدم «أو تاريخ آخر» لاختيار يوم لاحق.'));
      return;
    }

    days.forEach((day) => {
      const button = Ui.el('button', 'ml-day');
      button.type = 'button';
      button.setAttribute('aria-pressed', String(day === targetDate));

      button.appendChild(Ui.el('strong', null,
        new Date(day + 'T00:00:00').toLocaleDateString('ar-SY', { weekday: 'long' })));
      button.appendChild(Ui.el('span', null,
        new Date(day + 'T00:00:00').toLocaleDateString('ar-SY', { day: 'numeric', month: 'long' })));

      button.addEventListener('click', () => {
        targetDate = day;
        renderTargetDays();
        renderSummary();
        loadTargetSession();
      });
      targetDayGrid.appendChild(button);
    });
  }

  function renderSummary() {
    const label = Api.formatLongDate(date) || date;
    topbarDate.textContent = label;
    if (sourceDate.value !== date) sourceDate.value = date;

    const remaining = visits.filter((visit) => !Ui.isTerminal(visit.status)).length;
    sourceSummary.textContent = session ? remaining + ' موعد متبقٍ' : 'لا دوام في هذا اليوم';
    topbarCount.textContent = session ? remaining + ' موعد متبقٍ' : '';

    const run = contiguousGroupRun();
    affectedCount.textContent = String(selectedIds.size);
    submitLabel.textContent = selectedIds.size > 1 ? 'تأجيل الـ' + selectedIds.size + ' مواعيد' : 'تأجيل الموعد';

    renderDestination();

    let blocker = null;
    if (!session) blocker = 'لا دوام في هذا اليوم.';
    else if (!selectedIds.size) blocker = 'اختر المواعيد المراد تأجيلها.';
    else if (!run) blocker = 'يجب أن تكون المواعيد المحددة متتالية في القائمة دون ترك موعد بينها غير محدد.';
    else if (differentDay && !targetDate) blocker = 'اختر اليوم الجديد.';
    else if (!differentDay && run.length === 1 && !targetTime.value) blocker = 'اختر الوقت الجديد.';
    else if (!differentDay && run.length > 1 && !(Number(shiftMinutes.value) > 0)) blocker = 'أدخل عدد الدقائق.';

    hint.textContent = blocker || '';
    submit.disabled = submitting || Boolean(blocker);
  }

  function render() {
    renderDestination();
    renderTargetDays();
    renderAffectedList();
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

        if (requestedVisitId && !visitPreselectionApplied) {
          const target = visits.find((visit) => visit.id === requestedVisitId);
          if (target) selectedIds.add(target.id);
          visitPreselectionApplied = true;
        }

        render();
      })
      .catch((error) => {
        if (error.status === 404) {
          session = null;
          visits = [];
          render();
          return;
        }
        Ui.toastError(error);
      });
  }

  /**
   * The target day's own session, for the different-day "specify a time"
   * slot grid only — mirrors add-patient.js's loadSession(). Not needed for
   * the request itself: resolveTargetSession() (below) re-resolves it at
   * submit time regardless, same as before this change.
   */
  function loadTargetSession() {
    targetSession = null;
    otherDaySelectedTime = null;
    postponeExactTime.value = '';
    renderPostponeSlots();
    renderSummary();

    if (!targetDate) return Promise.resolve();

    return Api.sessionByDate(targetDate)
      .then((res) => {
        targetSession = res.data;
        renderPostponeSlots();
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

  /** Mirrors add-patient.js's loadSettings(). */
  function loadDuration() {
    return Api.settings().then((res) => {
      duration = res.data.standard_appointment_duration_minutes || 15;
    }).catch(() => {
      // A missing duration only affects the slot-grid shortcuts; the manual
      // time input and the server's own placement are unaffected.
    });
  }

  /* --------------------------------------------------------- submit */

  function basePayload() {
    const run = contiguousGroupRun();
    const isGroup = run.length > 1;
    const body = { mode: isGroup ? 'group' : 'single' };

    if (isGroup) {
      // The endpoint still selects a group by a from_time/to_time range
      // (§7.7); this converts the checked, contiguous run into the
      // equivalent range so the server matches exactly what was checked and
      // nothing else.
      body.from_time = clockOf(run[0]);
      body.to_time = clockOf(run[run.length - 1]);
    } else {
      body.visit_id = run[0].id;
    }

    if (differentDay) {
      // target_session_id is added by the caller, once the target date has
      // been resolved to a session id. Optional in both shapes here — the
      // toggle being off means "let the target's own placement decide," so
      // target_time is left out entirely rather than sent empty.
      if (postponeTimeToggle.checked && otherDaySelectedTime) body.target_time = otherDaySelectedTime;
    } else if (isGroup) {
      body.shift_minutes = Number(shiftMinutes.value);
    } else {
      body.target_time = targetTime.value;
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

  targetOtherDay.addEventListener('click', () => { differentDay = true; render(); });
  targetSameDay.addEventListener('click', () => { differentDay = false; render(); });

  sourceDate.addEventListener('change', () => {
    if (!sourceDate.value) return;
    date = sourceDate.value;
    targetDate = null;
    // A new day means an entirely different set of appointments to pick from.
    selectedIds = new Set();
    loadTargetSession();
    load();
  });

  targetExactDate.addEventListener('change', () => {
    if (targetExactDate.value) {
      targetDate = targetExactDate.value;
      renderTargetDays();
      renderSummary();
      loadTargetSession();
    }
  });

  [targetTime, shiftMinutes].forEach((input) => {
    input.addEventListener('input', () => {
      renderSummary();
    });
  });

  postponeTimeToggle.addEventListener('change', renderPostponeTimeToggle);

  postponeExactTime.addEventListener('change', () => {
    otherDaySelectedTime = postponeExactTime.value || null;
    renderPostponeSlots();
    renderSummary();
  });

  if (window.MedLinkStaffShortcuts) {
    window.MedLinkStaffShortcuts.bind({ escape: '/staff/schedule?date=' + date });
  }

  sourceDate.value = date;
  targetExactDate.min = Api.shiftDate(date, 1);

  loadDuration()
    .then(() => Api.templates())
    .then((res) => {
      templates = (res.data && res.data.items) || [];
      return load();
    })
    .catch((error) => Ui.toastError(error));
})();
