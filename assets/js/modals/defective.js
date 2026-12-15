/**
 * Modal: defective
 * Split out of the former app-logic.js — behavior unchanged.
 */
import { escapeHTML, formatDateTime, normalizeRefNumber } from "../core/format.js";
import { navigateTo } from "../core/router.js";
import { AppState } from "../core/state.js";
import { showToast } from "../core/toast.js";
import { pushNotification, renderAlerts } from "../layout/notifications-panel.js";
import { apiRecordDefective, loadFromBackend } from "../services/backend.js";
import { TicketService } from "../services/ticket-service.js";
import { getTicketDefectSummary } from "../services/stock-utils.js";
import { renderCharts, renderDashboard } from "../views/dashboard.js";
import { renderInventory } from "../views/inventory.js";
import { renderTransactions } from "../views/transactions.js";

// ==========================================
// DEFECTIVE RETURN MODAL
// ==========================================
export function resetDefectiveModal() {
  document.getElementById('defective-step-search')?.classList.remove('hidden');
  document.getElementById('defective-step-error')?.classList.add('hidden');
  document.getElementById('defective-step-preview')?.classList.add('hidden');
  document.getElementById('defective-step-success')?.classList.add('hidden');
  AppState.activeDefectiveTxn = null;
  AppState.activeDefectiveSummary = null;
  const notes = document.getElementById('modal-def-notes');
  if (notes) notes.value = '';
}

export function openDefectiveModal() {
  resetDefectiveModal();
  const modal = document.getElementById('modal-defective');
  const backdrop = document.getElementById('modal-backdrop');
  if (backdrop) backdrop.classList.remove('hidden');
  if (modal) modal.classList.remove('hidden');
  const input = document.getElementById('modal-def-ref');
  if (input) { input.value = ''; setTimeout(() => input.focus(), 80); }
}

export function closeDefectiveModal() {
  const modal = document.getElementById('modal-defective');
  if (modal) modal.classList.add('hidden');
  const anyOpen = document.querySelector('.modal-card:not(.hidden)');
  const backdrop = document.getElementById('modal-backdrop');
  if (backdrop && !anyOpen) backdrop.classList.add('hidden');
  AppState.activeDefectiveTxn = null;
  AppState.activeDefectiveSummary = null;
}

export function showDefectiveError(ref, title, desc) {
  const er = document.getElementById('defective-error-ref');
  const et = document.getElementById('defective-error-title');
  const ed = document.getElementById('defective-error-desc');
  if (er) er.textContent = ref || '—';
  if (et) et.textContent = title || 'Not Found';
  if (ed) ed.textContent = desc || '';
  document.getElementById('defective-step-search')?.classList.remove('hidden');
  document.getElementById('defective-step-error')?.classList.remove('hidden');
  document.getElementById('defective-step-preview')?.classList.add('hidden');
  document.getElementById('defective-step-success')?.classList.add('hidden');
}

/** One serial field per defective unit; keeps already-typed values when the quantity changes. */
export function renderDefectiveSerialInputs(count) {
  const host = document.getElementById('m-def-serials');
  if (!host) return;
  const prev = [...host.querySelectorAll('.def-serial-row')].map(r => ({
    serial: r.querySelector('.def-serial-input')?.value || '',
    none: !!r.querySelector('.def-serial-none')?.checked,
  }));
  const n = Math.max(0, Math.min(Number.isInteger(count) ? count : 0, 200));
  host.innerHTML = Array.from({ length: n }, (_, i) => `
    <div class="def-serial-row flex items-center gap-2">
      <span class="w-14 shrink-0 text-xs font-semibold text-slate-500">Unit ${i + 1}</span>
      <input type="text" class="def-serial-input flex-1 min-w-0 px-3 py-2 text-sm font-mono uppercase rounded-lg border border-slate-200 focus:outline-none focus:ring-2 focus:ring-rose-500 disabled:bg-slate-100 disabled:text-slate-400" placeholder="Serial number" autocomplete="off" maxlength="100" aria-label="Serial number of unit ${i + 1}">
      <label class="shrink-0 inline-flex items-center gap-1.5 text-xs text-slate-600 cursor-pointer"><input type="checkbox" class="def-serial-none"> No serial</label>
    </div>`).join('');
  host.querySelectorAll('.def-serial-row').forEach((row, i) => {
    const inp = row.querySelector('.def-serial-input');
    const chk = row.querySelector('.def-serial-none');
    if (prev[i]) { inp.value = prev[i].serial; chk.checked = prev[i].none; }
    const sync = () => { inp.disabled = chk.checked; if (chk.checked) inp.value = ''; };
    chk.addEventListener('change', sync);
    sync();
  });
}

