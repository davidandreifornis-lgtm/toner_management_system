/**
 * Service: stock-utils
 * Split out of the former app-logic.js — behavior unchanged.
 */
import { AppState } from "../core/state.js";
import { STOCK_STATUS } from "../data/constants.js";

// ==========================================
// 9. DATE FILTERING
// ==========================================
export function parseLocalDate(dateStr) {
  if (!dateStr) return null;
  const s = String(dateStr).trim();
  // Prefer YYYY-MM-DD as local calendar date (avoid UTC shift that drops rows from "This Month")
  const m = s.match(/^(\d{4})-(\d{2})-(\d{2})/);
  if (m) {
    return new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3]));
  }
  const d = new Date(s);
  if (Number.isNaN(d.getTime())) return null;
  return new Date(d.getFullYear(), d.getMonth(), d.getDate());
}

export function isDateInFilter(dateStr, filterType, fromStrOverride, toStrOverride) {
  if (!filterType || filterType === 'ALL') return true;
  if (!dateStr) return true;

  const itemDay = parseLocalDate(dateStr);
  if (!itemDay) return true;

  const now = new Date();
  const today = new Date(now.getFullYear(), now.getMonth(), now.getDate());

  if (filterType === 'TODAY') {
    return itemDay.getTime() === today.getTime();
  }

  if (filterType === 'WEEK') {
    const oneWeekAgo = new Date(today);
    oneWeekAgo.setDate(today.getDate() - 7);
    return itemDay >= oneWeekAgo && itemDay <= today;
  }

  if (filterType === 'MONTH') {
    return itemDay.getFullYear() === now.getFullYear() && itemDay.getMonth() === now.getMonth();
  }

  if (filterType === 'CUSTOM') {
    const fromStr = fromStrOverride !== undefined ? fromStrOverride : AppState.filters.transactionDateFrom;
    const toStr = toStrOverride !== undefined ? toStrOverride : AppState.filters.transactionDateTo;
    if (!fromStr && !toStr) return true;

    let ok = true;
    if (fromStr) {
      const fromDay = parseLocalDate(fromStr);
      ok = ok && fromDay && itemDay >= fromDay;
    }
    if (toStr) {
      const toDay = parseLocalDate(toStr);
      ok = ok && toDay && itemDay <= toDay;
    }
    return ok;
  }

  return true;
}

export function txnDateYmd(t) {
  const raw = (t.date || t.createdAt || '').toString();
  if (!raw) return '';
  const s = raw.replace(' ', 'T').split('T')[0];
  return /^\d{4}-\d{2}-\d{2}$/.test(s) ? s : '';
}

export function getColorSwatch(color) {
  const c = (color || '').toLowerCase();
  if (c.includes('black')) return 'bg-slate-900 border border-slate-700';
  if (c.includes('cyan')) return 'bg-cyan-400';
  if (c.includes('magenta')) return 'bg-fuchsia-500';
  if (c.includes('yellow')) return 'bg-amber-300';
  return 'bg-gradient-to-r from-cyan-400 via-fuchsia-500 to-amber-300';
}

export function resolveTonerDescription(inkCode) {
  const code = (inkCode || '').toUpperCase().trim();
  if (!code) return '';
  const inv = (AppState.inks || []).find(i => (i.inkCode || '').toUpperCase() === code);
  if (inv && inv.description) return String(inv.description).trim();
  return '';
}

export function resolveTonerSupplier(inkCode) {
  const code = (inkCode || '').toUpperCase().trim();
  if (!code) return '';
  const inv = (AppState.inks || []).find(i => (i.inkCode || '').toUpperCase() === code);
  if (inv && inv.supplier) return String(inv.supplier).trim();
  return '';
}

export function getKnownDepartments() {
  const set = new Set();
  (AppState.releaseLocations || []).forEach(r => {
    const d = (r.department || '').toUpperCase().trim();
    if (d) set.add(d);
  });
  (AppState.transactions || []).forEach(t => {
    if (t.type !== 'RELEASED' && t.type !== 'DEFECTIVE') return;
    const d = (t.department || '').toUpperCase().trim();
    if (d) set.add(d);
  });
  return [...set].sort();
}

export function parseDefectiveMeta(notes) {
  const raw = String(notes || '');
  const get = (key) => {
    const m = raw.match(new RegExp('\\[' + key + '\\]\\s*(.+)', 'i'));
    return m ? m[1].trim() : '';
  };
  const human = raw.split(/\n/).filter(line => !/^\s*\[(SENT_AT|RECV_AT|ACCEPTED_BY|RECORDED_BY)\]/i.test(line)).join('\n').trim();
  return { sentAt: get('SENT_AT'), receivedAt: get('RECV_AT'), acceptedByMeta: get('ACCEPTED_BY'), recordedByMeta: get('RECORDED_BY'), humanNotes: human };
}

