/**
 * Global toast for real patient-facing events (booking confirmed, visit
 * cancelled, ...), on every authenticated patient page.
 *
 * Reuses the same SSE channel already driving queue.js/confirmed.js/search.js
 * (MedLinkApi.subscribeLive, docs/PATIENT_SSE_DOCS.md §11) purely as a "check
 * again" signal, then reads /patient/api/notifications for the Arabic label
 * to show — no separate push channel, per NOTIFICATION_SYSTEM_PLAN.md §5.2
 * (FCM is mobile-only; the browser has no Firebase integration).
 *
 * The first notification seen after load is only used to seed a baseline, so
 * a page load never toasts for history that already existed — only for a
 * notification that appears after that baseline was taken.
 */
(function () {
  'use strict';

  let lastSeenId = null;
  let seeded = false;

  function ensureContainer() {
    let container = document.getElementById('mlToastContainer');
    if (!container) {
      container = document.createElement('div');
      container.id = 'mlToastContainer';
      container.className = 'ml-toast-container';
      container.setAttribute('aria-live', 'polite');
      document.body.appendChild(container);
    }
    return container;
  }

  function showToast(message) {
    const container = ensureContainer();
    const toast = document.createElement('div');
    toast.className = 'ml-toast';
    toast.textContent = message;
    container.appendChild(toast);

    requestAnimationFrame(() => toast.classList.add('is-visible'));

    setTimeout(() => {
      toast.classList.remove('is-visible');
      setTimeout(() => toast.remove(), 300);
    }, 5000);
  }

  function checkForNewNotification() {
    MedLinkApi.notifications('per_page=1').then((res) => {
      const latest = res.data && res.data.items && res.data.items[0];
      if (!latest) {
        seeded = true;
        return;
      }

      if (!seeded) {
        lastSeenId = latest.id;
        seeded = true;
        return;
      }

      if (latest.id !== lastSeenId) {
        lastSeenId = latest.id;
        showToast(latest.label);
      }
    }).catch(() => { /* a missed check is caught by the next SSE hint */ });
  }

  checkForNewNotification();
  MedLinkApi.subscribeLive(checkForNewNotification);
})();
