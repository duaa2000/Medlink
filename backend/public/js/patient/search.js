/**
 * Doctor search / home screen (design 1c).
 *
 * All doctor/clinic text (name, notes, address) is untrusted external data —
 * PATIENT_API_DOCS.md §6.4 says notes must render as plain text, never HTML —
 * so every value below is set via textContent, never innerHTML.
 */
(function () {
  'use strict';

  const state = { q: '', governorateId: '', specializationId: '', page: 1 };

  const resultsCount = document.getElementById('ml-results-count');
  const doctorsEl = document.getElementById('ml-doctors');
  const emptyEl = document.getElementById('ml-doctors-empty');
  const tpl = document.getElementById('ml-doctor-card-tpl');
  const activeVisitEl = document.getElementById('ml-active-visit');
  const activeVisitTitleEl = document.getElementById('ml-active-visit-title');

  function el(tag, className, text) {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined) node.textContent = text;
    return node;
  }

  // Every chip/rail button rendered, so selecting one can re-style all of
  // them (including "الكل") from a single source of truth instead of only
  // clearing the old selection and forgetting to mark the new one.
  const specButtons = []; // {id: string, chip: HTMLElement, rail: HTMLElement}

  function loadSpecializations() {
    MedLinkApi.specializations().then((res) => {
      const items = (res.data && res.data.items) || res.data || [];
      const railEl = document.getElementById('ml-spec-chips-rail');
      const chipsEl = document.getElementById('ml-spec-chips');

      const makePair = (id, label) => {
        const chip = el('button', 'ml-pill', label);
        chip.type = 'button';
        chip.addEventListener('click', () => selectSpecialization(id));
        chipsEl.appendChild(chip);

        const rail = el('button', 'ml-mode-card text-start', label);
        rail.type = 'button';
        rail.addEventListener('click', () => selectSpecialization(id));
        railEl.appendChild(rail);

        specButtons.push({ id, chip, rail });
      };

      makePair('', 'الكل');
      items.forEach((spec) => makePair(String(spec.id), spec.name));

      applySpecializationStyles();
    }).catch(() => {});
  }

  function applySpecializationStyles() {
    specButtons.forEach(({ id, chip, rail }) => {
      const active = id === state.specializationId;
      chip.classList.toggle('ml-pill-active', active);
      chip.classList.toggle('ml-pill-idle', !active);
      rail.classList.toggle('is-selected', active);
    });
  }

  function selectSpecialization(id) {
    state.specializationId = id;
    state.page = 1;
    applySpecializationStyles();
    fetchDoctors();
  }

  function loadGovernorates() {
    const select = document.getElementById('ml-search-gov');
    if (!select) return;
    MedLinkApi.governorates().then((res) => {
      const items = (res.data && res.data.items) || res.data || [];
      items.forEach((gov) => {
        const opt = document.createElement('option');
        opt.value = gov.id;
        opt.textContent = gov.name_ar || gov.name;
        select.appendChild(opt);
      });
    }).catch(() => {});
    select.addEventListener('change', () => { state.governorateId = select.value; state.page = 1; fetchDoctors(); });
  }

  function bindSearchInputs() {
    ['ml-search-q', 'ml-search-q-mobile'].forEach((id) => {
      const input = document.getElementById(id);
      if (!input) return;
      let t;
      input.addEventListener('input', () => {
        clearTimeout(t);
        t = setTimeout(() => { state.q = input.value.trim(); state.page = 1; fetchDoctors(); }, 350);
      });
    });
    const btn = document.getElementById('ml-search-btn');
    if (btn) btn.addEventListener('click', fetchDoctors);
  }

  function fetchDoctors() {
    doctorsEl.innerHTML = '';
    emptyEl.classList.add('d-none');
    resultsCount.textContent = 'جارٍ التحميل...';

    const params = new URLSearchParams();
    if (state.q) params.set('q', state.q);
    if (state.governorateId) params.set('governorate_id', state.governorateId);
    if (state.specializationId) params.set('specialization_id', state.specializationId);
    params.set('page', state.page);

    MedLinkApi.doctors(params.toString()).then((res) => {
      const items = (res.data && res.data.items) || [];
      const total = res.data?.pagination?.total ?? items.length;
      resultsCount.textContent = total + ' طبيباً متاحاً';

      if (items.length === 0) {
        emptyEl.classList.remove('d-none');
        return;
      }

      items.forEach((doctor) => doctorsEl.appendChild(renderDoctorCard(doctor)));
    }).catch(() => {
      resultsCount.textContent = 'تعذّر تحميل النتائج';
    });
  }

  function renderDoctorCard(doctor) {
    const node = tpl.content.cloneNode(true);
    node.querySelector('.ml-doctor-name').textContent = MedLinkApi.formatDoctorName(doctor.full_name);
    node.querySelector('.ml-doctor-spec').textContent = doctor.specialization?.name || '';
    const govNames = (doctor.governorates || []).map((g) => g.name_ar).join('، ');
    node.querySelector('.ml-doctor-city').textContent = govNames;

    const clinics = doctor.clinics || [];
    const anyAvailable = clinics.some((c) => c.is_available);
    const availabilityEl = node.querySelector('.ml-doctor-availability');
    availabilityEl.textContent = anyAvailable ? 'متاح للحجز' : 'غير متاح حالياً';
    availabilityEl.classList.add(anyAvailable ? 'text-teal' : 'text-muted');

    const card = node.querySelector('.ml-doctor-card');
    const detail = node.querySelector('.ml-doctor-detail');
    const chevron = node.querySelector('.ml-doctor-chevron');
    const hint = node.querySelector('.ml-doctor-hint');

    let expanded = false;
    const toggle = () => {
      expanded = !expanded;
      detail.classList.toggle('d-none', !expanded);
      chevron.classList.toggle('bi-chevron-down', !expanded);
      chevron.classList.toggle('bi-chevron-up', expanded);
      hint.classList.toggle('d-none', expanded); // only meaningful while collapsed
      if (expanded) renderClinics(doctor, detail);
      else detail.innerHTML = ''; // collapse must leave nothing behind, or the card stays tall and white
    };

    // The whole card toggles, except clicks inside the expanded detail
    // (address, phone, the book button) — those must act on their own.
    card.addEventListener('click', (event) => {
      if (event.target.closest('.ml-doctor-detail')) return;
      toggle();
    });
    card.addEventListener('keydown', (event) => {
      if (event.target.closest('.ml-doctor-detail')) return;
      if (event.key === 'Enter' || event.key === ' ') {
        event.preventDefault();
        toggle();
      }
    });

    return node;
  }

  const DAY_NAMES_AR = {
    sunday: 'الأحد', monday: 'الاثنين', tuesday: 'الثلاثاء', wednesday: 'الأربعاء',
    thursday: 'الخميس', friday: 'الجمعة', saturday: 'السبت',
  };

  function renderClinics(doctor, detail) {
    detail.innerHTML = '';

    const clinics = doctor.clinics || [];

    clinics.forEach((clinic, index) => {
      // More than one clinic: each gets its own block, separated by a divider,
      // in the order the API returns them (stable — PATIENT_API_DOCS.md §6.3).
      if (index > 0) detail.appendChild(el('hr', 'my-2'));

      const block = el('div', 'mb-1');

      const addr = el('div', 'd-flex align-items-center gap-2');
      addr.appendChild(el('i', 'bi bi-geo-alt text-muted'));
      addr.appendChild(el('span', null, [clinic.address?.governorate?.name_ar, clinic.address?.text].filter(Boolean).join(' — ')));
      block.appendChild(addr);

      if (clinic.phone_number) {
        const phone = el('div', 'd-flex align-items-center gap-2 mt-1');
        phone.appendChild(el('i', 'bi bi-telephone text-teal'));
        const phoneValue = el('span', null, clinic.phone_number);
        phoneValue.dir = 'ltr';
        phone.appendChild(phoneValue);
        block.appendChild(phone);
      }

      if (clinic.working_hours && clinic.working_hours.length > 0) {
        const hours = el('div', 'd-flex align-items-start gap-2 mt-1');
        hours.appendChild(el('i', 'bi bi-clock text-teal mt-1'));
        const list = el('div', null);
        clinic.working_hours.forEach((wh) => {
          const line = el('div', null,
            (DAY_NAMES_AR[wh.day_of_week] || wh.day_of_week) + ': '
            + MedLinkApi.formatClockTime(wh.start_time) + ' - ' + MedLinkApi.formatClockTime(wh.end_time));
          line.dir = 'auto';
          list.appendChild(line);
        });
        hours.appendChild(list);
        block.appendChild(hours);
      }

      if (clinic.examination_fee) {
        const fee = el('div', 'd-flex align-items-center gap-2 mt-1');
        fee.appendChild(el('i', 'bi bi-cash-coin text-teal'));
        fee.appendChild(el('span', null, 'كلفة المعاينة: ' + clinic.examination_fee + ' ل.س'));
        block.appendChild(fee);
      }

      if (clinic.notes) {
        block.appendChild(el('div', 'mt-1', clinic.notes));
      }

      // The doctor-level availability badge at the top of the card already
      // says this — a second "متاحة للحجز" pill right above the button was
      // pure repetition. The button's own label carries the unavailable
      // case instead of a separate pill.
      const bookBtn = el('a', 'btn ml-btn-primary btn-sm d-block text-center',
        clinic.is_available ? 'احجز موعد' : 'غير متاح');
      bookBtn.href = '/patient/book/' + clinic.clinic_id;
      if (!clinic.is_available) {
        bookBtn.classList.add('disabled');
        bookBtn.setAttribute('aria-disabled', 'true');
        bookBtn.removeAttribute('href');
      }
      block.appendChild(bookBtn);

      detail.appendChild(block);
    });
  }

  // One card per active visit, keyed by visit id — an account can hold
  // several bookings at once for different attendees (Spec §4.1), and every
  // one of them is "قيد الانتظار" or otherwise active until it is completed,
  // cancelled, or no-showed (the only statuses GET /visits ever returns).
  const activeVisitEls = new Map(); // visit.id -> {card, number, titleText, sub}

  function renderActiveVisit() {
    MedLinkApi.visits().then((res) => {
      const items = (res.data && res.data.items) || [];
      const seenIds = new Set();

      items.forEach((visit) => {
        seenIds.add(visit.id);
        let refs = activeVisitEls.get(visit.id);

        if (!refs) {
          const card = el('div', 'ml-card ml-visit-card p-3 d-flex flex-column gap-2');

          // Header: who this appointment is for, plus a status pill — kept on
          // its own row so it never has to share space with the details grid.
          const header = el('div', 'd-flex flex-wrap justify-content-between align-items-center gap-2');
          const attendeeText = el('div', 'fw-bold fs-6');
          header.appendChild(attendeeText);
          const statusBadge = el('span', 'ml-visit-status d-inline-flex align-items-center gap-2 small fw-bold px-3 py-1 rounded-pill');
          statusBadge.appendChild(el('span', 'ml-live-dot'));
          const statusText = el('span');
          statusBadge.appendChild(statusText);
          header.appendChild(statusBadge);
          card.appendChild(header);

          // Body: a labeled details grid (doctor, date, expected time) with
          // the actions anchored to its bottom-left (ms-auto, RTL-aware), so
          // the buttons sit level with the expected-time row instead of on a
          // separate line below.
          const body = el('div', 'd-flex flex-wrap align-items-end gap-2');

          const grid = el('div', 'row row-cols-2 row-cols-md-3 g-2 flex-grow-1');
          const makeField = (labelText) => {
            const col = el('div', 'col');
            col.appendChild(el('div', 'small text-muted', labelText));
            const value = el('div', 'fw-bold text-break');
            col.appendChild(value);
            grid.appendChild(col);
            return value;
          };
          const doctorValue = makeField('الطبيب');
          const dateValue = makeField('التاريخ');
          const expectedValue = makeField('الوقت المتوقع');
          body.appendChild(grid);

          const actions = el('div', 'd-flex gap-2 ms-auto');
          const trackBtn = el('a', 'btn ml-btn-primary btn-sm', 'تتبع الدور');
          trackBtn.href = '/patient/queue/' + visit.id;
          actions.appendChild(trackBtn);

          if (visit.status === 'booked') {
            const cancelBtn = el('button', 'btn ml-btn-danger-outline btn-sm', 'إلغاء');
            cancelBtn.type = 'button';
            cancelBtn.addEventListener('click', () => cancelVisit(visit.id));
            actions.appendChild(cancelBtn);
          }
          body.appendChild(actions);
          card.appendChild(body);

          activeVisitEl.appendChild(card);
          refs = { card, statusText, attendeeText, doctorValue, dateValue, expectedValue };
          activeVisitEls.set(visit.id, refs);
        }

        const dateLabel = MedLinkApi.formatSessionDate(visit.session?.session_date, visit.clinic?.timezone) || 'موعدك';
        refs.attendeeText.textContent = visit.attendee_name || 'أنت';
        refs.statusText.textContent = statusLabel(visit.status);
        refs.doctorValue.textContent = MedLinkApi.formatDoctorName(visit.clinic?.doctor?.full_name) || '—';
        refs.dateValue.textContent = dateLabel;
        const expectedTime = MedLinkApi.formatTime(visit.expected_time, visit.clinic?.timezone);
        refs.expectedValue.textContent = expectedTime ? expectedTime + ' (تقديري)' : 'قيد التحديد';
      });

      // A visit that dropped out of the active list (cancelled, completed,
      // no-show) loses its card — GET /visits never returns those statuses,
      // so their absence here is the only signal.
      activeVisitEls.forEach((refs, id) => {
        if (!seenIds.has(id)) {
          refs.card.remove();
          activeVisitEls.delete(id);
        }
      });

      if (activeVisitTitleEl) activeVisitTitleEl.classList.toggle('d-none', activeVisitEls.size === 0);
    }).catch(() => {});
  }

  function statusLabel(status) {
    return { booked: 'قيد الانتظار', called: 'تم استدعاؤك', in_progress: 'جارٍ الآن', late: 'بانتظار الدخول' }[status] || status;
  }

  function cancelVisit(id) {
    MedLinkCancelVisit.promptAndCancelVisit(id).then((cancelled) => {
      if (!cancelled) return;
      window.location.reload();
    }).catch((e) => alert(e.message));
  }

  loadSpecializations();
  loadGovernorates();
  bindSearchInputs();
  fetchDoctors();
  renderActiveVisit();

  // Keeps the active-appointment card's expected time current for as long
  // as the patient stays on the home page (e.g. a delay lands while they're
  // browsing doctors). Polls alongside the live subscription (same pattern
  // as queue.js) so a missed/dropped SSE connection doesn't leave it stale.
  const stopLive = MedLinkApi.subscribeLive(renderActiveVisit);
  const activeVisitPoll = setInterval(renderActiveVisit, 15000);
  window.addEventListener('beforeunload', () => {
    stopLive();
    clearInterval(activeVisitPoll);
  });
})();
