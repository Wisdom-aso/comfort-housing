// Comfort Housing — frontend config. The ONLY file you edit per environment.
//
// API_BASE = URL of the PHP backend (a DIFFERENT origin from this frontend).
//   XAMPP (dev):   "http://localhost/comfort-housing/backend/api.php"
//   Render (prod): "https://YOUR-API.onrender.com/api.php"      (".../api" also works)
//
// Interswitch merchant code / pay-item ID / mode live in the BACKEND .env and are delivered by the API
// (POST /bookings -> payment). Nothing payment-related is trusted from this file.
window.CH_CONFIG = {
  API_BASE: "http://localhost/comfort-housing/backend/api.php",
};
