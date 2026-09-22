/**
 * The laptop keyboard shortcuts shown in the footer hint bar.
 *
 * Bound only at >= 1200px, the width at which that bar is visible — a tablet
 * user must never have a shortcut they cannot see documented. The binding is
 * re-evaluated on resize, so rotating a tablet into a wide layout picks them
 * up without a reload.
 *
 * Keys never fire while the caret is in a field or a dialog is open: Space in
 * a name input must type a space, not call the next patient.
 */
window.MedLinkStaffShortcuts = (function () {
  'use strict';

  const WIDE = '(min-width: 1200px)';

  function isTyping(target) {
    if (!target) return false;
    const tag = target.tagName;
    return tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || target.isContentEditable;
  }

  function dialogOpen() {
    return document.querySelector('.modal.show, .offcanvas.show') !== null;
  }

  /**
   * `handlers` may carry: space, enter, newPatient (a URL), search (an input
   * to focus on "/"), prevDay, nextDay, today, escape (a URL or function).
   */
  function bind(handlers) {
    document.addEventListener('keydown', (event) => {
      if (!window.matchMedia(WIDE).matches) return;
      if (event.metaKey || event.ctrlKey || event.altKey) return;
      if (dialogOpen()) return;

      // "/" focuses search even from a non-field, but never from inside one.
      if (event.key === '/' && handlers.search && !isTyping(event.target)) {
        event.preventDefault();
        handlers.search.focus();
        handlers.search.select();
        return;
      }

      if (isTyping(event.target)) return;

      switch (event.key) {
        case ' ':
          if (handlers.space) { event.preventDefault(); handlers.space(); }
          break;
        case 'Enter':
          if (handlers.enter) { event.preventDefault(); handlers.enter(); }
          break;
        case 'ArrowRight':
          // RTL: the right arrow points at the earlier day.
          if (handlers.prevDay) { event.preventDefault(); handlers.prevDay(); }
          break;
        case 'ArrowLeft':
          if (handlers.nextDay) { event.preventDefault(); handlers.nextDay(); }
          break;
        default:
          break;
      }

      const key = event.key.toLowerCase();
      if (key === 'n' && handlers.newPatient) {
        event.preventDefault();
        window.location.href = handlers.newPatient;
      }
      if (key === 't' && handlers.today) {
        event.preventDefault();
        handlers.today();
      }
      if (event.key === 'Escape' && handlers.escape) {
        event.preventDefault();
        if (typeof handlers.escape === 'function') handlers.escape();
        else window.location.href = handlers.escape;
      }
    });
  }

  return { bind };
})();
