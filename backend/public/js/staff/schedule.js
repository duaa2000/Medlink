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

  // The live stream is clinic-wide, so an event for another day is a harmless
  // extra refresh of this one.
  Api.live(load);
})();
