/**
 * Shared patient-initiated cancellation flow, used by the booking-confirmed
 * screen (confirmed.js) and the dashboard's active-appointment list
 * (search.js) so neither duplicates the confirmation modal or the
 * MedLinkApi.cancelVisit call. Built on the shared MedLinkDialog helper
 * (public/js/patient/dialog.js), mirroring how the staff app's
 * askCancellationReason() builds a custom body on top of its own shared
 * dialog() (public/js/staff/ui.js).
 */
window.MedLinkCancelVisit = (function () {
  'use strict';

  function reasonBody() {
    const wrap = document.createElement('div');

    const p = document.createElement('p');
    p.className = 'mb-2';
    p.textContent = 'هل تريد إلغاء هذا الموعد؟';
    wrap.appendChild(p);

    const label = document.createElement('label');
    label.className = 'form-label small text-muted';
    label.setAttribute('for', 'mlCancelVisitReason');
    label.textContent = 'سبب الإلغاء';
    wrap.appendChild(label);

    const textarea = document.createElement('textarea');
    textarea.id = 'mlCancelVisitReason';
    textarea.className = 'form-control';
    textarea.maxLength = 255;
    textarea.rows = 3;
    textarea.placeholder = 'اكتب السبب هنا...';
    wrap.appendChild(textarea);

    return { wrap, textarea };
  }

  /**
   * Opens the shared confirmation modal with a free-text reason field
   * (server caps it at 255 chars — CancelVisitRequest, reason stays
   * optional), and on confirmation calls
   * MedLinkApi.cancelVisit(id, reason || undefined). Resolves `true` once
   * the visit is cancelled, `false` if the patient dismissed the modal
   * without confirming. Callers chain their own post-cancel behavior onto
   * the resolved promise and their own alert-on-failure onto its rejection.
   */
  function promptAndCancelVisit(visitId) {
    const { wrap, textarea } = reasonBody();

    return MedLinkDialog.confirm({
      title: 'إلغاء الموعد',
      body: wrap,
      confirmLabel: 'تأكيد الإلغاء',
      confirmClass: 'ml-btn-danger-outline',
    }).then((confirmed) => {
      if (!confirmed) return false;

      const reason = textarea.value.trim();
      return MedLinkApi.cancelVisit(visitId, reason || undefined).then(() => true);
    });
  }

  return { promptAndCancelVisit };
})();
