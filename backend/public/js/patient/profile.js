/**
 * Profile screen (design 1g). Phone is always read-only client-side and the
 * API rejects it server-side (UpdateProfileRequest — phone is `prohibited`),
 * so this is defence in depth, not the control.
 */
(function () {
  'use strict';

  const fullName = document.getElementById('ml-full-name');
  const phone = document.getElementById('ml-phone');
  const dob = document.getElementById('ml-dob');
  const governorate = document.getElementById('ml-governorate');
  const feedback = document.getElementById('ml-profile-feedback');
  let original = null;

  function fillForm(patient) {
    fullName.value = patient.full_name || '';
    phone.textContent = patient.phone || '';
    dob.value = patient.date_of_birth || '';
    governorate.value = patient.governorate?.id || '';
    document.getElementById('ml-display-name').textContent = patient.full_name || '';
    document.getElementById('ml-avatar-initial').textContent = (patient.full_name || 'م').trim().slice(0, 1);
    original = patient;
  }

  function loadGovernorates(selectedId) {
    MedLinkApi.governorates().then((res) => {
      const items = (res.data && res.data.items) || res.data || [];
      items.forEach((gov) => {
        const opt = document.createElement('option');
        opt.value = gov.id;
        opt.textContent = gov.name_ar || gov.name;
        governorate.appendChild(opt);
      });
      if (selectedId) governorate.value = selectedId;
    }).catch(() => {});
  }

  MedLinkApi.me().then((res) => {
    fillForm(res.data);
    loadGovernorates(res.data.governorate?.id);
  }).catch(() => {
    feedback.textContent = 'تعذّر تحميل بيانات الملف الشخصي.';
    feedback.className = 'small mt-3 text-danger';
  });

  document.getElementById('ml-profile-form').addEventListener('submit', (event) => {
    event.preventDefault();
    feedback.classList.add('d-none');

    MedLinkApi.updateMe({
      full_name: fullName.value.trim(),
      date_of_birth: dob.value || null,
      governorate_id: governorate.value || null,
    }).then((res) => {
      fillForm(res.data);
      feedback.textContent = res.message || 'تم تحديث البيانات بنجاح.';
      feedback.className = 'small mt-3 text-success';
      feedback.classList.remove('d-none');
    }).catch((e) => {
      feedback.textContent = fieldErrorsText(e) || e.message || 'تعذّر حفظ التعديلات.';
      feedback.className = 'small mt-3 text-danger';
      feedback.classList.remove('d-none');
    });

    function fieldErrorsText(error) {
      if (!error.fieldErrors || typeof error.fieldErrors !== 'object') return null;
      return Object.values(error.fieldErrors).flat().join(' ');
    }
  });

  document.getElementById('ml-profile-reset').addEventListener('click', () => {
    if (original) fillForm(original);
  });
})();
