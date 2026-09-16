/**
 * The always-visible navbar "البحث عن طبيب" tab (layouts/patient.blade.php).
 * On the dashboard itself, jump straight to the doctors list instead of a
 * full reload — the active-appointments cards above it can push that list
 * well below the fold. Any other page falls through to a normal navigation,
 * landing on the dashboard with the browser's own anchor scroll.
 */
(function () {
  'use strict';

  const link = document.getElementById('mlNavSearchDoctors');
  if (!link) return;

  function scrollToDoctors() {
    const target = document.getElementById('ml-doctors-section');
    if (target) target.scrollIntoView({ behavior: 'smooth', block: 'start' });
    return target;
  }

  link.addEventListener('click', (event) => {
    if (!scrollToDoctors()) return;
    event.preventDefault();
  });

  // Landing here from another page: the browser's own anchor jump fires
  // before search.js's active-visit/doctor fetches finish filling the page
  // above this section, so it lands short. One retry once they've had time
  // to resolve gets back to the same spot the in-page click reaches. Not
  // gated on the `load` event — this script runs at the end of the body, by
  // which point `load` may already have fired.
  if (window.location.hash === '#ml-doctors-section') {
    setTimeout(scrollToDoctors, 400);
  }
})();
