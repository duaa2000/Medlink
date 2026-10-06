/**
 * Postponement (selection-driven), STAFF_API_DOCS.md §7.7.
 *
 * No mode switch in the UI. Staff build the set of appointments to postpone
 * by checking rows directly in the "المحدَّد للتأجيل" list; `mode` is derived
 * from that selection when the payload is built — one checked appointment is
 * `single`, more than one is `group` — never from a toggle. Whatever is
 * checked must form one unbroken run in that day's eligible appointments
 * (contiguousGroupRun()); a gap disables submission rather than being
 * silently widened into a wider from_time/to_time range.
 *
 * There is also no same-day/other-day toggle. The destination is picked with
 * the same day-grid + manual-date pattern add-patient.js uses
 * (Ui.renderDayGrid()), except the grid's first button is the source day
 * itself. Whether the request ends up same-day or different-day is derived
 * purely from whether the picked date equals the source day — never from a
 * separate switch the two could disagree with.
 *
 * The wire shapes this derived `mode` and `sameDay` produce, by destination:
 *
 *   single  + same day    visit_id, target_time
 *   single  + other day   visit_id, target_session_id, optional target_time
 *   group   + same day    from_time, optional to_time, shift_minutes
 *   group   + other day   from_time, optional to_time, target_session_id, optional target_time
 *
 * Target time, by destination:
 *
 *   - Same day + single: a plain required #mlTargetTime input. There is no
 *     approved same-day, no-time-given placement rule for a single
 *     postponement — PostponeSessionRequest::rules() requires target_time
 *     there and PostponementService::moveWithinTheDay() has no fallback for
 *     a null one. Adding a toggle to this case would need a backend
 *     decision this change does not have (CLAUDE.md §7).
 *   - Same day + group: ONE time input (#mlGroupFirstTimeInput), described
 *     as the *first selected appointment's* new time. The backend still
 *     only understands a uniform `shift_minutes` offset (unchanged), so this
 *     picked time is converted client-side into that offset against the
 *     first selected appointment's own currently published expected_time —
 *     see computeShiftMinutes(). The server's own min:1 "never earlier"
 *     validation remains the authoritative backstop; a non-positive result
 *     is also refused here before the request is even sent.
 *   - Different day (either size): the "specify a time, or let the system
 *     place it" toggle copied from the add-patient screen
 *     (mlPostponeTimeToggle/mlPostponeTimeSection) — off by default, in
 *     which case target_time is left out of the payload entirely so the
 *     target session's own placement decides. When on, the time is a plain
 *     typed #mlPostponeExactTime input — no slot-grid of shortcuts here.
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

  const sourceDate = document.getElementById('mlSourceDate');
  const sourceSummary = document.getElementById('mlSourceSummary');

  const targetDayGrid = document.getElementById('mlTargetDayGrid');
  const targetExactDate = document.getElementById('mlTargetExactDate');
  const selectedSessionInfo = document.getElementById('mlSelectedSessionInfo');

  const sameDayTargetTime = document.getElementById('mlSameDayTargetTime');
  const targetTime = document.getElementById('mlTargetTime');

  const groupFirstTime = document.getElementById('mlGroupFirstTime');
  const groupFirstTimeInput = document.getElementById('mlGroupFirstTimeInput');
  const groupShiftPreview = document.getElementById('mlGroupShiftPreview');

  const otherDayTimeField = document.getElementById('mlOtherDayTimeField');
  const postponeTimeToggle = document.getElementById('mlPostponeTimeToggle');
  const postponeTimeSection = document.getElementById('mlPostponeTimeSection');
  const postponeExactTime = document.getElementById('mlPostponeExactTime');
  const postponeNoTimeHint = document.getElementById('mlPostponeNoTimeHint');

  const affectedList = document.getElementById('mlAffectedList');
  const affectedCount = document.getElementById('mlAffectedCount');
  const submit = document.getElementById('mlPostponeSubmit');
  const submitLabel = document.getElementById('mlPostponeSubmitLabel');
  const hint = document.getElementById('mlPostponeHint');

  const topbarDate = document.getElementById('mlTopbarDate');
  const topbarCount = document.getElementById('mlTopbarCount');

  const params = new URLSearchParams(window.location.search);
  const requestedVisitId = params.get('visit') ? Number(params.get('visit')) : null;

  let date = params.get('date') || Api.clinicToday();
  let templates = [];
  let session = null;
  let visits = [];
  /** The chosen destination date, or null until one is picked. */
  let targetDate = null;
  let submitting = false;
  /** Ids of the appointments checked in the "المحدَّد للتأجيل" list. */
  let selectedIds = new Set();
  /** The `?visit=` pre-check is applied once, the first time it loads. */
  let visitPreselectionApplied = false;
  /** The target day's own session, loaded once a target date is chosen — for
   *  the different-day panel's session-hours summary line only. */
  let targetSession = null;
  /** The time typed in the different-day toggle's plain time input. */
  let otherDaySelectedTime = null;

  /* --------------------------------------------------------- helpers */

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

  /** true once a destination has been picked and it is the source day itself. */
  function isSameDay() {
    return targetDate !== null && targetDate === date;
  }

  /** true once a destination has been picked and it differs from the source day. */
  function isDifferentDay() {
    return targetDate !== null && targetDate !== date;
  }

  /**
   * The shift, in whole minutes, between the first selected appointment's
   * currently published expected_time and the time picked in
   * #mlGroupFirstTimeInput. `null` when there is nothing to compute from yet
   * (no run, or no time picked) — distinct from a computed value that is
   * not positive, which callers must reject rather than send.
   */
  function computeShiftMinutes() {
    const run = contiguousGroupRun();
    if (!run || !groupFirstTimeInput.value) return null;

    const publishedMinutes = Api.minutesOfDay(clockOf(run[0]));
    const pickedMinutes = Api.minutesOfDay(groupFirstTimeInput.value);
    if (publishedMinutes === null || pickedMinutes === null) return null;

    return pickedMinutes - publishedMinutes;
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

  /**
   * Exactly one of the three time inputs is ever shown, decided by the
   * chosen destination and the derived mode: same-day single keeps its
   * plain required input; same-day group asks for the first appointment's
   * new time; any different-day pick, either size, gets the
   * specify-or-nearest toggle. Nothing is shown until a destination date is
   * actually picked.
   */
  function renderTimeSection() {
    const run = contiguousGroupRun();
    const isGroup = Boolean(run && run.length > 1);
    const sameDay = isSameDay();
    const differentDay = isDifferentDay();

    sameDayTargetTime.hidden = !(sameDay && !isGroup);
    groupFirstTime.hidden = !(sameDay && isGroup);
    otherDayTimeField.hidden = !differentDay;

    if (sameDay && isGroup) {
      const shift = computeShiftMinutes();
      groupShiftPreview.textContent = groupFirstTimeInput.value
        ? (shift !== null && shift > 0
          ? 'سيتأخر كل موعد محدَّد ' + shift + ' دقيقة.'
          : 'الوقت الجديد يجب أن يكون بعد الوقت المتوقع الحالي لأول موعد محدَّد.')
        : '';
    }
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

  /**
   * The destination day-grid, shared with add-patient.js via
   * Ui.renderDayGrid(). Offset 0 is the source day itself — picking it is a
   * same-day move — so the grid starts at the source day, not the day after
   * it, and there is no separate same-day/other-day switch.
   */
  function renderTargetDays() {
    Ui.renderDayGrid(targetDayGrid, {
      templates,
      fromDate: date,
      selected: targetDate,
      zeroLabel: 'نفس اليوم',
      emptyTitle: 'لا أيام دوام ضمن الأسبوع القادم',
      emptyBody: 'استخدم «أو تاريخ آخر» لاختيار يوم لاحق.',
      onSelect: (day) => {
        targetDate = day;
        renderTargetDays();
        renderSummary();
        loadTargetSession();
      },
    });
  }

  function renderSummary() {
    const label = Api.formatLongDate(date) || date;
    topbarDate.textContent = label;
    if (sourceDate.value !== date) sourceDate.value = date;

    const remaining = visits.filter((visit) => !Ui.isTerminal(visit.status)).length;
    sourceSummary.textContent = session ? remaining + ' موعد متبقٍ' : 'لا دوام في هذا اليوم';
    topbarCount.textContent = session ? remaining + ' موعد متبقٍ' : '';

    selectedSessionInfo.textContent = isSameDay()
      ? 'نفس اليوم'
      : (targetSession ? Api.formatClockTime(targetSession.start_time) + ' — ' + Api.formatClockTime(targetSession.end_time) : '');

    const run = contiguousGroupRun();
    const isGroup = Boolean(run && run.length > 1);
    affectedCount.textContent = String(selectedIds.size);
    submitLabel.textContent = selectedIds.size > 1 ? 'تأجيل الـ' + selectedIds.size + ' مواعيد' : 'تأجيل الموعد';

    renderTimeSection();

    let blocker = null;
    if (!session) blocker = 'لا دوام في هذا اليوم.';
    else if (!selectedIds.size) blocker = 'اختر المواعيد المراد تأجيلها.';
    else if (!run) blocker = 'يجب أن تكون المواعيد المحددة متتالية في القائمة دون ترك موعد بينها غير محدد.';
    else if (!targetDate) blocker = 'اختر اليوم الجديد.';
    else if (isSameDay() && !isGroup && !targetTime.value) blocker = 'اختر الوقت الجديد.';
    else if (isSameDay() && isGroup) {
      if (!groupFirstTimeInput.value) blocker = 'اختر الوقت الجديد لأول موعد محدَّد.';
      else {
        const shift = computeShiftMinutes();
        if (shift === null || shift < 1) blocker = 'الوقت الجديد يجب أن يكون بعد الوقت المتوقع الحالي لأول موعد محدَّد.';
      }
    }

    hint.textContent = blocker || '';
    submit.disabled = submitting || Boolean(blocker);
  }

  function render() {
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
   * The target day's own session, for the different-day panel's
   * session-hours summary line only. Not needed for a same-day pick, and not
   * needed for the request itself: resolveTargetSession() (below) re-resolves
   * it at submit time regardless.
   */
  function loadTargetSession() {
    targetSession = null;
    otherDaySelectedTime = null;
    postponeExactTime.value = '';
    renderSummary();

    if (!targetDate || isSameDay()) return Promise.resolve();

    return Api.sessionByDate(targetDate)
      .then((res) => {
        targetSession = res.data;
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

    if (isSameDay()) {
      if (isGroup) {
        // Computed here, not entered directly — see computeShiftMinutes()'s
        // docblock and this screen's header comment.
        body.shift_minutes = computeShiftMinutes();
      } else {
        body.target_time = targetTime.value;
      }
    } else {
      // target_session_id is added by the caller, once the target date has
      // been resolved to a session id. Optional here — the toggle being off
      // means "let the target's own placement decide," so target_time is
      // left out entirely rather than sent empty.
      if (postponeTimeToggle.checked && otherDaySelectedTime) body.target_time = otherDaySelectedTime;
    }

    return body;
  }

  /** Resolving the target by date materializes its session, which is correct
   *  here: we are about to book into it. */
  function resolveTargetSession() {
    if (isSameDay()) return Promise.resolve(null);
    return Api.sessionByDate(targetDate).then((res) => res.data.id);
  }

  function send(body, key) {
    return Api.postpone(session.id, body, key)
      .then((res) => {
        const count = res.data.affected_count;
        Ui.toast(res.message || ('تم تأجيل ' + count + (count === 1 ? ' موعد.' : ' مواعيد.')));
        // Every moved appointment has a new identity in the target; holding
        // the old ids would be wrong, so the screen reloads from the server.
        window.location.href = '/staff/schedule?date=' + (isSameDay() ? date : targetDate);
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

        // Spec §8.4-§8.5: the placement differs from the requested time.
        // Same pattern as the add-patient screen: show the server's own
        // wording, and confirm only the outcome that was shown.
        if (error.status === 409 && error.code === 'POSTPONE_SCHEDULE_DRIFT_CONFIRMATION_REQUIRED') {
          return Ui.confirmPlacement(error.message).then((confirmed) => {
            if (!confirmed) return null;
            return send(Object.assign({}, body, {
              confirm_schedule_drift: true,
              confirmed_placement_time: error.details.placement_time,
            }), key);
          });
        }

        // §7.7 — a different-day move creates a real Advance booking in the
        // target, which may exceed that day's Advance quota.
        if (error.status === 409 && error.code === 'ADVANCE_QUOTA_CONFIRMATION_REQUIRED') {
          return Ui.confirmAdvanceQuota(error.message).then((confirmed) => {
            if (!confirmed) return null;
            return send(Object.assign({}, body, { confirm_advance_quota: true }), key);
          });
        }

        // §11a.3 rejection 1: the patient already holds a real promise
        // (published_expected_time) and the requested time cannot clear it.
        // Same pattern as dashboard.js's CURRENT_PATIENT_EXISTS handling —
        // read error.details and tell staff the exact time to retry against,
        // rather than falling through to the generic toast below.
        if (error.status === 409 && error.code === 'POSTPONE_WOULD_MOVE_EARLIER' && error.details) {
          const publishedTime = Api.formatTime(error.details.published_expected_time);
          Ui.toast(
            'هذا المريض موعود له بالفعل الساعة ' + (publishedTime || '—')
              + '. الرجاء اختيار وقت لاحق لهذا الموعد.',
            'error',
          );
          return null;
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
        if (!isSameDay()) body.target_session_id = targetSessionId;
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

  [targetTime, groupFirstTimeInput].forEach((input) => {
    input.addEventListener('input', () => {
      renderSummary();
    });
  });

  postponeTimeToggle.addEventListener('change', renderPostponeTimeToggle);

  postponeExactTime.addEventListener('change', () => {
    otherDaySelectedTime = postponeExactTime.value || null;
    renderSummary();
  });

  if (window.MedLinkStaffShortcuts) {
    window.MedLinkStaffShortcuts.bind({ escape: '/staff/schedule?date=' + date });
  }

  sourceDate.value = date;
  // A destination may be the source day itself now, so the manual fallback's
  // floor is the source day, not the day after it.
  targetExactDate.min = date;

  Api.templates()
    .then((res) => {
      templates = (res.data && res.data.items) || [];
      return load();
    })
    .catch((error) => Ui.toastError(error));
})();
