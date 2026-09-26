/**
 * The day's appointment table (design 1f).
 *
 * The date lives in the query string, so a day is linkable and the browser
 * back button walks the days a user actually visited.
 *
 * Rows are rendered in the order the server returns them — strictly by
 * `internal_queue_number` ascending (STAFF_API_DOCS.md §7.3). The design's
 * sortable column headers are deliberately not implemented as a re-sort of
 * the queue: re-ordering this list would show a different sequence than the
 * clinic is working. Filtering and search narrow it instead, which never
 * changes the order of what remains.
 */
(function () {
  'use strict';

  const Api = window.MedLinkStaffApi;
  const Ui = window.MedLinkStaffUi;

  const body = document.getElementById('mlScheduleBody');
  const filtersHost = document.getElementById('mlFilters');
  const dayLabel = document.getElementById('mlDayLabel');
  const daySummary = document.getElementById('mlDaySummary');
  const foot = document.getElementById('mlScheduleFoot');
  const datePicker = document.getElementById('mlDatePicker');
  const searchInput = document.getElementById('mlScheduleSearch');
  const showCancelled = document.getElementById('mlShowCancelled');

  const topbarDate = document.getElementById('mlTopbarDate');
  const topbarCount = document.getElementById('mlTopbarCount');

  const FILTERS = [
    { key: 'all', label: 'الكل' },
    { key: 'booked', label: Ui.STATUS_LABELS.booked },
    { key: 'called', label: Ui.STATUS_LABELS.called },
    { key: 'in_progress', label: Ui.STATUS_LABELS.in_progress },
    { key: 'deferred', label: Ui.STATUS_LABELS.deferred },
    { key: 'completed', label: Ui.STATUS_LABELS.completed },
    { key: 'no_show', label: Ui.STATUS_LABELS.no_show },
    { key: 'cancelled', label: Ui.STATUS_LABELS.cancelled },
  ];

  const params = new URLSearchParams(window.location.search);
  let date = params.get('date') || Api.clinicToday();

  let session = null;
  let visits = [];
  let counts = {};
  let statusFilter = 'all';
  let search = '';
  let busy = false;

  function setDate(next) {
    date = next;
    const url = new URL(window.location.href);
    url.searchParams.set('date', date);
    window.history.replaceState({}, '', url);
    load();
  }

  /* --------------------------------------------------------- rendering */

  function renderHeader() {
    const label = Api.formatLongDate(date) || date;
    dayLabel.textContent = label;
    topbarDate.textContent = label;
    if (datePicker.value !== date) datePicker.value = date;

    if (!session) {
      daySummary.textContent = '';
      topbarCount.textContent = '';
      return;
    }

    const total = session.capacity ? session.capacity.booked_count : visits.length;
    daySummary.textContent = total + ' موعد';
    topbarCount.textContent = total + ' موعد محجوز';
  }

  function renderFilters() {
    filtersHost.textContent = '';
    if (!session) return;

    FILTERS.forEach((entry) => {
      // `cancelled` is only offered once the rows are actually being fetched,
      // since they are excluded from the list by default.
      if (entry.key === 'cancelled' && !showCancelled.checked) return;

      const count = entry.key === 'all' ? (counts.total || 0) : (counts[entry.key] || 0);
      if (entry.key !== 'all' && !count) return;

      const button = Ui.el('button', 'ml-filter', entry.label + ' · ' + count);
      button.type = 'button';
      button.setAttribute('aria-pressed', String(statusFilter === entry.key));
      button.addEventListener('click', () => {
        statusFilter = entry.key;
        renderFilters();
        renderRows();
      });
      filtersHost.appendChild(button);
    });
  }

  function actionsFor(visit) {
    if (Ui.isTerminal(visit.status)) return [];

    const actions = [];
    const started = Boolean(session && session.is_started);

    actions.push({
      label: 'معاينة الآن',
      icon: 'login',
      variant: '',
      disabled: !started || busy,
      title: started ? 'معاينة هذا المريض الآن' : 'ابدأ استقبال المواعيد أولاً',
      onClick: (target) => setStatus(target, 'in_progress'),
    });

    actions.push({
      label: 'تأجيل',
      icon: 'schedule_send',
      variant: 'plain',
      disabled: busy,
      onClick: (target) => {
        window.location.href = '/staff/postpone?visit=' + target.id + '&date=' + date;
      },
    });

    // STAFF_API_DOCS.md §8.3 — a mistyped phone at booking (no OTP step for
    // staff) is a known, recurring error. Scoped to this one row; never
    // touches queue_number, sort_key, is_over_capacity or expected_time, so
    // no other row is affected by it.
    //
    // Scoped to visits staff might still act on. `completed`/`no_show`/
    // `cancelled` are already excluded by the Ui.isTerminal() return above;
    // `in_progress` (being examined right now) and a closed-out session are
    // not, so both are checked here. UI-only, a nicety: the server enforces
    // the identical rule (IdentityCorrectionNotAllowedException) and rejects
    // clearly if this is somehow still triggered against a stale row —
    // never assume this check alone is the boundary.
    const sessionClosed = Boolean(session) && (session.status === 'completed' || session.status === 'cancelled');
    const identityCorrectionBlocked = visit.status === 'in_progress' || sessionClosed;

    actions.push({
      label: 'تصحيح البيانات',
      icon: 'perm_identity',
      variant: 'plain',
      disabled: busy || identityCorrectionBlocked,
      title: identityCorrectionBlocked
        ? (sessionClosed ? 'انتهت هذه الجلسة' : 'لا يمكن التعديل أثناء المعاينة')
        : false,
      onClick: (target) => correctIdentity(target),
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

  function matches(visit) {
    if (statusFilter !== 'all' && visit.status !== statusFilter) return false;
    if (!search) return true;

    const haystack = [
      visit.attendee_name,
      visit.patient && visit.patient.full_name,
      visit.patient && visit.patient.phone,
      visit.queue_number,
    ].filter(Boolean).join(' ').toLowerCase();
    return haystack.indexOf(search) !== -1;
  }

  function renderRows() {
    body.textContent = '';

    if (!session) {
      body.appendChild(Ui.emptyState('event_busy', 'لا دوام في هذا اليوم',
        'لا يوجد دوام مجدول لهذا اليوم في الجدول الأسبوعي للعيادة.'));
      foot.textContent = '';
      return;
    }

    const rows = visits.filter(matches);

    if (!rows.length) {
      body.appendChild(Ui.emptyState(
        search || statusFilter !== 'all' ? 'search_off' : 'group_off',
        search || statusFilter !== 'all' ? 'لا نتائج مطابقة' : 'لا مواعيد في هذا اليوم'
      ));
    } else {
      rows.forEach((visit) => {
        body.appendChild(Ui.queueRow(visit, {
          actions: actionsFor(visit),
          mutedNumber: true,
        }));
      });
    }

    const parts = [(counts.total || 0) + ' موعد'];
    if (counts.completed) parts.push(counts.completed + ' تمت المعاينة');
    if (counts.no_show) parts.push(counts.no_show + ' لم يحضر');
    if (counts.cancelled) parts.push(counts.cancelled + ' ملغى');
    foot.textContent = parts.join(' · ');
  }

  function render() {
    renderHeader();
    renderFilters();
    renderRows();
  }

  /* --------------------------------------------------------- loading */

  function load() {
    body.textContent = '';
    body.appendChild(Ui.skeletonRows(6));

    return Api.sessionByDate(date)
      .then((res) => {
        session = res.data;
        return Api.sessionVisits(session.id, showCancelled.checked ? 'include_cancelled=1' : '');
      })
      .then((res) => {
        visits = res.data.items || [];
        counts = res.data.counts || {};
        render();
      })
      .catch((error) => {
        if (error.status === 404) {
          session = null;
          visits = [];
          counts = {};
          render();
          return;
        }

        // Pre-existing bug fixed here: every other failure (422, 500, a
        // slow/timed-out request — e.g. lock contention on the session row,
        // which every booking/status/postpone mutation also locks) left the
        // skeleton rows this function shows at its very top displayed
        // forever, since neither branch below ever called render() or
        // otherwise touched `body`. Api.live()'s 15s poll already retries
        // automatically; the table must say so instead of sitting frozen
        // until then.
        body.textContent = '';
        body.appendChild(Ui.emptyState(
          'error', 'تعذر تحميل قائمة المواعيد', 'سيُعاد المحاولة تلقائياً خلال لحظات.'
        ));

        if (error.status === 422) {
          Ui.toast('التاريخ غير صالح.', 'danger');
          return;
        }
        Ui.toastError(error);
      });
  }

  function withBusy(promise) {
    busy = true;
    render();
    return promise
      .catch((error) => Ui.toastError(error))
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

  /**
   * Correct a mistyped phone (and, optionally, the attendee name) on one
   * visit (STAFF_API_DOCS.md §8.3).
   *
   * Never touches queue_number, sort_key, is_over_capacity or expected_time,
   * so the plain reload every other mutation here already does (`load()`)
   * is all this needs too — there is no separate "just this row" refresh to
   * write, since nothing else on the screen changes as a result.
   *
   * The confirmation exchange lives here, not in Ui.identityCorrectionModal:
   * the modal only collects input and shows field errors: it does not know
   * about IDENTITY_RELINK_CONFIRMATION_REQUIRED or the two-step flow.
   */
  function correctIdentity(visit) {
    if (busy) return null;

    function attempt(values, confirmRelink) {
      const body = confirmRelink ? Object.assign({}, values, { confirm_relink: true }) : values;
      return Api.correctIdentity(visit.id, body).then((res) => {
        Ui.toast(res.message || 'تم تصحيح بيانات المريض.');
      });
    }

    // Busy only while a request is actually in flight — the same shape as
    // cancel()'s askCancellationReason(): collecting input in the modal
    // does not itself disable the other row actions, only submitting does.
    return Ui.identityCorrectionModal(visit, (values, closeEarly) => {
      busy = true;
      render();

      return attempt(values, false).catch((error) => {
        if (error.status === 409 && error.code === 'IDENTITY_RELINK_CONFIRMATION_REQUIRED' && error.details) {
          // Close this modal before opening the confirmation one rather
          // than stacking two Bootstrap modals — nothing else here does.
          closeEarly();

          return Ui.confirmIdentityRelink(error.details.existing_patient).then((confirmed) => {
            if (!confirmed) return null;
            // Errors from the confirmed retry (e.g.
            // IDENTITY_RELINK_TARGET_ALREADY_BOOKED, discovered only once
            // re-checked under lock) have nothing left to fix inline, so
            // they are toasted here rather than reopening the input modal.
            return attempt(values, true).catch(Ui.toastError);
          });
        }

        // A 422 (fieldErrors) is handled by the modal itself, which keeps
        // the form open. IDENTITY_RELINK_TARGET_ALREADY_BOOKED and anything
        // else propagate the same way — the modal toasts and closes; there
        // is no silent workaround to offer.
        throw error;
      });
    }).then(() => {
      busy = false;
      return load();
    });
  }

  /* --------------------------------------------------------- wiring */

  document.getElementById('mlPrevDay').addEventListener('click', () => setDate(Api.shiftDate(date, -1)));
  document.getElementById('mlNextDay').addEventListener('click', () => setDate(Api.shiftDate(date, 1)));
  document.getElementById('mlTodayButton').addEventListener('click', () => setDate(Api.clinicToday()));
  datePicker.addEventListener('change', () => {
    if (datePicker.value) setDate(datePicker.value);
  });

  showCancelled.addEventListener('change', load);

  searchInput.addEventListener('input', () => {
    search = searchInput.value.trim().toLowerCase();
    renderRows();
  });

  if (window.MedLinkStaffShortcuts) {
    window.MedLinkStaffShortcuts.bind({
      search: searchInput,
      prevDay: () => setDate(Api.shiftDate(date, -1)),
      nextDay: () => setDate(Api.shiftDate(date, 1)),
      today: () => setDate(Api.clinicToday()),
      newPatient: '/staff/patients/add?date=' + date,
    });
  }

  /* ---------------------------------------------------- live updates */

  /**
   * Most mutations arrive over SSE with enough detail to patch the
   * affected row directly (STAFF_SSE_DOCS.md §8: "It is safe to apply an
   * event's fields directly ... to update the queue view optimistically")
   * — no need to re-fetch the whole day for a single status change or
   * Expected Time shift, which is the common case on a busy queue. A full
   * reload still runs for anything an event does not carry enough to
   * patch (a new booking or a postponement's replacement appointment —
   * neither event carries `patient`/`attendee_name` — or a session
   * lifecycle change), and, regardless, on a periodic timer: SSE gives no
   * delivery guarantee and no replay (§13), so periodic full REST
   * reconciliation is still required here and is never replaced by this,
   * only supplemented.
   *
   * Investigated first, per project instructions, rather than inventing a
   * new change-detection primitive: no lightweight version/count endpoint
   * exists anywhere in this codebase (`session_visits.updated_at` reflects
   * only session-level writes, not per-visit ones), so building one would
   * be new backend surface. The event stream itself already carries
   * everything this optimization needs for the common cases, so it is
   * reused as-is rather than adding a second, parallel signal.
   */
  function patchVisit(visitId, changes) {
    const index = visits.findIndex((visit) => visit.id === visitId);
    if (index === -1) return false;
    visits[index] = Object.assign({}, visits[index], changes);
    return true;
  }

  const scheduleFullReload = Api.coalesce(load, 400);

  function handleLiveEvent(payload) {
    if (!payload || !session) return;

    if (payload.event === 'visit.changed') {
      if (payload.session_id !== session.id) return; // another day's event
      const patched = patchVisit(payload.visit_id, {
        status: payload.status,
        queue_number: payload.queue_number,
        expected_time: payload.expected_time,
      });
      if (patched) {
        renderRows();
      } else {
        // A booking, or a postponement's replacement appointment, this
        // page has never fetched — the event carries no patient/
        // attendee_name to render a row from.
        scheduleFullReload();
      }
      return;
    }

    if (payload.event === 'session.queue_recalculated') {
      if (payload.session_id !== session.id) return;
      const changed = (payload.changes || [])
        .map((change) => patchVisit(change.visit_id, { expected_time: change.expected_time }))
        .some(Boolean);
      if (changed) renderRows();
      return;
    }

    if (payload.event === 'session.lifecycle_changed' && payload.session_id === session.id) {
      // Changes session-level fields (status, is_started) this page does
      // not track independently of a fetch — safer to re-fetch than to
      // hand-patch them from the event's own shape.
      scheduleFullReload();
    }

    // session.delay_ticked and anything unrecognised: nothing this page
    // displays depends on it.
  }

  const offLive = Api.onLive(handleLiveEvent);
  const livePoll = setInterval(scheduleFullReload, 30000);

  window.addEventListener('beforeunload', () => {
    offLive();
    clearInterval(livePoll);
  });

  load();
})();
