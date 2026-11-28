# Comfort Housing | LAUTECH

Escrow-protected student housing. **Static frontend** + **single-file PHP API** (`backend/api.php`) + **MySQL**, paid through **Interswitch Web Checkout (IPG)**.

```
comfort-housing/
├── backend/                 PHP API (deploy as Docker on Render)
│   ├── api.php              the whole backend: routes, MySQL auto-setup, Interswitch, escrow, uploads, Google Maps
│   ├── .env.example         every setting (copy to .env for XAMPP)
│   ├── .htaccess            blocks .env, forwards Authorization header, /api/* pretty URLs
│   ├── Dockerfile + docker-entrypoint.sh
│   └── .dockerignore
├── frontend/                static site (any host; different origin from the API)
│   ├── index.html, admin.html, styles.css
│   ├── config.js            <- the only file to edit: API_BASE
│   ├── api.js               fetch wrapper (Bearer token)
│   ├── auth.js, media.js, data.js, isw-webpay.js
│   └── app.js (students), admin.js (landlords)
└── render.yaml              Render blueprint (API + static site)
```

> **Verification status:** the JavaScript was syntax-checked, but the build environment had **no PHP or MySQL**, so `api.php` has not been executed. Before anything else run `php -l backend/api.php` and then the smoke test in [§9](#9-smoke-test). Fix anything it reports before the demo.

---

## 1. How it works

1. **Student** signs up, opens a hostel, taps **Pay into Escrow**.
2. Frontend calls `POST /bookings`. The **server** creates the booking, generates the `txn_ref` and a 6‑digit key‑handover code, decides the **amount in kobo**, and returns the Interswitch payment parameters.
3. Frontend opens the Interswitch inline popup (`webpayCheckout`) with those parameters.
4. When the popup finishes, frontend calls `POST /bookings/{ref}/verify`. The **server re-queries Interswitch** (`gettransaction.json`) and only moves the booking to `held` if **ResponseCode = 00 and the amount matches exactly**. The browser result is never trusted.
5. Student receives the 6‑digit code. At the hostel, after getting keys, the student (or the landlord, with the code the student tells them) enters it → `POST /bookings/{ref}/release` → status `released`, vacancy −1, payout queued.
6. Five wrong codes lock the escrow (brute-force protection). Unpaid reservations expire after 30 minutes.

Booking states: `pending_payment → held → released` (also `cancelled`, `flagged` for amount mismatch).

## 2. Run locally with XAMPP (two origins)

**Backend** (`http://localhost`)

1. Copy the `backend/` folder to `C:\xampp\htdocs\comfort-housing\backend\`.
2. Copy `.env.example` → `.env` in that folder. Defaults already match XAMPP (`root`, empty password). Set `ISW_PAY_ITEM_ID` to **your team's** ID.
3. Start **Apache** and **MySQL** in the XAMPP panel. No need to create a database or tables: `api.php` does it on the first request.
4. Open `http://localhost/comfort-housing/backend/api.php/health` → `"status":"ok"`.

**Frontend** (`http://localhost:5500`, a different origin)

```bat
C:\xampp\php\php.exe -S localhost:5500 -t frontend
```
(or VS Code Live Server on port 5500). `frontend/config.js` already points at the XAMPP URL above. Open `http://localhost:5500`.

If you use another frontend port/host, add it to `CORS_ALLOWED_ORIGINS` in `.env`.

XAMPP tips: cURL SSL errors → set `CURL_CAINFO=C:\xampp\php\extras\ssl\cacert.pem`. Uploads over 40 MB → raise `upload_max_filesize` / `post_max_size` in `php.ini`.

## 3. Interswitch (hackathon) setup

| Item | Value |
|---|---|
| Merchant code (shared) | `MX153376` |
| Pay item ID | **one per team** (below) |
| Mode | **LIVE** (hackathon rule: all solutions must integrate with IPG live) |
| Minimum to test | ₦10.00 |

| Team | Pay Item ID | Team | Pay Item ID |
|---|---|---|---|
| 1 | 5558761 | 6 | 8464606 |
| 2 | 9616745 | 7 | 5826784 |
| 3 | 7139718 | 8 | 9915308 |
| 4 | 6948139 | 9 | 7398012 |
| 5 | 2616065 | 10 | 9381029 |

If more than 10 teams exist, teams may share an ID, so state that when asked.

Set in `.env` / Render:

```
ISW_MODE=LIVE
ISW_MERCHANT_CODE=MX153376
ISW_PAY_ITEM_ID=<your team's id>
ISW_AMOUNT_OVERRIDE_NGN=10      # every booking charges ₦10 while set; listed rent is still shown
```

`ISW_AMOUNT_OVERRIDE_NGN` is what lets you demonstrate the real live flow without charging ₦280,000. Remove it for real rent. The UI shows a "test charge" note whenever it is active.

For sandbox work use `ISW_MODE=TEST`, `ISW_MERCHANT_CODE=MX6072`, `ISW_PAY_ITEM_ID=9405967` (public Interswitch demo values).

Endpoints used (override with `ISW_SCRIPT_URL` / `ISW_VERIFY_BASE_URL` if Interswitch gives you different hosts):

| | TEST | LIVE |
|---|---|---|
| Checkout script | `newwebpay-sandbox.interswitchng.com/inline-checkout.js` | `newwebpay.interswitchng.com/inline-checkout.js` |
| Requery | `sandbox.interswitchng.com/collections/api/v1/gettransaction.json` | `webpay.interswitchng.com/collections/api/v1/gettransaction.json` |

Notes: amounts are **kobo** everywhere on the wire; every attempt gets a **new unique `txn_ref`**; if your account needs an extra header on the requery, set `ISW_VERIFY_EXTRA_HEADERS` (JSON); `POST /interswitch/webhook` re-queries Interswitch for the reference it receives (and checks `X-Interswitch-Signature` if `ISW_WEBHOOK_SECRET` is set). Landlord payouts are **recorded** (`payout_status`), not automatically transferred: an admin marks them paid after sending the money.

## 4. API reference

Base URL = `API_BASE` (`.../api.php`; `.../api` also works). All responses: `{ "ok": true, "data": ... }` or `{ "ok": false, "error": { "code", "message", "details?", "request_id" } }`. Auth: `Authorization: Bearer <token>` (token from login/signup). Money in responses is **naira** (`amount`, `price`) unless the name ends in `_kobo`.

| Method & path | Auth | Purpose |
|---|---|---|
| `GET /health` · `GET /config` | – | status; public config (Interswitch mode, maps on/off, limits) |
| `POST /auth/signup` `{name,email,password,role,phone?,nin?}` | – | `role` = `student`\|`landlord` → `{token,user}` |
| `POST /auth/login` `{email,password}` · `POST /auth/logout` · `GET /me` | – / user | session |
| `POST /me/kyc` `{nin}` | landlord | NIN check (demo = 11 digits passes; `KYC_MODE=manual` = admin approves) |
| `GET /hostels` · `GET /hostels/{id}` | – | public listings. `available` = vacant − reserved. No phone numbers |
| `GET /my/hostels` | landlord | own hostels (includes `phone`, `reserved`) |
| `POST /hostels` · `PUT/PATCH /hostels/{id}` · `DELETE /hostels/{id}` | landlord | create / update / delete (see body below) |
| `POST /media` (multipart `file`,`kind`) · `GET /my/media` | landlord | upload (JPG/PNG/WEBP/GIF, MP4/WEBM/MOV) / list |
| `PATCH /media/{id}` `{name}` · `DELETE /media/{id}` | landlord | rename / delete (also removed from hostels) |
| `GET /media/{id}/file[?dl=1]` | – | public file stream with Range support |
| `POST /bookings` `{hostel_id}` | student | start payment → `{booking, payment}` or `{already_paid:true,...}` |
| `POST /bookings/{ref}/verify` | student | server-side Interswitch check → `{ok, reason, booking}` |
| `POST /bookings/{ref}/release` `{code}` | student **or** hostel's landlord | release escrow |
| `POST /bookings/{ref}/cancel` | student | cancel unpaid booking (refuses if actually paid) |
| `GET /my/bookings` | student | bookings; `code` only while `held`; landlord contact after payment |
| `GET /my/payouts` | landlord | held/released ledger (never includes the code) |
| `GET /maps/directions?hostel_id=&mode=walking` · `GET /maps/static?hostel_id=&route=1` | – | Google routes / map image proxy (key stays server-side) |
| `POST /interswitch/webhook` | signature | notification → re-query |
| `/admin/*` (header `X-Admin-Key`) | admin | `GET bookings`, `POST bookings/{ref}/payout`, `POST bookings/{ref}/unlock`, `POST reconcile`, `POST users/{id}/kyc` |

Hostel body (`POST/PUT /hostels`): `name, area, gate, type (Self-contain|Single Room|2-Bedroom Flat), price (₦/yr), walk, rooms, vacant, phone, address?, desc?, amenities[], img, photos[], video, directionVideo`. Media fields take `media:<id>` (an upload you own) or an `https://` URL.

Booking object: `{ref, hostelId, hostel, status, amount, rent, demo_charge, gateway_ref, created, paid_at, code?, attempts_left, locked, landlord?{name,phone}}`.

`POST /bookings` → `payment` = exactly what `webpayCheckout` needs: `merchant_code, pay_item_id, txn_ref, amount (kobo), currency 566, mode, script_url, cust_id, cust_email, cust_name, pay_item_name`.

Common error codes: `unauthorized` 401 · `forbidden` 403 · `validation_failed` 422 (`details` per field) · `fully_occupied` 409 · `landlord_unverified` 409 · `wrong_code` 400 · `locked` 423 · `rate_limited` 429 · `network` (client-side only).

## 5. Frontend developer guide

- Set `API_BASE` in `frontend/config.js`. Nothing else is environment-specific.
- `Api.get/post/put/patch/del(path, body)` attach the token and throw `ApiError {message, code, status, details}`; use `errText(e)` for a display string.
- `Auth.init()` on page load validates the stored token; `Auth.current()` is a synchronous cache.
- Hostel fields keep the original names (`price, walk, gate, vacant, desc, directionVideo…`). Use **`available`** (not `vacant`) for what students can book.
- Media refs: render with `Media.url(ref)`; never build media URLs by hand.
- Escape all server text with `esc()`. Never place user text inside inline `on*=""` handlers.
- Payment: don't change the order **create → popup → verify**. Show `booking.code` only from a `held` booking.

## 6. Deploy: GitHub → Render (Docker) + Clever Cloud MySQL

1. **Clever Cloud** → create a **MySQL add-on**. Copy host, port, database, user, password.
2. Push this repo to GitHub.
3. **Render** → *New → Blueprint* (uses `render.yaml`) or create a **Web Service** with *Docker*, root dir `backend`. Add a **Disk** mounted at `/var/data` (uploads live in `/var/data/uploads`, otherwise they vanish on deploy). Set env vars from `.env.example`:
   `APP_ENV=production`, `APP_DEBUG=false`, `TRUST_PROXY=true`, `APP_KEY`, `CORS_ALLOWED_ORIGINS=https://<your-frontend>`, `DB_HOST/PORT/NAME/USER/PASS`, `ISW_*`, `ADMIN_API_KEY`, optionally `GOOGLE_MAPS_SERVER_KEY`, and `DB_AUTO_SEED=false` for a clean database. Health check path: `/api.php/health`.
   The Clever Cloud user can't create databases, which is fine: the DB already exists and `api.php` just creates the tables. Dev-plan MySQL allows few connections, so keep a single Render instance.
4. **Frontend**: deploy `frontend/` as a Render Static Site (blueprint does this), Netlify, Vercel or GitHub Pages. Set `API_BASE` to `https://<api>.onrender.com/api.php` and add the frontend's origin to `CORS_ALLOWED_ORIGINS`.
5. Optional cron (Render Cron Job or any scheduler): `php /var/www/html/api.php reconcile` every 10 minutes to settle bookings whose tab was closed.
6. In the Interswitch console, point notifications (if available to you) at `https://<api>/api.php/interswitch/webhook`.

`api.php` loads `.env` from its own folder or the parent, and real environment variables override it, so on Render you set variables in the dashboard and never ship a `.env`.

## 7. Google Maps (optional)

Enable **Geocoding API**, **Routes API** and **Maps Static API**, create a key restricted to those APIs, put it in `GOOGLE_MAPS_SERVER_KEY`. Hostels are geocoded lazily on first map request and cached in MySQL. Without a key the "Open in Google Maps" deep link still works.

## 8. Security notes

Passwords: `password_hash`. Sessions: random 256-bit tokens stored hashed. NINs are stored only as an HMAC hash + last 4 digits. Prepared statements everywhere; uploads are MIME-sniffed with `finfo`, stored under random names in a deny-all directory. Rate limits on auth, booking, verify, release and uploads. CORS is an explicit allow-list. `KYC_MODE=demo` is a **simulation**: replace `kyc_check_nin()` with NIMC/Dojah/Prembly before real use.

### Frontend bugs fixed in this version
- Passwords/accounts/bookings lived in `localStorage` (plaintext) → now server-side with hashed passwords.
- "DEMO ONLY: simulate verified payment" button let anyone fake a paid booking → removed; the server alone confirms payments.
- Escrow was released locally *before* the server agreed → server is the only authority; wrong codes are counted and lock.
- Vacancy was reduced in the browser and could be oversold → computed server-side (`vacant − held − fresh pending`) with row locking.
- Client generated `txn_ref`, amount and code → all server-side; amount can't be tampered with.
- Double-click on Pay could create duplicate bookings → request guard + server dedupe of earlier attempts.
- Closing the popup lost the payment state → pending bookings persist, are auto-verified on reload, and have "I paid — check status".
- Inline-handler XSS: `esc()` did not escape `'` and area names went into `onclick` → area chips use `data-` attributes, `esc()` escapes quotes.
- "My Uploads" filter reset itself on every render → state kept.
- Video reuse checkbox guessed tour vs. directions → explicit "Use as tour / directions" buttons.
- Landlord listing showed a stale KYC copy → KYC always comes from the owner; unverified landlords' rooms can't be booked.
- Images are downscaled in the browser before upload; failed images fall back to a placeholder.

## 9. Smoke test

```bash
php -l backend/api.php                         # must say: No syntax errors
curl http://localhost/comfort-housing/backend/api.php/health
curl http://localhost/comfort-housing/backend/api.php/hostels
```
Then in the browser: sign up as student → open *Peace Lodge* → *Pay into Escrow* → complete Interswitch payment → see HELD + code → enter code → *Released*. Landlord side: sign up at `admin.html`, verify NIN, add a hostel with a photo.

CLI helpers: `php api.php migrate | seed | reconcile | health`.

## 10. Troubleshooting

| Symptom | Fix |
|---|---|
| Browser shows a CORS error | add the exact frontend origin (scheme+host+port, no slash) to `CORS_ALLOWED_ORIGINS` |
| `401` on every request after login | Apache dropped `Authorization`: keep the provided `.htaccess` (or the app falls back to `X-Auth-Token`) |
| `interswitch_not_configured` | set `ISW_MERCHANT_CODE` and `ISW_PAY_ITEM_ID` |
| Popup never opens | ad-blocker, or wrong `ISW_MODE` host; check the Network tab for `inline-checkout.js` |
| "Payment not confirmed" right after paying | requery can lag a minute: tap **Check again**; verify the amount equals what was charged |
| Uploads fail / disappear | raise PHP upload limits; on Render attach the Disk and set `UPLOAD_DIR=/var/data/uploads` |
| `schema_missing` | `DB_AUTO_MIGRATE=false` is set; run `php api.php migrate` |
| Maps: `maps_error` | enable Geocoding, Routes and Maps Static APIs and billing on the Google project |
