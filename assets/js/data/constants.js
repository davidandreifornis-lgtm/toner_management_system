/**
 * Data: constants
 * Split out of the former app-logic.js — behavior unchanged.
 */
import { getApiBase } from "../core/state.js";

export const API_BASE = getApiBase();

// ==========================================
// 1. CONSTANTS
// ==========================================
export const STORAGE_KEYS = {
  INKS: 'inventoryToners_v2',
  TRANSACTIONS: 'inventoryTransactions_v3',
  TICKETS: 'inventoryTickets_v2',
  SETTINGS: 'inventorySettings'
};

export const STOCK_STATUS = {
  IN_STOCK: 'IN STOCK',
  LOW_STOCK: 'LOW STOCK',
  OUT_OF_STOCK: 'OUT OF STOCK'
};

// Departments and locations are NOT defined here: they come from the database (api/locations.php -> AppState.releaseLocations).
