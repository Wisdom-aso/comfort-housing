// data.js — shared helpers only. All listings, users, bookings and media now come from the PHP API.
const N = n => "₦" + Number(n || 0).toLocaleString("en-NG");
const HOSTEL_TYPES = ["Self-contain", "Single Room", "2-Bedroom Flat"];
const PLACEHOLDER = "data:image/svg+xml;utf8," + encodeURIComponent(
  '<svg xmlns="http://www.w3.org/2000/svg" width="900" height="675" viewBox="0 0 900 675"><rect width="900" height="675" fill="#dbeafe"/><g fill="none" stroke="#1d4ed8" stroke-width="14" stroke-linecap="round" stroke-linejoin="round" opacity=".5"><path d="M300 360l150-120 150 120v120H300z"/><path d="M410 480V400h80v80"/></g></svg>');

// Escapes text for HTML. NEVER put user-provided text inside inline on*="" handlers (entities are decoded before JS runs).
function esc(s) {
  return String(s ?? "").replace(/[<>&"']/g, c => ({ "<": "&lt;", ">": "&gt;", "&": "&amp;", '"': "&quot;", "'": "&#39;" }[c]));
}
function fmtDate(iso) { if (!iso) return ""; const d = new Date(iso); return isNaN(d) ? "" : d.toLocaleString("en-NG", { dateStyle: "medium", timeStyle: "short" }); }