/** Reads the serial rows -> [{ serial, noSerial }] or null (with a toast) when something is missing/duplicated. */
export function collectDefectiveSerials(inkCode) {
  const rows = [...document.querySelectorAll('#m-def-serials .def-serial-row')];
  const seen = new Set();
  const known = new Set((AppState.defectiveUnits || [])
    .filter(u => u.serialNumber && String(u.inkCode || '').toUpperCase() === String(inkCode || '').toUpperCase())
    .map(u => String(u.serialNumber).toUpperCase()));
  const out = [];
  for (let i = 0; i < rows.length; i++) {
    const inp = rows[i].querySelector('.def-serial-input');
    const noSerial = !!rows[i].querySelector('.def-serial-none')?.checked;
    const serial = (inp.value || '').trim().replace(/\s+/g, ' ').toUpperCase();
    if (!noSerial && !serial) {
      showToast(`Enter the serial number for unit ${i + 1}, or tick "No serial".`, 'warning');
      inp.focus();
      return null;
    }
    if (serial) {
      if (seen.has(serial)) { showToast(`Serial ${serial} is entered more than once.`, 'warning'); inp.focus(); return null; }
      if (known.has(serial)) { showToast(`Serial ${serial} is already recorded as a defective unit.`, 'warning'); inp.focus(); return null; }
      seen.add(serial);
    }
    out.push(noSerial ? { noSerial: true } : { serial });
  }
  return out;
}

export function searchDefectiveIssuance(refNumber) {
  const normalized = normalizeRefNumber(refNumber);
  if (!normalized) {
    showToast('Please enter an issuance ticket number.', 'warning');
    return;
  }

  const sum = getTicketDefectSummary(normalized);

  if (!sum.release) {
    showDefectiveError(
      normalized,
      'Issuance Not Found',
      'No completed stock issuance matches this ticket. Process the release first, then flag it.'
    );
    return;
  }

  if (sum.remainingQty <= 0) {
    showDefectiveError(
      normalized,
      'All Units Already Flagged',
      `All ${sum.issuedQty} unit(s) issued on this ticket are already flagged as defective (${sum.batches.map(b => b.ref + ' ×' + b.qty).join(', ')}).`
    );
    return;
  }

  const primary = sum.release;
  AppState.activeDefectiveTxn = primary;
  AppState.activeDefectiveSummary = sum;

  document.getElementById('m-def-ref').textContent = primary.referenceNumber;
  document.getElementById('m-def-code').textContent = primary.inkCode || '—';
  document.getElementById('m-def-dept').textContent = primary.department || '—';
  document.getElementById('m-def-loc').textContent = primary.location || '—';
  document.getElementById('m-def-qty').textContent = `${sum.issuedQty} unit${sum.issuedQty === 1 ? '' : 's'}`;
  document.getElementById('m-def-remaining').textContent = `${sum.remainingQty} unit${sum.remainingQty === 1 ? '' : 's'}`;
  document.getElementById('m-def-date').textContent = formatDateTime(primary.createdAt || primary.date);

  const flaggedRow = document.getElementById('m-def-flagged-row');
  if (flaggedRow) flaggedRow.classList.toggle('hidden', sum.flaggedQty === 0);
  const flaggedEl = document.getElementById('m-def-flagged');
  if (flaggedEl) flaggedEl.textContent = `${sum.flaggedQty} unit${sum.flaggedQty === 1 ? '' : 's'}`;

  const batchesEl = document.getElementById('m-def-batches');
  if (batchesEl) {
    if (sum.batches.length) {
      batchesEl.innerHTML = sum.batches.map(b => {
        const state = b.status === 'REPLACED' ? 'replaced' : b.status === 'SENT_TO_SUPPLIER' ? `with supplier${b.replaced ? `, ${b.replaced} back` : ''}` : 'awaiting action';
        const ser = b.serials && b.serials.length ? `<div class="text-[11px] text-slate-500 font-mono">${b.serials.map(escapeHTML).join(', ')}</div>` : '';
        return `<div class="px-3 py-2"><div class="flex justify-between gap-2"><span class="font-mono font-semibold text-slate-800">${escapeHTML(b.ref)}</span><span>${b.qty} unit${b.qty === 1 ? '' : 's'} · ${state}</span></div>${ser}</div>`;
      }).join('');
      batchesEl.classList.remove('hidden');
    } else {
      batchesEl.classList.add('hidden');
      batchesEl.innerHTML = '';
    }
  }

  const qtyInput = document.getElementById('modal-def-qty');
  if (qtyInput) {
    qtyInput.max = String(sum.remainingQty);
    qtyInput.value = '1';
  }
  renderDefectiveSerialInputs(1);
  const maxEl = document.getElementById('m-def-qty-max');
  if (maxEl) maxEl.textContent = String(sum.remainingQty);
  const hint = document.getElementById('m-def-qty-hint');
  if (hint) {
    hint.textContent = sum.flaggedQty > 0
      ? `This will be recorded as a separate batch (${normalized}-D${sum.batches.length + 1}) so earlier batches stay intact.`
      : 'Defective units are not returned to usable stock.';
  }

  document.getElementById('defective-step-search')?.classList.remove('hidden');
  document.getElementById('defective-step-error')?.classList.add('hidden');
  document.getElementById('defective-step-preview')?.classList.remove('hidden');
  document.getElementById('defective-step-success')?.classList.add('hidden');
}