export function getStockStatus(quantity, reorderLevel) {
  const qty = Number(quantity) || 0;
  const reorder = Number(reorderLevel) || 0;
  if (qty <= 0) return STOCK_STATUS.OUT_OF_STOCK;
  if (qty <= reorder) return STOCK_STATUS.LOW_STOCK;
  return STOCK_STATUS.IN_STOCK;
}

export function getUniqueTonerCodes() {
  const map = {};
  (AppState.inks || []).forEach(i => {
    const c = (i.inkCode || i.itemCode || '').trim();
    if (!c) return;
    const k = c.toUpperCase();
    if (!map[k]) {
      map[k] = {
        code: c,
        description: (i.description || '').trim(),
        qty: 0
      };
    }
    if (!map[k].description && i.description) {
      map[k].description = String(i.description).trim();
    }
    map[k].qty += Number(i.quantity) || 0;
  });
  return Object.values(map).sort((a, b) => {
    const da = (a.description || a.code).toLowerCase();
    const db = (b.description || b.code).toLowerCase();
    return da.localeCompare(db);
  });
}

/**
 * Canonical department name for a value stored on a ticket.
 * Exact (case-insensitive) match against the Locations master list; otherwise the value as stored.
 * No hard-coded aliases: what the database says is what is shown.
 */
export function resolveDepartmentCode(ticketDept) {
  const d = (ticketDept || '').toUpperCase().trim();
  if (!d) return null;
  const known = (AppState.releaseLocations || []).find(r => (r.department || '').toUpperCase().trim() === d);
  return known ? String(known.department).toUpperCase().trim() : d;
}

Object.assign(window, {
  parseLocalDate,
  isDateInFilter,
  txnDateYmd,
  getColorSwatch,
  resolveTonerDescription,
  resolveTonerSupplier,
  getKnownDepartments,
  parseDefectiveMeta,
  getStockStatus,
  getUniqueTonerCodes,
  resolveDepartmentCode
});


// ==========================================
// TICKET DEFECT SUMMARY (single source of truth for issued / flagged / replaced units)
// ==========================================
const _norm = (r) => String(r || '').trim().toUpperCase();
const _esc = (r) => r.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');

/** True when `candidate` is the ticket itself or one of its later batches (TKT-1, TKT-1-D2 ...). Exact, never fuzzy. */
export function isBatchOfTicket(ticketRef, candidate) {
  const t = _norm(ticketRef);
  return !!t && new RegExp('^' + _esc(t) + '(-D\\d+)?$').test(_norm(candidate));
}

/** Defective units (with serial numbers) recorded for one batch, oldest first. */
export function getUnitsForBatch(batchRef) {
  const t = _norm(batchRef);
  return (AppState.defectiveUnits || []).filter(u => _norm(u.batchRef) === t);
}

/**
 * Units replaced so far for one defective batch.
 * Uses the per-unit records; batches flagged before serial tracking existed have none,
 * so for those it falls back to the replacement receipts (RECEIVED rows named REPL-<batch ref>).
 */
export function getReplacedUnits(batchRef) {
  const units = getUnitsForBatch(batchRef);
  if (units.length) return units.filter(u => u.status === 'REPLACED').length;
  const target = 'REPL-' + _norm(batchRef);
  return (AppState.transactions || [])
    .filter(t => t.type === 'RECEIVED' && _norm(t.referenceNumber) === target)
    .reduce((n, t) => n + (Number(t.quantity) || 0), 0);
}

/**
 * Everything the UI needs to document one issuance ticket:
 * how many units were issued, which defective batches exist, how many are replaced, how many can still be flagged.
 */
export function getTicketDefectSummary(ticketRef) {
  const tx = AppState.transactions || [];
  const release = tx.find(t => t.type === 'RELEASED' && _norm(t.referenceNumber) === _norm(ticketRef)) || null;
  const issuedQty = release ? Math.max(1, Number(release.quantity) || 1) : 0;
  const batches = tx
    .filter(t => t.type === 'DEFECTIVE' && isBatchOfTicket(ticketRef, t.referenceNumber))
    .map(t => {
      const qty = Math.max(1, Number(t.quantity) || 1);
      const replaced = Math.min(qty, getReplacedUnits(t.referenceNumber));
      return { ref: t.referenceNumber, qty, replaced, outstanding: qty - replaced, status: String(t.status || 'DEFECTIVE').toUpperCase(), txn: t, units: getUnitsForBatch(t.referenceNumber), serials: getUnitsForBatch(t.referenceNumber).map(u => u.serialNumber).filter(Boolean) };
    });
  const flaggedQty = batches.reduce((n, b) => n + b.qty, 0);
  const replacedQty = batches.reduce((n, b) => n + b.replaced, 0);
  return { release, issuedQty, batches, flaggedQty, replacedQty, remainingQty: Math.max(0, issuedQty - flaggedQty) };
}
