/**
 * Clinic configuration, step 1 of 2 (design 1h).
 *
 * GET/PATCH /staff/api/clinics/{clinic}/settings. The clinic id comes from the
 * authenticated staff member (seeded onto <body>), never from the URL — the
 * path segment is descriptive and the server derives authority from the
 * session (STAFF_API_DOCS.md §5.1).
 *
 * Only fields the endpoint actually accepts are on this form. Three controls
 * the handoff drew have no field behind them and are absent rather than faked:
 * a per-clinic working-hours range (the weekly templates carry hours per day —
 * step 2), and a "let patients cancel" switch (no such setting exists).
 */
(function () {
  'use strict';

  const Api = window.MedLinkStaffApi;
  const Ui = window.MedLinkStaffUi;

  const form = document.getElementById('mlSettingsForm');
  const dailyEnabled = document.getElementById('mlDailyEnabled');
  const dailyFields = document.getElementById('mlDailyFields');
  const opensAt = document.getElementById('mlOpensAt');
  const opensDaysBefore = document.getElementById('mlOpensDaysBefore');
  const fee = document.getElementById('mlFee');
  const duration = document.getElementById('mlDuration');
  const advanceDays = document.getElementById('mlAdvanceDays');
  const patientNotes = document.getElementById('mlPatientNotes');
  const submit = document.getElementById('mlSettingsSubmit');
  const status = document.getElementById('mlSettingsStatus');

  const topbarDate = document.getElementById('mlTopbarDate');
  const topbarCount = document.getElementById('mlTopbarCount');

  let saving = false;
  /** The last payload the server returned, for fields this screen preserves. */
  let loaded = null;

  function renderDailyFields() {
    dailyFields.style.opacity = dailyEnabled.checked ? '' : '.5';
    [opensAt, opensDaysBefore].forEach((input) => {
      input.disabled = !dailyEnabled.checked;
    });
  }

  function fill(settings) {
    loaded = settings;
    dailyEnabled.checked = Boolean(settings.daily_booking_enabled);
    opensAt.value = settings.daily_booking_opens_at || '';
    opensDaysBefore.value = String(settings.daily_booking_opens_days_before || 0);

    // examination_fee arrives as a decimal string ("50000.00"); the number
    // input wants a plain number and the clinic thinks in whole lira.
    fee.value = settings.examination_fee === null ? '' : Math.round(Number(settings.examination_fee));
    duration.value = settings.standard_appointment_duration_minutes ?? '';
    advanceDays.value = settings.advance_booking_window_days ?? '';
    patientNotes.value = settings.patient_notes || '';

    topbarDate.textContent = 'إعدادات العيادة';
    topbarCount.textContent = settings.timezone || '';

    renderDailyFields();
  }

  function payload() {
    const body = {
      daily_booking_enabled: dailyEnabled.checked,
      daily_booking_opens_at: opensAt.value || null,
      daily_booking_opens_days_before: Number(opensDaysBefore.value),
      examination_fee: fee.value === '' ? null : Number(fee.value),
      patient_notes: patientNotes.value.trim() || null,
    };

    /*
     * This screen edits the opening as a clock time and has no control for the
     * minutes-before offset or its paired closing value — but both must still
     * travel with the request when the clinic has them stored, for two
     * reasons:
     *
     *  1. `daily_booking_closes_minutes_before` validates `lte` against
     *     `daily_booking_opens_minutes_before`, and a comparison rule needs
     *     its operand present in the payload; omitting it fails the request
     *     with a confusing message about a field the employee cannot see.
     *  2. Sending both stored values back unchanged preserves the clinic's
     *     fallback configuration, so clearing the clock time later returns it
     *     to exactly the behaviour it had. Neither value is editable from this
     *     screen any more (STAFF_API_DOCS.md §5.1 still records
     *     daily_booking_closes_minutes_before's repurposed-or-retired question
     *     as open).
     *
     * With no offset stored there is nothing for the closing value to be
     * relative to, so both are left out rather than sent against a null.
     */
    const opensMinutes = loaded ? loaded.daily_booking_opens_minutes_before : null;

    if (opensMinutes !== null && opensMinutes !== undefined) {
      body.daily_booking_opens_minutes_before = opensMinutes;
      body.daily_booking_closes_minutes_before = loaded.daily_booking_closes_minutes_before ?? null;
    }

    // Left out entirely when blank rather than sent as null: these three are
    // non-nullable on the endpoint, and `sometimes` means omitting them keeps
    // the stored value instead of failing validation.
    if (duration.value !== '') body.standard_appointment_duration_minutes = Number(duration.value);
    if (advanceDays.value !== '') body.advance_booking_window_days = Number(advanceDays.value);

    return body;
  }

  function load() {
    return Api.settings()
      .then((res) => fill(res.data))
      .catch((error) => Ui.toastError(error));
  }

  form.addEventListener('submit', (event) => {
    event.preventDefault();
    if (saving) return;

    saving = true;
    submit.disabled = true;
    status.textContent = 'جارٍ الحفظ…';

    Api.updateSettings(payload())
      .then((res) => {
        fill(res.data);
        Ui.toast(res.message || 'تم تحديث إعدادات العيادة.');
        window.location.href = '/staff/schedule-templates';
      })
      .catch((error) => {
        status.textContent = '';
        Ui.toastError(error);
      })
      .then(() => {
        saving = false;
        submit.disabled = false;
      });
  });

  dailyEnabled.addEventListener('change', renderDailyFields);

  load();
})();
