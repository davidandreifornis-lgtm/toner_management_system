/**
 * Service: backend
 * Split out of the former app-logic.js — behavior unchanged.
 */
import { apiRequest } from "../core/api.js";
import { AppState } from "../core/state.js";
import { renderAlerts, triggerLowStockEmailCheck } from "../layout/notifications-panel.js";

// ==========================================
// 2. APPLICATION STATE
// ==========================================

// ==========================================
// 3. STORAGE SERVICE
// ==========================================
// Centralized persistence interface. Future PHP/MySQL backend migration replaces
// these methods with standard Fetch API calls without altering calling business logic.

// ==========================================
// BACKEND API LAYER (PHP + MySQL)
// Falls back to localStorage if API is offline
// ==========================================

export async function detectBackend() {
  try {
    const data = await apiRequest('health.php', { silent: true });
    AppState.useBackend = !!(data && data.ok);
  } catch (_) {
    AppState.useBackend = false;
  }
  return AppState.useBackend;
}

/** Secondary data: a failure here must not take the whole app down, but it is never faked. */
async function loadSecondary() {
  const [settings, units] = await Promise.all([
    apiRequest('app_settings.php', { silent: true }).catch(e => { console.warn('[Toner] app settings not loaded', e); return null; }),
    apiRequest('defective_units.php', { silent: true }).catch(e => { console.warn('[Toner] defective units not loaded', e); return null; }),
  ]);
  if (settings && settings.settings) AppState.appSettings = settings.settings;
  if (units) AppState.defectiveUnits = units.units || [];
}

export async function loadFromBackendSilent() {
  const [inv, tx] = await Promise.all([
    apiRequest('inventory.php', { silent: true }),
    apiRequest('transactions.php', { silent: true }),
    loadSecondary(),
  ]);
  AppState.inks = inv.items || [];
  AppState.transactions = tx.transactions || [];
  AppState.tickets = [];
  renderAlerts();
}

export async function loadFromBackend() {
  const [inv, tx] = await Promise.all([
    apiRequest('inventory.php', { loadingMessage: 'Refreshing data…' }),
    apiRequest('transactions.php', { silent: true }),
    loadSecondary(),
  ]);
  AppState.inks = inv.items || [];
  AppState.transactions = tx.transactions || [];
  AppState.tickets = [];
  renderAlerts();
  // Quiet email check: still alerts admins if stock remains low (respects the cooldown)
  triggerLowStockEmailCheck(false).catch(() => {});
}

export async function apiAddToner(payload) {
  return apiRequest('inventory.php', { method: 'POST', body: payload });
}

export async function apiUpdateToner(payload) {
  return apiRequest('inventory.php', { method: 'PUT', body: payload });
}

export async function apiRemoveToner(inkCode) {
  return apiRequest('inventory.php', {
    method: 'DELETE',
    body: { inkCode },
  });
}

export async function apiRecordDelivery(payload) {
  return apiRequest('delivery.php', { method: 'POST', body: payload });
}

export async function apiRecordRelease(payload, options = {}) {
  return apiRequest('release.php', {
    method: 'POST',
    body: payload,
    loadingMessage: options.loadingMessage || 'Issuing toner…',
    silent: !!options.silent,
  });
}

export async function apiRecordDefective(payload) {
  return apiRequest('defective.php', { method: 'POST', body: payload });
}

Object.assign(window, {
  detectBackend,
  loadFromBackendSilent,
  loadFromBackend,
  apiAddToner,
  apiUpdateToner,
  apiRemoveToner,
  apiRecordDelivery,
  apiRecordRelease,
  apiRecordDefective
});
