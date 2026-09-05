/*
 * MedLink marketing landing page behaviour.
 *
 * Two independent widgets, both progressive enhancements: with JavaScript off
 * the hero shows its first screenshot and the doctors grid shows its first page
 * of six, which is still a correct page.
 */
(function () {
  'use strict';

  var reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  /**
   * Hero phone screenshot rotator.
   */
  function initPhoneRotator() {
    var phone = document.querySelector('[data-ml-phone]');

    if (!phone || reduceMotion) {
      return;
    }

    var shots = phone.querySelectorAll('[data-ml-shot]');
    var dots = phone.querySelectorAll('[data-ml-shot-dot]');

    if (shots.length < 2) {
      return;
    }

    var current = 0;

    setInterval(function () {
      shots[current].classList.remove('is-active');
      if (dots[current]) {
        dots[current].classList.remove('is-active');
      }

      current = (current + 1) % shots.length;

      shots[current].classList.add('is-active');
      if (dots[current]) {
        dots[current].classList.add('is-active');
      }
    }, 3600);
  }

  /**
   * Doctors pager.
   *
   * The server renders every qualifying doctor, already grouped into pages of
   * six; this only toggles which group is visible. The controls are absent from
   * the markup entirely when there is a single page, so nothing runs here.
   */
  function initDoctorsPager() {
    var root = document.querySelector('[data-ml-doctors]');

    if (!root) {
      return;
    }

    var pages = root.querySelectorAll('[data-ml-doctors-page]');
    var previous = root.querySelector('[data-ml-doctors-prev]');
    var next = root.querySelector('[data-ml-doctors-next]');
    var status = root.querySelector('[data-ml-doctors-status]');

    if (pages.length < 2 || !previous || !next) {
      return;
    }

    var current = 0;

    function render() {
      for (var i = 0; i < pages.length; i++) {
        pages[i].hidden = i !== current;
      }

      previous.disabled = current === 0;
      next.disabled = current === pages.length - 1;

      if (status) {
        status.textContent = (current + 1) + ' / ' + pages.length;
      }
    }

    // In a right-to-left layout the "previous" arrow points right, but the
    // meaning is unchanged: it steps back through the groups.
    previous.addEventListener('click', function () {
      if (current > 0) {
        current--;
        render();
      }
    });

    next.addEventListener('click', function () {
      if (current < pages.length - 1) {
        current++;
        render();
      }
    });

    render();
  }

  function init() {
    initPhoneRotator();
    initDoctorsPager();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
