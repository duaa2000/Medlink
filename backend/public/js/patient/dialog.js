/**
 * Shared confirmation-modal helper for the patient Blade dashboard, mirroring
 * the structure and behavior of `dialog()` in public/js/staff/ui.js (the
 * staff app's own equivalent) — same modal skeleton, same Promise<boolean>
 * contract — but built with the patient app's own CSS classes. The two apps
 * are deliberately separate presentational layers, so this is a parallel
 * implementation, not a shared import.
 */
window.MedLinkDialog = (function () {
  'use strict';

  function el(tag, className, text) {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined && text !== null) node.textContent = text;
    return node;
  }

  /**
   * A modal that resolves true only on an explicit click of its confirm
   * button. Dismissing it in any other way (close button, backdrop, Esc,
   * the outline "تراجع" button) resolves false, so a confirmation is never
   * inferred from a stray close.
   *
   * `options`: `title`, `body` (string or an Element for a custom body,
   * e.g. a form field), `cancelLabel`, `confirmLabel`, `confirmClass`
   * (defaults to `ml-btn-primary`; pass `ml-btn-danger-outline` for the
   * cautionary confirmations — this app has no `ml-btn-warn`).
   */
  function confirm(options) {
    return new Promise((resolve) => {
      const host = el('div', 'modal fade');
      host.setAttribute('tabindex', '-1');
      host.setAttribute('aria-modal', 'true');

      const dialogEl = el('div', 'modal-dialog modal-dialog-centered'
        + (options.size ? ' modal-' + options.size : ''));
      const content = el('div', 'modal-content');

      const header = el('div', 'modal-header border-0 pb-0');
      header.appendChild(el('h5', 'modal-title fw-bold', options.title));
      const close = el('button', 'btn-close');
      close.type = 'button';
      close.setAttribute('data-bs-dismiss', 'modal');
      close.setAttribute('aria-label', 'إغلاق');
      header.appendChild(close);
      content.appendChild(header);

      const body = el('div', 'modal-body');
      if (typeof options.body === 'string') {
        body.appendChild(el('p', 'mb-0', options.body));
      } else if (options.body) {
        body.appendChild(options.body);
      }
      content.appendChild(body);

      const footer = el('div', 'modal-footer border-0 pt-0 gap-2');
      const cancelBtn = el('button', 'btn ml-btn-outline', options.cancelLabel || 'تراجع');
      cancelBtn.type = 'button';
      cancelBtn.setAttribute('data-bs-dismiss', 'modal');
      footer.appendChild(cancelBtn);

      const confirmBtn = el('button', 'btn ' + (options.confirmClass || 'ml-btn-primary'), options.confirmLabel || 'تأكيد');
      confirmBtn.type = 'button';
      footer.appendChild(confirmBtn);
      content.appendChild(footer);

      dialogEl.appendChild(content);
      host.appendChild(dialogEl);
      document.body.appendChild(host);

      const modal = new window.bootstrap.Modal(host);
      let confirmed = false;

      confirmBtn.addEventListener('click', () => {
        confirmed = true;
        modal.hide();
      });
      host.addEventListener('hidden.bs.modal', () => {
        host.remove();
        resolve(confirmed);
      });

      modal.show();
      // Focus the safe option, not the destructive one.
      host.addEventListener('shown.bs.modal', () => cancelBtn.focus(), { once: true });
    });
  }

  return { confirm };
})();
