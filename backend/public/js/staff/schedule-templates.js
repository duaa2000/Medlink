/**
 * Weekly working hours and capacity, step 2 of 2 (design 1i).
 *
 * One card per weekday over GET/POST/PATCH/DELETE
 * /staff/api/schedule-templates. Each card saves itself: a weekly grid with a
 * single Save button would either send seven requests behind one click and
 * leave a partial result on a mid-way failure, or need a batch endpoint that
 * does not exist.
 *
 * `max_patients` is mandatory and has no "unlimited" state — a session with no
 * capacity has no placement map (Scheduling Spec §6.3.2) — so the field has a
 * minimum of 1 and the server rejects an explicit null.
 */
(function () {
  'use strict';

  const Api = window.MedLinkStaffApi;
  const Ui = window.MedLinkStaffUi;

  const grid = document.getElementById('mlWeekGrid');
  const status = document.getElementById('mlTemplatesStatus');
  const topbarDate = document.getElementById('mlTopbarDate');
  const topbarCount = document.getElementById('mlTopbarCount');

  // Sunday first, matching the API's own ordering.
  const DAYS = [
    { key: 'sunday', label: 'الأحد' },
    { key: 'monday', label: 'الاثنين' },
    { key: 'tuesday', label: 'الثلاثاء' },
    { key: 'wednesday', label: 'الأربعاء' },
    { key: 'thursday', label: 'الخميس' },
    { key: 'friday', label: 'الجمعة' },
    { key: 'saturday', label: 'السبت' },
  ];

  const DEFAULTS = { start_time: '09:00', end_time: '14:00', max_patients: 20, advance_booking_quota: 15 };

  let templates = [];
  let busy = false;

  function templatesFor(day) {
    return templates.filter((entry) => entry.day_of_week === day);
  }

  /* --------------------------------------------------------- one card */

  function timeField(id, label, value) {
    const wrap = Ui.el('div');
    const field = Ui.el('label', 'ml-cfg-input mb-0');
    field.htmlFor = id;
    field.appendChild(Ui.icon('access_time'));
    const input = Ui.el('input');
    input.type = 'time';
    input.id = id;
    input.value = value;
    input.setAttribute('aria-label', label);
    field.appendChild(input);
    wrap.appendChild(Ui.el('span', 'ml-topbar-count d-block mb-1', label));
    wrap.appendChild(field);
    return { wrap, input };
  }

  function numberField(id, label, value, min) {
    const wrap = Ui.el('div');
    const field = Ui.el('label', 'ml-cfg-input mb-0');
    field.htmlFor = id;
    field.appendChild(Ui.icon('edit'));
    const input = Ui.el('input');
    input.type = 'number';
    input.id = id;
    input.min = String(min);
    input.value = value === null || value === undefined ? '' : String(value);
    input.setAttribute('aria-label', label);
    input.style.textAlign = 'end';
    field.appendChild(input);
    wrap.appendChild(Ui.el('span', 'ml-topbar-count d-block mb-1', label));
    wrap.appendChild(field);
    return { wrap, input };
  }

  function card(day) {
    const existing = templatesFor(day.key);
    const template = existing[0] || null;
    const open = Boolean(template);

    const panel = Ui.el('section', 'ml-panel ml-weekday' + (open ? '' : ' is-closed'));

    const head = Ui.el('div', 'ml-panel-head');
    head.appendChild(Ui.el('span', 'flex-fill', day.label));

    const toggleWrap = Ui.el('label', 'form-check form-switch mb-0');
    const toggle = Ui.el('input', 'form-check-input');
    toggle.type = 'checkbox';
    toggle.checked = open;
    toggle.setAttribute('aria-label', day.label + ' — يوم دوام');
    toggle.disabled = busy;
    toggleWrap.appendChild(toggle);
    head.appendChild(toggleWrap);
    panel.appendChild(head);

    if (!open) {
      const closed = Ui.el('div', 'd-flex align-items-center gap-2 p-3');
      closed.appendChild(Ui.icon('event_busy'));
      closed.appendChild(Ui.el('span', 'ml-topbar-count', 'يوم مغلق — لا تُقبل حجوزات'));
      panel.appendChild(closed);

      toggle.addEventListener('change', () => {
        if (!toggle.checked) return;
        save(null, Object.assign({ day_of_week: day.key }, DEFAULTS));
      });

      return panel;
    }

    const fields = Ui.el('div', 'ml-weekday-fields');
    const from = timeField('tpl-' + template.id + '-from', 'من الساعة', template.start_time);
    const to = timeField('tpl-' + template.id + '-to', 'إلى الساعة', template.end_time);
    const total = numberField('tpl-' + template.id + '-max', 'العدد الكلي', template.max_patients, 1);
    const advance = numberField('tpl-' + template.id + '-quota', 'الحد الأقصى للحجز المسبق',
      template.advance_booking_quota, 0);

    [from, to, total, advance].forEach((field) => fields.appendChild(field.wrap));
    panel.appendChild(fields);

    const foot = Ui.el('div', 'd-flex align-items-center gap-2 px-3 pb-3');
    const hint = Ui.el('span', 'ml-topbar-count flex-fill', '');
    foot.appendChild(hint);

    const saveButton = Ui.el('button', 'btn ml-btn-cfg py-2 px-3', 'حفظ اليوم');
    saveButton.type = 'button';
    saveButton.disabled = true;
    foot.appendChild(saveButton);
    panel.appendChild(foot);

    const markDirty = () => {
      saveButton.disabled = busy;
      hint.textContent = 'تغييرات غير محفوظة';
    };
    [from.input, to.input, total.input, advance.input].forEach((input) => {
      input.addEventListener('input', markDirty);
    });

    saveButton.addEventListener('click', () => {
      save(template.id, {
        day_of_week: day.key,
        start_time: from.input.value,
        end_time: to.input.value,
        max_patients: total.input.value === '' ? null : Number(total.input.value),
        advance_booking_quota: advance.input.value === '' ? null : Number(advance.input.value),
      });
    });

    toggle.addEventListener('change', () => {
      if (toggle.checked) return;
      toggle.checked = true; // reverted unless the removal is confirmed
      Ui.dialog({
        title: 'إغلاق يوم ' + day.label,
        body: 'لن تُقبل حجوزات جديدة في هذا اليوم. الأيام المولّدة سابقاً وحجوزاتها لا تتأثر.',
        confirmLabel: 'إغلاق اليوم',
        confirmClass: 'ml-btn-warn',
      }).then((confirmed) => {
        if (confirmed) remove(template.id);
      });
    });

    // A clinic may run two sittings on one weekday; the endpoint supports it
    // and rejects overlaps. The grid edits the first and names the rest rather
    // than pretending they are not there.
    if (existing.length > 1) {
      const extra = Ui.el('p', 'ml-topbar-count px-3 pb-3 mb-0',
        'لهذا اليوم ' + existing.length + ' فترات دوام. تُعرض هنا الفترة الأولى فقط.');
      panel.appendChild(extra);
    }

    return panel;
  }

  function render() {
    grid.textContent = '';
    DAYS.forEach((day) => grid.appendChild(card(day)));

    const openDays = DAYS.filter((day) => templatesFor(day.key).length).length;
    topbarDate.textContent = 'الجدول الأسبوعي';
    topbarCount.textContent = openDays + ' أيام دوام';
  }

  /* --------------------------------------------------------- requests */

  function load() {
    return Api.templates()
      .then((res) => {
        templates = (res.data && res.data.items) || [];
        render();
      })
      .catch((error) => Ui.toastError(error));
  }

  function run(promise, message) {
    busy = true;
    status.textContent = 'جارٍ الحفظ…';
    render();

    return promise
      .then((res) => {
        Ui.toast(message);
        const cascade = res && res.data && res.data.schedule_template_cascade;
        if (cascade && Number(cascade.appointments_affected || 0) > 0) {
          Ui.toast(
            Number(cascade.appointments_affected) + ' موعد تأثر في ' +
            Number(cascade.sessions_affected || 0) + ' جلسة قادمة.'
          );
        }
      })
      .catch((error) => Ui.toastError(error))
      .then(() => {
        busy = false;
        status.textContent = '';
        return load();
      });
  }

  function save(id, body) {
    return run(
      id ? Api.updateTemplate(id, body) : Api.createTemplate(body),
      id ? 'تم حفظ دوام اليوم.' : 'تم فتح اليوم للحجز.'
    );
  }

  function remove(id) {
    return run(Api.deleteTemplate(id), 'تم إغلاق اليوم.');
  }

  load();
})();
