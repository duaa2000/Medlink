/**
 * Today's queue (designs 1b, 1c, 1d).
 *
 * Reads GET /staff/api/sessions/by-date/{today} and
 * GET /staff/api/sessions/{id}/visits, and renders whichever of the four
 * states the payload describes. Nothing here decides a state from the clock:
 * `can_start` says whether Start would be accepted, and `is_started` is the
 * only signal that examinations have begun (STAFF_API_DOCS.md §7.8).
 *
 * Every mutation is a request whose response is discarded in favour of a
 * refresh, so the screen always shows server state rather than an optimistic
 * guess at it.
 */
(function () {
  'use strict';

  const Api = window.MedLinkStaffApi;
  const Ui = window.MedLinkStaffUi;

  const empty = document.getElementById('mlDashboardEmpty');
  const emptyBody = document.getElementById('mlDashboardEmptyBody');
  const startBanner = document.getElementById('mlStartBanner');
  const startSub = document.getElementById('mlStartSub');
  const startButton = document.getElementById('mlStartButton');
  const startHint = document.getElementById('mlStartHint');
  const nowCard = document.getElementById('mlNowCard');
  const roomFreeCard = document.getElementById('mlRoomFreeCard');
  const queueCard = document.getElementById('mlQueueCard');
  const queueBody = document.getElementById('mlQueueBody');
  const queueNext = document.getElementById('mlQueueNext');
  const summaryRow = document.getElementById('mlSummaryRow');
  const sessionControls = document.getElementById('mlSessionControls');
  const pauseButton = document.getElementById('mlPauseButton');
  const pauseIcon = document.getElementById('mlPauseIcon');
  const pauseLabel = document.getElementById('mlPauseLabel');
  const searchInput = document.getElementById('mlQueueSearch');

  const topbarDate = document.getElementById('mlTopbarDate');
  const topbarCount = document.getElementById('mlTopbarCount');
  const sessionChip = document.getElementById('mlSessionChip');
  const sessionChipText = document.getElementById('mlSessionChipText');

  const today = Api.clinicToday();

  let session = null;
  let visits = [];
  let filter = '';
  /** Guards the mutating buttons while a request is in flight. */
  let busy = false;

  function show(node, visible) {
    if (node) node.hidden = !visible;
  }

  function currentVisit() {
    return visits.find((visit) => visit.status === 'in_progress') || null;
  }

  function nextVisit() {
    return visits.find((visit) => visit.status === 'booked' || visit.status === 'deferred' || visit.status === 'called') || null;
  }

  /* --------------------------------------------------------- rendering */

  function renderTopbar() {
    topbarDate.textContent = Api.formatLongDate(today) || '—';

    if (!session) {
      topbarCount.textContent = '';
      show(sessionChip, false);
      return;
    }

    const total = session.capacity ? session.capacity.booked_count : visits.length;
    const remaining = visits.filter((visit) => !Ui.isTerminal(visit.status)).length;
    topbarCount.textContent = session.is_started
      ? total + ' موعد · ' + remaining + ' متبقٍ'
      : total + ' موعد';

    // Spec §12.3a: while the planned start has passed and nobody has pressed
    // Start, `delay_minutes` already accrues on every fetched session payload
    // (SessionVisitResource). Since §12.2b Decision A (2026-09-21) the same
    // live figure also reaches each appointment's own `expected_time`, so
    // this chip is no longer the only place it is visible — it remains the
    // session-level summary that tells staff at a glance why the whole queue
    // has moved, rather than leaving them to infer it per row.
    const preStartDelay = !session.is_started && session.status !== 'paused' && session.delay_minutes > 0;

    show(sessionChip, session.is_started || session.status === 'paused' || preStartDelay);
    if (sessionChipText) {
      sessionChipText.textContent = session.status === 'paused'
        ? 'الاستقبال متوقف مؤقتاً'
        : preStartDelay
          ? 'لم تبدأ الجلسة بعد — متأخرة ' + session.delay_minutes + ' دقيقة'
          : 'جلسة استقبال جارية';
    }
  }

  function renderEmpty(title, body) {
    Ui.replaceChildren(emptyBody, null);
    const state = Ui.emptyState('group_off', title, body);

    const actions = Ui.el('div', 'd-flex gap-2 flex-wrap justify-content-center pt-3');
    const add = Ui.el('a', 'btn ml-btn-primary', 'إضافة مريض زائر');
    add.href = '/staff/patients/add';
    actions.appendChild(add);
    const schedule = Ui.el('a', 'btn ml-btn-outline', 'مراجعة مواعيد الغد');
    schedule.href = '/staff/schedule?date=' + Api.shiftDate(today, 1);
    actions.appendChild(schedule);
    state.appendChild(actions);

    emptyBody.appendChild(state);

    show(empty, true);
    show(startBanner, false);
    show(roomFreeCard, false);
    show(nowCard, false);
    show(queueCard, false);
    show(summaryRow, false);
  }

  /**
   * Total booked vs. already-examined, for the summary strip near the top of
   * the page. `booked_count` is the same capacity figure the topbar count
   * uses; the completed count is read straight from the already-fetched
   * visits list rather than a new endpoint field.
   */
  function renderSummary() {
    if (!summaryRow) return;
    Ui.replaceChildren(summaryRow, null);

    const total = session.capacity ? session.capacity.booked_count : visits.length;
    const completed = visits.filter((visit) => visit.status === 'completed').length;

    summaryRow.appendChild(Ui.figure('إجمالي المواعيد', total));
    summaryRow.appendChild(Ui.figure('تمت معاينتهم', completed));

    show(summaryRow, true);
  }

  function renderStartBanner() {
    const waiting = visits.filter((visit) => visit.status === 'booked').length;
    const first = visits[0];
    const firstTime = first ? Api.formatTime(first.expected_time) : null;

    startSub.textContent = waiting + ' مريض بانتظار بدء الاستقبال'
      + (firstTime ? ' — أول موعد ' + firstTime : '');

    // can_start is the server's own answer to "would Start be accepted right
    // now" (open, not started, past the planned start). The button follows it
    // rather than comparing times here.
    startButton.disabled = !session.can_start || busy;

    if (!session.can_start) {
      startHint.textContent = 'يبدأ الاستقبال من الساعة '
        + (Api.formatClockTime(session.start_time) || '') + '.';
      show(startHint, true);
    } else {
      show(startHint, false);
    }

    show(startBanner, true);
  }

  function renderNowCard(visit) {
    document.getElementById('mlNowNumber').textContent =
      visit.queue_number === null || visit.queue_number === undefined ? '—' : String(visit.queue_number);
    document.getElementById('mlNowName').textContent =
      visit.attendee_name || (visit.patient && visit.patient.full_name) || '—';
    document.getElementById('mlNowPhone').textContent = (visit.patient && visit.patient.phone) || '';

    const expected = Api.formatTime(visit.expected_time);
    document.getElementById('mlNowExpected').textContent = expected ? 'وقت الموعد ' + expected : '';

    const started = visit.started_at ? Api.formatTime(visit.started_at) : null;
    document.getElementById('mlNowSince').textContent = started ? 'داخل الغرفة منذ ' + started : '';

    document.getElementById('mlNowPostponeLink').href =
      '/staff/postpone?visit=' + visit.id + '&date=' + today;

    show(nowCard, true);
  }

  /**
   * Row actions.
   *
   * "Examine now" is offered on every waiting appointment, whatever state the
   * session is in. Whether the doctor has arrived or intake is paused is the
   * server's call, not the browser's: it answers with a confirmation that
   * starts or resumes the session together with the examination
   * (examineNow() below), so there is no dead, disabled button to explain.
   * Cancelling and postponing are reception work and never depend on the
   * doctor being in the room.
   */
  function actionsFor(visit) {
    if (Ui.isTerminal(visit.status)) return [];

    const actions = [];

    // There is no "call" step: any waiting, late, or (legacy) called patient
    // may be examined directly, in or out of turn — staff decide, not the
    // system. The visit already `in_progress` is shown on the current-patient
    // card instead of here.
    if (visit.status === 'booked' || visit.status === 'called' || visit.status === 'deferred') {
      actions.push({
        label: 'معاينة الآن',
        icon: 'login',
        variant: '',
        disabled: busy,
        onClick: (target) => examineNow(target),
      });
    }

    actions.push({
      label: 'تأجيل',
      icon: 'schedule_send',
      variant: 'plain',
      disabled: busy,
      onClick: (target) => {
        window.location.href = '/staff/postpone?visit=' + target.id + '&date=' + today;
      },
    });

    actions.push({
      label: 'إلغاء',
      icon: 'close',
      variant: 'danger',
      disabled: busy,
      onClick: (target) => cancel(target),
    });

    return actions;
  }

  function matchesFilter(visit) {
    if (!filter) return true;
    const haystack = [
      visit.attendee_name,
      visit.patient && visit.patient.full_name,
      visit.patient && visit.patient.phone,
      visit.queue_number,
    ].filter(Boolean).join(' ').toLowerCase();
    return haystack.indexOf(filter) !== -1;
  }

  /**
   * The live queue shows still-active work only — waiting, late, or in
   * progress. A finished visit (examined, marked as not attended, or
   * cancelled) leaves this list; its record is untouched, it is just no
   * longer live work for staff to act on here.
   */
  function renderQueue() {
    const rows = visits.filter((visit) => !Ui.isTerminal(visit.status)).filter(matchesFilter);

    queueBody.textContent = '';

    if (!rows.length) {
      queueBody.appendChild(Ui.emptyState(
        filter ? 'search_off' : 'group_off',
        filter ? 'لا نتائج مطابقة' : 'لا مواعيد في القائمة'
      ));
    } else {
      rows.forEach((visit) => {
        queueBody.appendChild(Ui.queueRow(visit, {
          actions: actionsFor(visit),
          mutedNumber: Ui.isTerminal(visit.status),
        }));
      });
    }

    const next = nextVisit();
    queueNext.textContent = next
      ? 'التالي: ' + (next.attendee_name || (next.patient && next.patient.full_name) || '')
        + ' — ' + (Api.formatTime(next.expected_time) || '')
      : '';

    show(queueCard, true);
  }

  /**
   * Pause / resume intake, above the current-patient card.
   *
   * Offered only while the session is running (started, and either open or
   * paused): before Start there is nothing to pause, and a finished or
   * cancelled day has nothing to resume. The label follows the server's
   * `status`, never a local toggle, so two devices always agree.
   */
  function renderSessionControls() {
    const running = Boolean(session) && session.is_started
      && (session.status === 'open' || session.status === 'paused');

    show(sessionControls, running);
    if (!running) return;

    const paused = session.status === 'paused';
    pauseIcon.textContent = paused ? 'play_circle' : 'pause_circle';
    pauseLabel.textContent = paused ? 'استئناف الاستقبال' : 'إيقاف الاستقبال مؤقتاً';
    pauseButton.disabled = busy;
  }

  function render() {
    renderTopbar();
    renderSessionControls();

    if (!session) {
      renderEmpty('لا توجد جلسة اليوم', 'لا يوجد دوام مجدول لهذا اليوم في الجدول الأسبوعي للعيادة.');
      return;
    }

    if (!visits.length) {
      renderEmpty('لا يوجد مرضى', 'قائمة الانتظار فارغة حالياً، يمكنك إضافة مريض جديد أو مراجعة المواعيد القادمة.');
      return;
    }

    show(empty, false);

    const current = currentVisit();
    show(startBanner, false);
    show(nowCard, false);
    show(roomFreeCard, false);

    if (session.is_started) {
      if (current) {
        renderNowCard(current);
      } else if (visits.some((visit) => !Ui.isTerminal(visit.status))) {
        // The room is free but nothing was auto-admitted — only "Did not
        // attend" leaves the queue in this state; staff choose who is next.
        show(roomFreeCard, true);
      }
    } else {
      renderStartBanner();
    }

    renderSummary();
    renderQueue();
  }

  /* --------------------------------------------------------- loading */

  function load() {
    return Api.sessionByDate(today)
      .then((res) => {
        session = res.data;
        return Api.sessionVisits(session.id);
      })
      .then((res) => {
        visits = res.data.items || [];
        render();
      })
      .catch((error) => {
        if (error.status === 404) {
          // The weekday is not scheduled at all — not an error to surface.
          session = null;
          visits = [];
          render();
          return;
        }
        Ui.toastError(error);
      });
  }

  /* --------------------------------------------------------- mutations */

  function withBusy(promise) {
    busy = true;
    render();
    return promise
      .catch((error) => {
        Ui.toastError(error);
      })
      .then(() => {
        busy = false;
        return load();
      });
  }

  function setStatus(visit, status) {
    return withBusy(
      Api.updateVisitStatus(visit.id, status).then((res) => {
        Ui.toast(res.message || 'تم تحديث حالة الموعد.');
      })
    );
  }

  /**
   * What the employee must confirm before an examination can go ahead, read
   * from the server's 409, or null when the error is not a confirmation.
   *
   * Two answers exist and they can apply together (a paused session keeps its
   * current patient), so each carries the confirmations it grants and the
   * dialog always names everything confirming will do:
   *
   *  - SESSION_ACTIVATION_REQUIRED: the session has not started or is paused;
   *    confirming starts / resumes it and then examines the patient.
   *  - CURRENT_PATIENT_EXISTS: another patient is in the room; confirming
   *    completes that consultation first.
   */
  function confirmationFor(error) {
    if (error.status !== 409 || !error.details) return null;

    const targetName = (error.details.target_patient && error.details.target_patient.name)
      || 'المريض المحدد';
    const current = error.details.current_patient;
    const currentName = current ? (current.name || 'المريض الحالي') : null;

    if (error.code === 'SESSION_ACTIVATION_REQUIRED') {
      const resuming = error.details.required_action === 'resume';
      const steps = [resuming ? 'ستُستأنف الجلسة' : 'ستبدأ الجلسة الآن'];
      if (currentName) steps.push('وتنتهي معاينة ' + currentName);
      steps.push('ثم تبدأ معاينة ' + targetName + '.');

      return {
        grants: currentName
          ? { confirmSessionActivation: true, confirmEndCurrent: true }
          : { confirmSessionActivation: true },
        dialog: {
          title: resuming ? 'استئناف الجلسة ومعاينة المريض؟' : 'بدء الجلسة ومعاينة المريض؟',
          body: steps.join('، '),
          confirmLabel: resuming ? 'استئناف ومعاينة' : 'بدء ومعاينة',
        },
      };
    }

    if (error.code === 'CURRENT_PATIENT_EXISTS') {
      return {
        grants: { confirmEndCurrent: true },
        dialog: {
          title: 'إنهاء المعاينة الحالية؟',
          body: 'سينهي هذا استشارة ' + (currentName || 'المريض الحالي')
            + ' ويبدأ استشارة ' + targetName + '.',
          confirmLabel: 'تأكيد',
        },
      };
    }

    return null;
  }

  /**
   * One examination request, retried with the confirmations the employee grants.
   * Stops (rethrows) if the server asks again for something already confirmed,
   * so a server-side regression can never trap the screen in a dialog loop.
   */
  function attemptExamination(visit, confirmations) {
    return Api.examineNow(visit.id, confirmations).then((res) => {
      Ui.toast(res.message || 'بدأت معاينة المريض.');
    }).catch((error) => {
      const confirmation = confirmationFor(error);
      const alreadyGranted = confirmation
        && Object.keys(confirmation.grants).every((key) => confirmations[key]);
      if (!confirmation || alreadyGranted) throw error;

      return Ui.dialog(confirmation.dialog).then((confirmed) => {
        if (!confirmed) return null;
        return attemptExamination(visit, Object.assign({}, confirmations, confirmation.grants));
      });
    });
  }

  /**
   * Make `visit` the session's current patient. Replaces the old call step —
   * there is no intermediate status, and nothing here decides who is next; the
   * request itself can target any eligible visit, in or out of turn. Everything
   * the request implies beyond the examination itself (starting or resuming the
   * session, ending the current patient) is named in a dialog first.
   */
  function examineNow(visit) {
    if (busy) return null;

    return withBusy(attemptExamination(visit, {}));
  }

  /**
   * Pause or resume intake (STAFF_API_DOCS.md §7.4). Resuming is the recovery
   * action and goes straight through. Pausing blocks new bookings for everyone
   * and adds the interruption to the delay at resume, so it asks first.
   */
  function toggleIntake() {
    if (!session || busy) return null;

    if (session.status === 'paused') {
      return withBusy(
        Api.resumeSession(session.id).then((res) => {
          Ui.toast(res.message || 'تم استئناف الجلسة.');
        })
      );
    }

    return Ui.dialog({
      title: 'إيقاف الاستقبال مؤقتاً؟',
      body: 'لن يُقبل أي حجز جديد أثناء الإيقاف، وتُضاف مدة الإيقاف إلى تأخير المواعيد عند الاستئناف.',
      confirmLabel: 'إيقاف',
    }).then((confirmed) => {
      if (!confirmed) return null;
      return withBusy(
        Api.pauseSession(session.id).then((res) => {
          Ui.toast(res.message || 'تم إيقاف الجلسة مؤقتاً.');
        })
      );
    });
  }

  function cancel(visit) {
    return Ui.askCancellationReason(visit).then((reason) => {
      if (!reason) return null;
      return withBusy(
        Api.cancelVisit(visit.id, reason).then((res) => {
          Ui.toast(res.message || 'تم إلغاء الموعد.');
        })
      );
    });
  }

  function start() {
    if (!session || !session.can_start || busy) return;
    // One key for this Start and its retries. Start is idempotent as a
    // transition anyway (§7.8) — the key additionally replays the original
    // response rather than recomputing it.
    const key = Api.newIdempotencyKey();
    withBusy(
      Api.startSession(session.id, key).then((res) => {
        Ui.toast(res.message || 'بدأ استقبال المواعيد.');
      })
    );
  }

  function finishCurrent() {
    const current = currentVisit();
    if (!current || busy) return;
    setStatus(current, 'completed');
  }

  /* --------------------------------------------------------- wiring */

  startButton.addEventListener('click', start);
  pauseButton.addEventListener('click', toggleIntake);
  document.getElementById('mlFinishButton').addEventListener('click', finishCurrent);

  document.getElementById('mlNoShowButton').addEventListener('click', () => {
    const current = currentVisit();
    if (!current || busy) return;
    Ui.dialog({
      title: 'تسجيل عدم الحضور',
      body: 'سيُسجَّل أن ' + (current.attendee_name || 'المريض') + ' لم يحضر. لا يتغيّر رقم أي مريض آخر.',
      confirmLabel: 'تأكيد',
    }).then((confirmed) => {
      if (confirmed) setStatus(current, 'no_show');
    });
  });

  if (searchInput) {
    searchInput.addEventListener('input', () => {
      filter = searchInput.value.trim().toLowerCase();
      if (session && visits.length) renderQueue();
    });
  }

  if (window.MedLinkStaffShortcuts) {
    window.MedLinkStaffShortcuts.bind({
      enter: finishCurrent,
      search: searchInput,
      newPatient: '/staff/patients/add',
    });
  }

  queueBody.appendChild(Ui.skeletonRows(6));
  Api.live(load);
})();
