/**
 * Modal: defective-replace
 * Split out of the former app-logic.js — behavior unchanged.
 */
import { apiRequest } from "../core/api.js";
import { escapeHTML } from "../core/format.js";
import { AppState } from "../core/state.js";
import { showToast } from "../core/toast.js";
import { loadAdminUsersForIssuance } from "./release.js";
import { loadFromBackend } from "../services/backend.js";
import { getReplacedUnits, getUnitsForBatch, resolveTonerDescription } from "../services/stock-utils.js";
import { renderCharts, renderDashboard } from "../views/dashboard.js";
import { renderInventory } from "../views/inventory.js";
import { renderTransactions } from "../views/transactions.js";

export async function openReceiveReplacementModal(ref, code) {
  // Everything below comes from the database records, never from the caller.
  const rec0 = (AppState.transactions || []).find(x => x.type === 'DEFECTIVE' && String(x.referenceNumber || '').trim().toUpperCase() === String(ref || '').trim().toUpperCase());
  const batchQty = Math.max(1, Number(rec0?.quantity) || 1);
  const unitRows = getUnitsForBatch(ref).filter(u => u.status === 'SENT_TO_SUPPLIER');
  // Batches flagged before serial tracking have no unit records: show anonymous rows for what is still owed.
  const legacyOwed = getUnitsForBatch(ref).length ? 0 : Math.max(0, batchQty - getReplacedUnits(ref));
  const owed = unitRows.length || legacyOwed || 1;
  await loadAdminUsersForIssuance().catch(() => {});
  document.getElementById('def-replace-ref').value = ref || '';
  document.getElementById('def-replace-code').value = code || '';
  document.getElementById('def-replace-ref-label').textContent = ref || '—';
  document.getElementById('def-replace-code-label').textContent = code || '—';
  document.getElementById('def-replace-desc-label').textContent = resolveTonerDescription(code) || '—';
  const outEl = document.getElementById('def-replace-outstanding');
  if (outEl) outEl.textContent = `${owed} of ${batchQty}`;
  const sub = document.getElementById('def-replace-subtitle');
  if (sub) sub.textContent = 'Stock increases by one for every unit you receive';
  renderReplacementRows(unitRows, legacyOwed || (unitRows.length ? 0 : 1), code);
  const me = AppState.currentUser;
  const rec = document.getElementById('def-replace-recorded-by');
  if (rec) rec.value = me ? (me.fullName ? `${me.fullName} (${me.username})` : me.username) : '';
  const sel = document.getElementById('def-replace-accepted-by');
  if (sel) {
    const users = AppState.adminUsers || [];
    const meUser = me?.username || '';
    sel.innerHTML = '<option value="">— Select admin —</option>' +
      users.map(u => {
        const label = u.fullName ? `${u.fullName} (${u.username})` : u.username;
        return `<option value="${escapeHTML(u.username)}">${escapeHTML(label)}</option>`;
      }).join('');
    if (meUser) sel.value = meUser;
  }
  const modal = document.getElementById('modal-defective-replace');
  if (modal) {
    modal.classList.remove('hidden');
    modal.style.display = 'flex';
  }
  document.body.classList.add('overflow-hidden');
}

function renderReplacementRows(unitRows, legacyCount, inkCode) {
  const host = document.getElementById('def-replace-units');
  if (!host) return;
  const rows = unitRows.length
    ? unitRows.map(u => ({ id: u.id, label: u.serialNumber ? `Replaces ${u.serialNumber}` : 'Replaces unit (serial not recorded)' }))
    : Array.from({ length: legacyCount }, (_, i) => ({ id: null, label: `Unit ${i + 1} (serial not recorded)` }));
  host.innerHTML = rows.map((r, i) => `
    <div class="def-repl-row rounded-xl border border-slate-200 p-3" data-unit-id="${r.id ?? ''}">
      <label class="flex items-center gap-2 text-sm font-semibold text-slate-800 cursor-pointer">
        <input type="checkbox" class="def-repl-take" checked>
        <span class="font-mono">${escapeHTML(r.label)}</span>
      </label>
      <div class="flex items-center gap-2 mt-2">
        <input type="text" class="def-repl-serial flex-1 min-w-0 px-3 py-2 text-sm font-mono uppercase rounded-lg border border-slate-200 focus:outline-none focus:ring-2 focus:ring-rose-500 disabled:bg-slate-100 disabled:text-slate-400" placeholder="New unit serial number" autocomplete="off" maxlength="100" aria-label="Serial number of the replacement for row ${i + 1}">
        <label class="shrink-0 inline-flex items-center gap-1.5 text-xs text-slate-600 cursor-pointer"><input type="checkbox" class="def-repl-none"> No serial</label>
      </div>
    </div>`).join('');
  const update = () => {
    let n = 0;
    host.querySelectorAll('.def-repl-row').forEach(row => {
      const take = row.querySelector('.def-repl-take').checked;
      const none = row.querySelector('.def-repl-none').checked;
      const inp = row.querySelector('.def-repl-serial');
      inp.disabled = !take || none;
      if (!take || none) inp.value = '';
      row.querySelector('.def-repl-none').disabled = !take;
      row.classList.toggle('opacity-60', !take);
      if (take) n++;
    });
    const sum = document.getElementById('def-replace-summary');
    if (sum) sum.textContent = n ? `Stock will increase by ${n} unit${n === 1 ? '' : 's'}.` : 'Tick at least one unit that arrived.';
    const btn = document.getElementById('btn-confirm-def-replace');
    if (btn) btn.disabled = n === 0;
  };
  host.querySelectorAll('input[type=checkbox]').forEach(c => c.addEventListener('change', update));
  update();
}

