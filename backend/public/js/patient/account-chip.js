/**
 * Logout confirmation for the account chip (resources/views/patient/
 * partials/account-chip.blade.php), which the layout includes more than
 * once per page (desktop nav + mobile offcanvas) — hence a shared class,
 * not an id, and a handler bound to every copy. Presented through the
 * shared MedLinkDialog modal instead of a plain native confirm() — same
 * behavior, submits the existing form/route only once the patient
 * explicitly confirms.
 */
(function () {
  'use strict';

  document.querySelectorAll('.ml-logout-form').forEach((form) => {
    form.addEventListener('submit', (event) => {
      event.preventDefault();
      MedLinkDialog.confirm({
        title: 'تأكيد تسجيل الخروج',
        body: 'هل تريد تسجيل الخروج؟',
        confirmLabel: 'تسجيل الخروج',
        confirmClass: 'ml-btn-danger-outline',
      }).then((confirmed) => {
        if (confirmed) form.submit();
      });
    });
  });
})();
