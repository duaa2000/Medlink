/**
 * Tablet-only expand/collapse for the icon rail (md–xl).
 *
 * The toggle has no effect below md (off-canvas drawer, already full labels)
 * or at xl+ (already the permanent labelled column) — CSS scopes
 * `.is-expanded` to the md–xl range alone, so this script only ever needs to
 * flip one class and remember the choice for the next page.
 */
(function () {
  'use strict';

  const sidebar = document.querySelector('.ml-sidebar');
  const toggle = document.getElementById('mlSidebarToggle');

  const Ui = window.MedLinkStaffUi;
  const logoutForm = document.querySelector('.ml-logout')?.closest('form');

  if (logoutForm && Ui) {
    logoutForm.addEventListener('submit', (event) => {
      event.preventDefault();
      Ui.dialog({
        title: 'تأكيد تسجيل الخروج',
        body: 'سيتم تسجيل خروجك من حساب العيادة.',
        confirmLabel: 'تسجيل الخروج',
        confirmClass: 'ml-btn-warn',
      }).then((confirmed) => {
        if (confirmed) logoutForm.submit();
      });
    });
  }

  if (!sidebar || !toggle) return;

  const STORAGE_KEY = 'ml-staff-sidebar-expanded';

  function apply(expanded) {
    sidebar.classList.toggle('is-expanded', expanded);
    toggle.setAttribute('aria-expanded', String(expanded));
    toggle.setAttribute('aria-label', expanded ? 'طي القائمة الجانبية' : 'توسيع القائمة الجانبية');
  }

  let expanded = false;
  try {
    expanded = window.localStorage.getItem(STORAGE_KEY) === '1';
  } catch (e) {
    // Private browsing or storage disabled — default to collapsed.
  }
  apply(expanded);

  toggle.addEventListener('click', () => {
    expanded = !expanded;
    apply(expanded);
    try {
      window.localStorage.setItem(STORAGE_KEY, expanded ? '1' : '0');
    } catch (e) {
      // Nothing to persist to — the toggle still works for this page view.
    }
  });
})();