export function closeReceiveReplacementModal() {
  const modal = document.getElementById('modal-defective-replace');
  if (modal) {
    modal.classList.add('hidden');
    modal.style.display = 'none';
  }
  document.body.classList.remove('overflow-hidden');
}

export async function confirmReceiveReplacement() {
  const ref = document.getElementById('def-replace-ref')?.value || '';
  const acceptedBy = document.getElementById('def-replace-accepted-by')?.value || '';
  if (!ref) return;
  if (!acceptedBy) {
    showToast('Select the admin who accepted the replacement.', 'warning');
    return;
  }
  // One entry per unit that arrived, each with the NEW unit's serial number
  const code = (document.getElementById('def-replace-code')?.value || '').toUpperCase();
  const knownDefective = new Set((AppState.defectiveUnits || []).filter(u => u.serialNumber && String(u.inkCode || '').toUpperCase() === code).map(u => String(u.serialNumber).toUpperCase()));
  const knownReplacement = new Set((AppState.defectiveUnits || []).filter(u => u.replacementSerial && String(u.inkCode || '').toUpperCase() === code).map(u => String(u.replacementSerial).toUpperCase()));
  const seen = new Set();
  const units = [];
  const rows = [...document.querySelectorAll('#def-replace-units .def-repl-row')];
  for (const row of rows) {
    if (!row.querySelector('.def-repl-take').checked) continue;
    const noSerial = row.querySelector('.def-repl-none').checked;
    const inp = row.querySelector('.def-repl-serial');
    const serial = (inp.value || '').trim().replace(/\s+/g, ' ').toUpperCase();
    const entry = noSerial ? { noSerial: true } : { replacementSerial: serial };
    if (row.dataset.unitId) entry.unitId = Number(row.dataset.unitId);
    if (!noSerial) {
      if (!serial) { showToast('Enter the serial number of each replacement unit, or tick "No serial".', 'warning'); inp.focus(); return; }
      if (seen.has(serial)) { showToast(`Serial ${serial} is entered more than once.`, 'warning'); inp.focus(); return; }
      if (knownDefective.has(serial)) { showToast(`Serial ${serial} is a known defective unit and cannot be the replacement.`, 'warning'); inp.focus(); return; }
      if (knownReplacement.has(serial)) { showToast(`Serial ${serial} was already received as a replacement.`, 'warning'); inp.focus(); return; }
      seen.add(serial);
    }
    units.push(entry);
  }
  if (!units.length) { showToast('Tick at least one unit that arrived.', 'warning'); return; }
  const qty = units.length;
  try {
    const btn = document.getElementById('btn-confirm-def-replace');
    if (btn) { btn.disabled = true; btn.textContent = 'Saving…'; }
    const res = await apiRequest('defective.php', {
      method: 'POST',
      body: { action: 'receive_replacement', referenceNumber: ref, acceptedBy, units }
    });
    closeReceiveReplacementModal();
    await loadFromBackend();
    renderTransactions();
    renderInventory();
    renderDashboard();
    renderCharts();
    showToast(res.message || `Replacement received — stock +${qty}.`, 'success');
  } catch (e) {
    showToast(e.message || 'Failed to receive replacement.', 'error');
  } finally {
    const btn = document.getElementById('btn-confirm-def-replace');
    if (btn) { btn.disabled = false; btn.textContent = 'Confirm & add to stock'; }
  }
}

export function initDefectiveReplaceModalListeners() {
  const btnCloseDefRep = document.getElementById('btn-close-def-replace');

  if (btnCloseDefRep) btnCloseDefRep.addEventListener('click', closeReceiveReplacementModal);

  const btnCancelDefRep = document.getElementById('btn-cancel-def-replace');

  if (btnCancelDefRep) btnCancelDefRep.addEventListener('click', closeReceiveReplacementModal);

  const btnConfirmDefRep = document.getElementById('btn-confirm-def-replace');

  if (btnConfirmDefRep) btnConfirmDefRep.addEventListener('click', confirmReceiveReplacement);

  const defRepBackdrop = document.getElementById('modal-defective-replace-backdrop');

  if (defRepBackdrop) defRepBackdrop.addEventListener('click', closeReceiveReplacementModal);
}

Object.assign(window, {
  openReceiveReplacementModal,
  closeReceiveReplacementModal,
  confirmReceiveReplacement,
  initDefectiveReplaceModalListeners
});
