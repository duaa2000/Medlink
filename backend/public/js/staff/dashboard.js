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
  const queueCard = document.getElementById('mlQueueCard');
  const queueBody = document.getElementById('mlQueueBody');
  const queueNext = document.getElementById('mlQueueNext');
  const callNextButton = document.getElementById('mlCallNextButton');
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
    return visits.find((visit) => visit.status === 'booked' || visit.status === 'called') || null;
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

    show(sessionChip, session.is_started || session.status === 'paused');
    if (sessionChipText) {
      sessionChipText.textContent = session.status === 'paused' ? 'الاستقبال متوقف مؤقتاً' : 'جلسة استقبال جارية';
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
    show(nowCard, false);
    show(queueCard, false);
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
   * Calling a patient in and starting their examination are gated on
   * `is_started`: until an employee has confirmed the doctor arrived, nothing
   * in the session has begun, and a status change would claim otherwise.
   * Cancelling and postponing stay available — those are reception work and
   * do not depend on the doctor being in the room.
   */
  function actionsFor(visit) {
    if (Ui.isTerminal(visit.status)) return [];

    const actions = [];
    const started = Boolean(session && session.is_started);
    const gate = started ? false : 'ابدأ استقبال المواعيد أولاً';

    if (visit.status === 'booked') {
      actions.push({
        label: 'مناداة',
        icon: 'campaign',
        variant: '',
        disabled: !started || busy,
        title: gate,
        onClick: (target) => setStatus(target, 'called'),
      });
    }

    if (visit.status === 'called' || visit.status === 'deferred') {
      actions.push({
        label: 'معاينة الآن',
        icon: 'login',
        variant: '',
        disabled: !started || busy,
        onClick: (target) => setStatus(target, 'in_progress'),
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

  function renderQueue() {
    const rows = visits.filter(matchesFilter);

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

    callNextButton.disabled = busy || !session || !session.is_started
      || !visits.some((visit) => visit.status === 'booked');

    show(queueCard, true);
  }

  function render() {
    renderTopbar();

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

    if (session.is_started) {
      if (current) {
        renderNowCard(current);
      }
    } else {
      renderStartBanner();
    }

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

  function callNext() {
    const next = visits.find((visit) => visit.status === 'booked');
    if (!next || busy) return;
    setStatus(next, 'called');
  }

  function finishCurrent() {
    const current = currentVisit();
    if (!current || busy) return;
    setStatus(current, 'completed');
  }

  /* --------------------------------------------------------- wiring */

  startButton.addEventListener('click', start);
  callNextButton.addEventListener('click', callNext);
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
      space: callNext,
      enter: finishCurrent,
      search: searchInput,
      newPatient: '/staff/patients/add',
    });
  }

  queueBody.appendChild(Ui.skeletonRows(6));
  Api.live(load);
})();