export function initDefectiveModalListeners() {
  const quickDefective = document.getElementById('quick-btn-defective');

  if (quickDefective) quickDefective.addEventListener('click', openDefectiveModal);

  // Defective modal controls
  const btnCloseDef = document.getElementById('btn-close-defective-modal');

  if (btnCloseDef) btnCloseDef.addEventListener('click', closeDefectiveModal);

  const btnCancelDef = document.getElementById('btn-modal-cancel-def');

  if (btnCancelDef) btnCancelDef.addEventListener('click', closeDefectiveModal);

  const btnSearchDef = document.getElementById('btn-modal-search-def');

  const modalDefRef = document.getElementById('modal-def-ref');

  if (btnSearchDef && modalDefRef) {
    btnSearchDef.addEventListener('click', () => searchDefectiveIssuance(modalDefRef.value));
    modalDefRef.addEventListener('keypress', (e) => {
      if (e.key === 'Enter') { e.preventDefault(); searchDefectiveIssuance(modalDefRef.value); }
    });
  }

  const btnProcessDef = document.getElementById('btn-modal-process-def');

  if (btnProcessDef) {
    btnProcessDef.addEventListener('click', () => {
      if (!AppState.activeDefectiveTxn) return;
      const notes = document.getElementById('modal-def-notes')?.value || '';
      const refNum = AppState.activeDefectiveTxn.referenceNumber;
      const sum = AppState.activeDefectiveSummary;
      const qty = parseInt(document.getElementById('modal-def-qty')?.value, 10);
      if (!Number.isInteger(qty) || qty < 1) {
        showToast('Enter how many units are defective (at least 1).', 'warning');
        return;
      }
      if (sum && qty > sum.remainingQty) {
        showToast(`Only ${sum.remainingQty} of ${sum.issuedQty} unit(s) can still be flagged on this ticket.`, 'warning');
        return;
      }
      const units = collectDefectiveSerials(AppState.activeDefectiveTxn.inkCode);
      if (!units) return;
      btnProcessDef.disabled = true;
      (async () => {
        try {
          if (AppState.useBackend) {
            const res = await apiRecordDefective({ action: 'flag', referenceNumber: refNum, units, notes });
            await loadFromBackend();
            renderDashboard(); renderInventory(); renderTransactions(); renderCharts(); renderAlerts();
            showToast(res.message || `${qty} unit(s) on ${refNum} flagged as defective.`, 'success');
            pushNotification('warning', 'Defective Return', `${qty} unit(s) on ticket ${refNum} marked defective.`, { source: 'action', referenceNumber: refNum, action: { type: 'issue' } });
            const label = document.getElementById('m-def-success-ref');
            if (label) label.textContent = `${res.referenceNumber || refNum} (${qty} of ${res.issuedQty || qty} unit${(res.issuedQty || qty) === 1 ? '' : 's'})`;
          } else {
            const ok = TicketService.processDefectiveReturn(refNum, notes);
            if (!ok) return;
          }
          document.getElementById('defective-step-search')?.classList.add('hidden');
          document.getElementById('defective-step-error')?.classList.add('hidden');
          document.getElementById('defective-step-preview')?.classList.add('hidden');
          document.getElementById('defective-step-success')?.classList.remove('hidden');
        } catch (e) {
          showToast(e.message || 'Failed to flag defective.', 'error');
        } finally {
          btnProcessDef.disabled = false;
        }
      })();
    });
  }

  const syncSerialRows = () => {
    const sum = AppState.activeDefectiveSummary;
    let n = parseInt(document.getElementById('modal-def-qty')?.value, 10);
    if (!Number.isInteger(n) || n < 1) n = 0;
    if (sum && n > sum.remainingQty) n = sum.remainingQty;
    renderDefectiveSerialInputs(n);
  };
  document.getElementById('modal-def-qty')?.addEventListener('input', syncSerialRows);
  document.getElementById('btn-def-qty-all')?.addEventListener('click', () => {
    const sum = AppState.activeDefectiveSummary;
    const input = document.getElementById('modal-def-qty');
    if (sum && input) { input.value = String(sum.remainingQty); syncSerialRows(); }
  });

  const btnDefDone = document.getElementById('btn-defective-done');

  if (btnDefDone) btnDefDone.addEventListener('click', () => {
    closeDefectiveModal();
    AppState.filters.transactionType = 'DEFECTIVE';
    navigateTo('transactions');
  });

  const btnDefErrBack = document.getElementById('btn-defective-error-back');

  if (btnDefErrBack) btnDefErrBack.addEventListener('click', () => {
    resetDefectiveModal();
    const input = document.getElementById('modal-def-ref');
    if (input) { input.value = ''; input.focus(); }
  });

  document.querySelectorAll('.sample-def-ref').forEach(btn => {
    btn.addEventListener('click', () => {
      const ref = btn.getAttribute('data-ref');
      const input = document.getElementById('modal-def-ref');
      if (input) input.value = ref;
      searchDefectiveIssuance(ref);
    });
  });
}

Object.assign(window, {
  renderDefectiveSerialInputs,
  collectDefectiveSerials,
  resetDefectiveModal,
  openDefectiveModal,
  closeDefectiveModal,
  showDefectiveError,
  searchDefectiveIssuance,
  initDefectiveModalListeners
});
