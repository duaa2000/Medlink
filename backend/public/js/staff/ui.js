/**
 * Shared rendering for the staff dashboard: status vocabulary, the queue row,
 * toasts, and the two confirmation exchanges.
 *
 * Three screens render the same queue row (today's queue, the day's schedule,
 * the postponement picker), so it is built once here. Everything is written
 * with textContent — never innerHTML — because patient names, attendee names
 * and cancellation reasons are user-entered text arriving over JSON.
 */
window.MedLinkStaffUi = (function () {
  'use strict';

  const Api = window.MedLinkStaffApi;

  /*
   * The seven real appointment statuses (STAFF_API_DOCS.md §8.1). The design's
   * "مؤكد" chip has no counterpart in the domain and is not rendered.
   *
   * `deferred` means *late* — the patient's turn passed and they are waiting
   * here (Scheduling Spec §10). It does not mean postponed, so it is labelled
   * "متأخر". The Staff API exposes the raw term and this is where it is given
   * its staff-facing wording.
   */
  const STATUS_LABELS = {
    booked: 'منتظر',
    called: 'تمت المناداة',
    in_progress: 'جارٍ الآن',
    completed: 'تمت المعاينة',
    no_show: 'لم يحضر',
    deferred: 'متأخر',
    cancelled: 'ملغى',
  };

  /** Statuses that no longer move: no action applies to them. */
  const TERMINAL = ['completed', 'no_show', 'cancelled'];

  function isTerminal(status) {
    return TERMINAL.indexOf(status) !== -1;
  }

  function statusLabel(status) {
    return STATUS_LABELS[status] || status;
  }

  function el(tag, className, text) {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined && text !== null) node.textContent = text;
    return node;
  }

  function icon(name) {
    return el('span', 'ml-ico', name);
  }

  function statusChip(status) {
    return el('span', 'ml-chip ml-chip-' + status, statusLabel(status));
  }

  const WAITING_STATUSES = ['booked', 'called', 'deferred'];

  /**
   * Why a row has no number, when there is something worth saying.
   *
   * A *waiting* appointment without a number is one inserted between two that
   * already hold numbers, which receives its number when it is called
   * (STAFF_API_DOCS.md §7.3 rule 5). A patient examined out of turn has given
   * up both number and place: the server reports no ordering key for them
   * (`internal_queue_number` null), which is how they are told apart from an
   * unnumbered insertion examined in turn. Anything else (a cancelled or
   * no-show record) needs no explanation, and the "assigned when called"
   * copy would be false for it.
   */
  function numberlessNote(visit) {
    if (WAITING_STATUSES.indexOf(visit.status) !== -1) return 'يُمنح رقمه عند المناداة';

    const examinedOutOfTurn = (visit.status === 'in_progress' || visit.status === 'completed')
      && (visit.internal_queue_number === null || visit.internal_queue_number === undefined);

    return examinedOutOfTurn ? 'عُوين قبل دوره فتخلّى عن رقمه' : null;
  }

  /**
   * The queue-number bubble.
   *
   * A null `queue_number` shows a dash — never a placeholder digit, and never
   * the array index — with an explanation where numberlessNote() has one.
   */
  function queueNumber(visit, muted) {
    if (visit.queue_number === null || visit.queue_number === undefined) {
      const pending = el('span', 'ml-qnum ml-qnum-pending', '—');
      const note = numberlessNote(visit);
      if (note) {
        pending.title = note;
        pending.setAttribute('aria-label', note);
      }
      return pending;
    }
    return el('span', 'ml-qnum' + (muted ? ' ml-qnum-muted' : ''), String(visit.queue_number));
  }

  const TERMINAL_STATUSES = ['completed', 'cancelled', 'no_show'];

  /**
   * The queue row's time-column text.
   *
   * `expected_time` is correctly null for a terminal visit (completed,
   * cancelled, no_show — Scheduling Spec §12's NO_TIME_EXPECTED) since there
   * is nothing left to expect of it. Rather than a bare dash, this shows the
   * actual time the appointment occupied: `ended_at` for a completed visit,
   * or — since cancelling and no-show have no dedicated domain timestamp —
   * `updated_at` as a labelled, display-only fallback (see StaffVisitResource).
   * A non-terminal visit still shows `expected_time` as before.
   */
  function timeCellText(visit) {
    if (!TERMINAL_STATUSES.includes(visit.status)) {
      return Api.formatTime(visit.expected_time) || '—';
    }
    const actual = visit.status === 'completed' ? visit.ended_at : visit.updated_at;
    return Api.formatTime(actual) || '—';
  }

  /**
   * One appointment row.
   *
   * `actions` is an array of { label, icon, variant, disabled, onClick }.
   * `variant` is '' (teal), 'plain' or 'danger'. Below xl the actions render
   * as icon buttons and above it as labelled pills, matching the handoff's
   * tablet and laptop treatments; both carry the same accessible name.
   */
  function queueRow(visit, options) {
    const opts = options || {};
    const row = el('div', 'ml-row');
    row.dataset.visitId = String(visit.id);
    row.dataset.status = visit.status;

    row.appendChild(queueNumber(visit, opts.mutedNumber));

    const name = el('div', 'ml-cell-name');
    name.appendChild(el('strong', null, visit.attendee_name || (visit.patient && visit.patient.full_name) || '—'));
    // The patient's own registered name, when someone else is attending for
    // them. A staff booking never overwrites it (§7.9), so the two can differ.
    const patientName = visit.patient && visit.patient.full_name;
    const attendedForSomeoneElse = Boolean(visit.attendee_name && patientName && visit.attendee_name !== patientName);
    const sub = attendedForSomeoneElse ? patientName : ((visit.patient && visit.patient.phone) || '');
    // Below xl there is no phone column, so the phone rides under the name.
    // At xl it has its own column, and this line would repeat it.
    name.appendChild(el('span', attendedForSomeoneElse ? null : 'ml-sub-phone', sub));
    row.appendChild(name);

    row.appendChild(el('span', 'ml-cell-phone', (visit.patient && visit.patient.phone) || ''));

    row.appendChild(el('span', 'ml-cell-time', timeCellText(visit)));

    row.appendChild(statusChip(visit.status));

    const actions = el('div', 'ml-cell-actions');
    (opts.actions || []).forEach((action) => {
      // `title` explains a disabled action; without one it just names it.
      const hint = action.title || action.label;

      const button = el('button');
      button.type = 'button';
      button.disabled = Boolean(action.disabled);
      button.title = hint;
      button.setAttribute('aria-label', action.label);

      const compact = el('span', 'ml-icon-btn' + (action.variant ? ' ml-icon-btn-' + action.variant : ''));
      compact.appendChild(icon(action.icon));

      button.className = 'btn p-0 border-0 bg-transparent d-xl-none';
      button.appendChild(compact);
      button.addEventListener('click', () => action.onClick(visit));
      actions.appendChild(button);

      const wide = el('button', 'ml-row-btn d-none d-xl-inline-flex align-items-center'
        + (action.variant ? ' ml-row-btn-' + action.variant : ''), action.label);
      wide.type = 'button';
      wide.disabled = Boolean(action.disabled);
      wide.title = hint;
      wide.addEventListener('click', () => action.onClick(visit));
      actions.appendChild(wide);
    });
    row.appendChild(actions);

    return row;
  }

  function emptyState(iconName, title, body) {
    const wrap = el('div', 'ml-empty');
    wrap.appendChild(icon(iconName));
    wrap.appendChild(el('h2', null, title));
    if (body) wrap.appendChild(el('p', null, body));
    return wrap;
  }

  /** The seven weekday keys schedule templates key on, Sunday first. */
  const WEEKDAYS = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];

  /** The weekly template governing a given YYYY-MM-DD, or null when closed. */
  function templateForDate(templates, date) {
    const weekday = WEEKDAYS[new Date(date + 'T00:00:00').getDay()];
    return (templates || []).find((entry) => entry.day_of_week === weekday) || null;
  }

  /**
   * A grid of day buttons starting at `options.fromDate` (offset 0), kept only
   * where the weekly templates schedule a working day — a closed day earns no
   * button at all rather than a disabled "مغلق" one. Shared by the add-patient
   * and postpone screens so both pickers stay one implementation.
   *
   * `options`: `templates`, `fromDate` (YYYY-MM-DD, offset 0), `startOffset`
   * (default 0), `endOffset` (default 6), `selected` (the chosen date, or
   * null), `zeroLabel` (label for offset 0 instead of its weekday name, e.g.
   * "اليوم" or "نفس اليوم" — omit to always show the weekday name),
   * `emptyTitle`/`emptyBody` (empty-state copy), `onSelect(date)`.
   */
  function renderDayGrid(container, options) {
    container.textContent = '';

    const startOffset = options.startOffset || 0;
    const endOffset = options.endOffset === undefined ? 6 : options.endOffset;

    const days = [];
    for (let offset = startOffset; offset <= endOffset; offset += 1) {
      const date = Api.shiftDate(options.fromDate, offset);
      if (templateForDate(options.templates, date)) days.push({ date, offset });
    }

    if (!days.length) {
      container.appendChild(emptyState(
        'event_busy',
        options.emptyTitle || 'لا أيام دوام ضمن الأسبوع القادم',
        options.emptyBody || 'استخدم «أو تاريخ آخر» لاختيار يوم لاحق.',
      ));
      return;
    }

    days.forEach(({ date, offset }) => {
      const button = el('button', 'ml-day');
      button.type = 'button';
      button.setAttribute('aria-pressed', String(date === options.selected));

      const weekdayName = new Date(date + 'T00:00:00').toLocaleDateString('ar-SY', { weekday: 'long' });
      const label = offset === 0 && options.zeroLabel ? options.zeroLabel : weekdayName;
      button.appendChild(el('strong', null, label));
      button.appendChild(el('span', null,
        new Date(date + 'T00:00:00').toLocaleDateString('ar-SY', { day: 'numeric', month: 'long' })));

      button.addEventListener('click', () => options.onSelect(date));
      container.appendChild(button);
    });
  }

  /**
   * A grid of time-slot buttons between a session's start_time/end_time,
   * stepped by the clinic's standard appointment duration — the shortcuts
   * offered by both the add-patient and postpone "specify a time" pickers.
   * These are shortcuts only, never an availability list: the server decides
   * where the appointment actually lands (STAFF_API_DOCS.md §7.9).
   *
   * `options`: `session` (the session whose hours to slice, or null),
   * `duration` (minutes), `selected` (the currently chosen "HH:MM", or
   * null), `onSelect(clock)` (called with the clicked slot's "HH:MM").
   */
  function renderSlotGrid(container, options) {
    container.textContent = '';

    const session = options.session;
    if (!session) return;

    const start = Api.minutesOfDay(session.start_time);
    const end = Api.minutesOfDay(session.end_time);
    if (start === null || end === null) return;

    for (let minute = start; minute < end; minute += options.duration) {
      const clock = Api.clockFromMinutes(minute);
      const button = el('button', 'ml-slot', Api.formatClockTime(clock));
      button.type = 'button';
      button.setAttribute('aria-pressed', String(clock === options.selected));
      button.addEventListener('click', () => options.onSelect(clock));
      container.appendChild(button);
    }
  }

  /**
   * The times a booking can take (Scheduling Spec v12, STAFF_API_DOCS.md
   * §7.9a), one button each. **Times only**: the screen never says why a time
   * is offered, so a row is the clinic-local time and nothing else.
   *
   * `options`: `slots` (the endpoint's `[{ slot_key, time }]`), `selected` (the
   * chosen `slot_key`, or null), `onSelect(slotKey)`.
   */
  function renderOfferedSlots(container, options) {
    container.textContent = '';

    options.slots.forEach((slot) => {
      const button = el('button', 'ml-slot', Api.formatTime(slot.time) || '—');
      button.type = 'button';
      button.setAttribute('aria-pressed', String(slot.slot_key === options.selected));
      button.addEventListener('click', () => options.onSelect(slot.slot_key));
      container.appendChild(button);
    });
  }

  function skeletonRows(count) {
    const frag = document.createDocumentFragment();
    for (let i = 0; i < count; i += 1) {
      const row = el('div', 'ml-row');
      const bar = el('div', 'ml-skeleton');
      bar.style.height = '18px';
      bar.style.gridColumn = '1 / -1';
      row.appendChild(bar);
      frag.appendChild(row);
    }
    return frag;
  }

  function replaceChildren(node, child) {
    node.textContent = '';
    if (child) node.appendChild(child);
  }

  /* ------------------------------------------------------------- toasts */

  let toastHost = null;

  function toast(message, variant) {
    if (!toastHost) {
      toastHost = el('div', 'ml-toast-container');
      toastHost.setAttribute('aria-live', 'polite');
      document.body.appendChild(toastHost);
    }
    const node = el('div', 'ml-toast' + (variant === 'danger' ? ' ml-toast-danger' : ''), message);
    toastHost.appendChild(node);
    requestAnimationFrame(() => node.classList.add('is-visible'));
    setTimeout(() => {
      node.classList.remove('is-visible');
      setTimeout(() => node.remove(), 250);
    }, 5000);
  }

  /**
   * The server's own message is the right thing to show: it is written for
   * the employee and it is the only text that knows which rule was hit. Field
   * errors are appended so a form failure names its field.
   */
  function describeError(error) {
    if (!error) return 'حدث خطأ غير متوقع.';
    if (error.fieldErrors) {
      // Only a validation failure puts arrays of messages in `details`; a
      // confirmation exchange puts an object there, and its own `message` is
      // the right thing to show.
      const first = Object.keys(error.fieldErrors)[0];
      const messages = first ? error.fieldErrors[first] : null;
      if (Array.isArray(messages) && messages.length) return messages[0];
    }
    return error.message || 'حدث خطأ غير متوقع.';
  }

  function toastError(error) {
    toast(describeError(error), 'danger');
  }

  /* -------------------------------------------------------- dialogs */

  /**
   * A modal that resolves true only on an explicit click of its confirm
   * button. Dismissing it in any other way resolves false, so a confirmation
   * is never inferred from a stray close.
   */
  function dialog(options) {
    return new Promise((resolve) => {
      const host = el('div', 'modal fade');
      host.setAttribute('tabindex', '-1');
      host.setAttribute('aria-modal', 'true');

      const dialogEl = el('div', 'modal-dialog modal-dialog-centered'
        + (options.size ? ' modal-' + options.size : ''));
      const content = el('div', 'modal-content');

      const header = el('div', 'modal-header border-0 pb-0');
      header.appendChild(el('h5', 'modal-title fw-bold', options.title));
      const close = el('button', 'btn-close');
      close.type = 'button';
      close.setAttribute('data-bs-dismiss', 'modal');
      close.setAttribute('aria-label', 'إغلاق');
      header.appendChild(close);
      content.appendChild(header);

      const body = el('div', 'modal-body');
      if (typeof options.body === 'string') {
        body.appendChild(el('p', 'mb-0', options.body));
      } else if (options.body) {
        body.appendChild(options.body);
      }
      content.appendChild(body);

      const footer = el('div', 'modal-footer border-0 pt-0 gap-2');
      const cancel = el('button', 'btn ml-btn-outline', options.cancelLabel || 'تراجع');
      cancel.type = 'button';
      cancel.setAttribute('data-bs-dismiss', 'modal');
      footer.appendChild(cancel);

      const confirm = el('button', 'btn ' + (options.confirmClass || 'ml-btn-primary'), options.confirmLabel || 'تأكيد');
      confirm.type = 'button';
      footer.appendChild(confirm);
      content.appendChild(footer);

      dialogEl.appendChild(content);
      host.appendChild(dialogEl);
      document.body.appendChild(host);

      const modal = new window.bootstrap.Modal(host);
      let confirmed = false;

      confirm.addEventListener('click', () => {
        confirmed = true;
        modal.hide();
      });
      host.addEventListener('hidden.bs.modal', () => {
        host.remove();
        resolve(confirmed);
      });

      modal.show();
      // Focus the safe option, not the destructive one.
      host.addEventListener('shown.bs.modal', () => cancel.focus(), { once: true });
    });
  }

  function figure(label, value, resulting) {
    const box = el('dl', 'ml-figure' + (resulting ? ' is-resulting' : '') + ' mb-0');
    box.appendChild(el('dt', null, label));
    box.appendChild(el('dd', null, String(value)));
    return box;
  }

  /**
   * The over-capacity exchange (STAFF_API_DOCS.md §7.9).
   *
   * The server sends both the current and the resulting figures precisely so
   * the interface leaves no arithmetic to the employee. They are rendered as
   * given and the booking proceeds only on an explicit confirm — this is
   * never auto-retried with confirm_over_capacity: true.
   */
  function confirmOverCapacity(capacity) {
    const body = el('div');
    body.appendChild(el('p', 'mb-3',
      'سيتجاوز هذا الحجز عدد المواعيد المخطط للدوام. العدد الأقصى ' + capacity.max_patients + ' مريض.'));

    const grid = el('div', 'ml-figure-grid');
    grid.appendChild(figure('الحجوزات الآن', capacity.current.active_booked_visits, false));
    grid.appendChild(figure('بعد الإضافة', capacity.resulting.active_booked_visits, true));
    grid.appendChild(figure('تجاوز السعة الآن', capacity.current.over_capacity_count, false));
    grid.appendChild(figure('تجاوز السعة بعدها', capacity.resulting.over_capacity_count, true));
    body.appendChild(grid);

    body.appendChild(el('p', 'mt-3 mb-0 small text-muted',
      'تُحتسب الأرقام من جديد عند التأكيد، فقد تختلف إن تغيّر الدوام في هذه الأثناء.'));

    return dialog({
      title: 'تجاوز السعة المخططة',
      body,
      confirmLabel: 'تأكيد الإضافة رغم التجاوز',
      confirmClass: 'ml-btn-warn',
    });
  }

  /**
   * A server-worded confirmation (Scheduling Spec §8.4-§8.5, §7.7).
   *
   * The server writes the message in clinic language and states exactly what
   * will happen on confirmation, so it is shown as given rather than
   * re-explained here. Never auto-confirmed.
   */
  function confirmServerMessage(title, message, confirmLabel) {
    const body = el('div');
    body.appendChild(el('p', 'mb-0', message));

    return dialog({
      title,
      body,
      confirmLabel,
      confirmClass: 'ml-btn-warn',
    });
  }

  /** Placement differs from the typed time (extra appointment, spaced-out
   *  insertion, Advance past the planned end). */
  function confirmPlacement(message) {
    return confirmServerMessage('تأكيد موضع الموعد', message, 'تأكيد الإضافة');
  }

  /** A staff Advance booking past the Advance quota. */
  function confirmAdvanceQuota(message) {
    return confirmServerMessage('تجاوز الحجز المسبق', message, 'تأكيد الإضافة');
  }

  /**
   * The postponement exchange (STAFF_API_DOCS.md §7.7).
   *
   * Each affected appointment arrives with its currently published
   * expected_time as `from` and what it becomes as `to`. Both are shown.
   */
  function confirmPostponement(postponement) {
    const body = el('div');
    body.appendChild(el('p', 'mb-3',
      postponement.affected_count === 1
        ? 'سيتم تأجيل موعد واحد.'
        : 'سيتم تأجيل ' + postponement.affected_count + ' مواعيد معاً — إما أن تنجح كلها أو لا يتغيّر شيء.'));

    /*
     * Each entry is the real outcome of really doing the work and rolling it
     * back, so its keys are the same ones a successful postpone returns:
     * `previous_expected_time` is what the patient has already been shown and
     * `expected_time` is what it becomes. (§7.7 sketches these as a single
     * `expected_time: {from, to}`; the service emits the two fields below.)
     *
     * `queue_number` is the NEW number in the target. It is null when the
     * appointment landed between two numbered neighbours and will receive one
     * when called — never a placeholder.
     */
    const list = el('div', 'd-flex flex-column gap-2');
    (postponement.visits || []).forEach((visit) => {
      const row = el('div', 'ml-cfg-row');
      row.appendChild(el('span', 'fw-bold',
        visit.queue_number === null || visit.queue_number === undefined
          ? 'رقم عند المناداة'
          : 'رقم ' + visit.queue_number));
      const times = el('span', 'ms-auto d-inline-flex align-items-center gap-2');
      times.appendChild(el('span', 'text-muted', Api.formatTime(visit.previous_expected_time) || '—'));
      times.appendChild(icon('arrow_back'));
      times.appendChild(el('strong', null, Api.formatTime(visit.expected_time) || '—'));
      row.appendChild(times);
      list.appendChild(row);
    });
    body.appendChild(list);

    const note = el('div', 'ml-note ml-note-warn mt-3');
    note.appendChild(icon('info'));
    // Spec §11a / §7.7: the moved appointments each get a NEW number; nobody
    // else is renumbered. The handoff's copy claimed the whole target day was
    // re-ordered, which the domain forbids.
    note.appendChild(el('span', null,
      'يحصل كل مريض مؤجَّل على رقم انتظار جديد، ولا يتغيّر رقم أي مريض آخر.'));
    body.appendChild(note);

    return dialog({
      title: 'تأكيد التأجيل',
      body,
      confirmLabel: 'تأكيد التأجيل',
      confirmClass: 'ml-btn-warn',
      size: 'lg',
    });
  }

  /**
   * The correct-identity relink exchange (STAFF_API_DOCS.md §8.3).
   *
   * The corrected phone belongs to a different, existing patient with prior
   * history — never relinked silently. `existingPatient` is
   * `errors.details.existing_patient` from the 409, named here so staff
   * confirm against facts, not a guess; the same request is then resent with
   * `confirm_relink: true`.
   */
  function confirmIdentityRelink(existingPatient) {
    const name = (existingPatient && existingPatient.name) || 'مريض آخر';
    const phone = existingPatient && existingPatient.phone;

    const body = el('div');
    body.appendChild(el('p', 'mb-0',
      'هذا الرقم مسجّل لدى «' + name + '»' + (phone ? ' (' + phone + ')' : '')
      + '، ولديه سجل سابق في العيادة. هل تريد ربط هذا الموعد بحسابه بدلاً من الحساب الحالي؟'));

    return dialog({
      title: 'ربط الموعد بمريض موجود',
      body,
      confirmLabel: 'تأكيد الربط',
      confirmClass: 'ml-btn-warn',
    });
  }

  /**
   * Correct a mistyped phone (and, optionally, the attendee name) on one
   * visit — the appointments-table entry point for STAFF_API_DOCS.md §8.3.
   * Pre-filled with the visit's current values.
   *
   * `onSubmit(values, closeEarly)` performs the request (and, from inside
   * its own catch, the confirm-then-resubmit exchange above — see
   * dashboard.js's correctIdentity()). It resolves once that whole exchange
   * has concluded, one way or another; only a rejection carrying
   * `.fieldErrors` (a 422) is treated specially here — the modal stays open
   * and shows them inline, exactly like the add-patient form does. Any other
   * outcome closes this modal: a success has nothing left to correct, and a
   * rejection such as IDENTITY_RELINK_TARGET_ALREADY_BOOKED has nothing this
   * modal can fix — staff must resolve it elsewhere, so it is toasted rather
   * than offered a silent retry.
   *
   * `closeEarly` lets the caller hide this modal before opening a second one
   * (the relink confirmation above) rather than stacking two Bootstrap
   * modals at once, which nothing else in this app does.
   */
  function identityCorrectionModal(visit, onSubmit) {
    return new Promise((resolve) => {
      const host = el('div', 'modal fade');
      host.setAttribute('tabindex', '-1');
      host.setAttribute('aria-modal', 'true');

      const dialogEl = el('div', 'modal-dialog modal-dialog-centered');
      const content = el('div', 'modal-content');

      const header = el('div', 'modal-header border-0 pb-0');
      header.appendChild(el('h5', 'modal-title fw-bold', 'تصحيح بيانات المريض'));
      const closeBtn = el('button', 'btn-close');
      closeBtn.type = 'button';
      closeBtn.setAttribute('data-bs-dismiss', 'modal');
      closeBtn.setAttribute('aria-label', 'إغلاق');
      header.appendChild(closeBtn);
      content.appendChild(header);

      const body = el('div', 'modal-body');
      body.appendChild(el('p', 'mb-3 small text-muted',
        'يصحّح هذا رقم الهاتف واسم المريض لهذا الموعد فقط، ولا يغيّر رقم الانتظار أو الوقت المتوقع.'));

      const nameGroup = el('label', 'ml-input-group mb-1');
      nameGroup.appendChild(icon('people_alt'));
      const nameInput = el('input');
      nameInput.type = 'text';
      nameInput.maxLength = 255;
      nameInput.placeholder = 'اسم المريض';
      nameInput.value = visit.attendee_name || (visit.patient && visit.patient.full_name) || '';
      nameGroup.appendChild(nameInput);
      body.appendChild(nameGroup);
      const nameError = el('span', 'ml-field-error');
      nameError.hidden = true;
      body.appendChild(nameError);

      const phoneGroup = el('label', 'ml-input-group mb-1 mt-3');
      phoneGroup.appendChild(icon('phone_iphone'));
      const phoneInput = el('input');
      phoneInput.type = 'tel';
      phoneInput.dir = 'ltr';
      phoneInput.maxLength = 20;
      phoneInput.placeholder = '09xxxxxxxx';
      phoneInput.value = (visit.patient && visit.patient.phone) || '';
      phoneGroup.appendChild(phoneInput);
      body.appendChild(phoneGroup);
      const phoneError = el('span', 'ml-field-error');
      phoneError.hidden = true;
      body.appendChild(phoneError);

      content.appendChild(body);

      const footer = el('div', 'modal-footer border-0 pt-0 gap-2');
      const cancel = el('button', 'btn ml-btn-outline', 'تراجع');
      cancel.type = 'button';
      cancel.setAttribute('data-bs-dismiss', 'modal');
      footer.appendChild(cancel);

      const submit = el('button', 'btn ml-btn-primary', 'حفظ');
      submit.type = 'button';
      footer.appendChild(submit);
      content.appendChild(footer);

      dialogEl.appendChild(content);
      host.appendChild(dialogEl);
      document.body.appendChild(host);

      const modal = new window.bootstrap.Modal(host);

      // `closeEarly()` (below) hides this modal's DOM element *before* the
      // caller's confirm-then-resubmit exchange has actually concluded, so
      // "the element is hidden" cannot be what resolves this Promise — a
      // caller awaiting it (dashboard.js's correctIdentity(), to know when
      // to stop being busy and reload) would then resume mid-exchange. Once
      // submit has been clicked, only the submit handler's own settling —
      // success, an unrecoverable error, or a fieldErrors 422 that keeps the
      // form open — decides when this resolves. Only a dismissal *before*
      // any submit (X, backdrop, "تراجع") resolves it via the hide event.
      let submitted = false;
      let settled = false;

      function conclude() {
        if (settled) return;
        settled = true;
        resolve();
      }

      function setFieldError(node, input, message) {
        node.textContent = message || '';
        node.hidden = !message;
        input.classList.toggle('is-invalid', Boolean(message));
      }

      function clearFieldErrors() {
        setFieldError(nameError, nameInput, null);
        setFieldError(phoneError, phoneInput, null);
      }

      submit.addEventListener('click', () => {
        clearFieldErrors();
        submit.disabled = true;
        submitted = true;

        const values = {
          phone: phoneInput.value.trim(),
          attendee_name: nameInput.value.trim() || null,
        };

        Promise.resolve(onSubmit(values, () => modal.hide()))
          .then(() => {
            submit.disabled = false;
            modal.hide();
            conclude();
          })
          .catch((error) => {
            submit.disabled = false;
            if (error && error.fieldErrors) {
              if (error.fieldErrors.phone) setFieldError(phoneError, phoneInput, error.fieldErrors.phone[0]);
              if (error.fieldErrors.attendee_name) setFieldError(nameError, nameInput, error.fieldErrors.attendee_name[0]);
              // Stays open and unsettled — staff corrects the field(s) and
              // resubmits within this same modal instance.
              return;
            }
            toastError(error);
            modal.hide();
            conclude();
          });
      });

      host.addEventListener('hidden.bs.modal', () => {
        host.remove();
        // A genuine dismissal with nothing ever submitted. Once submitted,
        // only the submit handler above (via conclude()) settles this —
        // including the closeEarly() hide, which fires this same event
        // mid-exchange and must not resolve early.
        if (!submitted) conclude();
      });

      modal.show();
      host.addEventListener('shown.bs.modal', () => phoneInput.focus(), { once: true });
    });
  }

  /**
   * Confirms a staff cancellation and collects its optional reason
   * (STAFF_API_DOCS.md §8.2).
   *
   * Resolves `null` when the employee backs out, and the trimmed reason —
   * possibly `''` — once they confirm. Callers must compare against `null`
   * rather than test for truthiness, or a confirmed cancellation without a
   * reason would be mistaken for backing out.
   */
  function askCancellationReason(visit) {
    return new Promise((resolve) => {
      const body = el('div');
      body.appendChild(el('p', 'mb-3',
        'سيتم إلغاء موعد ' + (visit.attendee_name || (visit.patient && visit.patient.full_name) || 'المريض')
        + '. يمكنك كتابة سبب الإلغاء إن رغبت.'));

      const group = el('label', 'ml-input-group');
      group.appendChild(icon('edit_note'));
      const input = el('input');
      input.type = 'text';
      input.maxLength = 255;
      input.placeholder = 'سبب الإلغاء (اختياري)';
      group.appendChild(input);
      body.appendChild(group);

      dialog({
        title: 'إلغاء الموعد',
        body,
        confirmLabel: 'تأكيد الإلغاء',
        confirmClass: 'ml-btn-warn',
      }).then((confirmed) => {
        resolve(confirmed ? input.value.trim() : null);
      });

      setTimeout(() => input.focus(), 350);
    });
  }

  return {
    STATUS_LABELS,
    statusLabel,
    statusChip,
    isTerminal,
    queueNumber,
    queueRow,
    emptyState,
    templateForDate,
    renderDayGrid,
    renderSlotGrid,
    renderOfferedSlots,
    skeletonRows,
    replaceChildren,
    el,
    icon,
    toast,
    toastError,
    describeError,
    dialog,
    figure,
    confirmOverCapacity,
    confirmPlacement,
    confirmAdvanceQuota,
    confirmPostponement,
    confirmIdentityRelink,
    identityCorrectionModal,
    askCancellationReason,
  };
})();
