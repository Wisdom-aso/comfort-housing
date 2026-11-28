// app.js — student site. Everything (accounts, listings, escrow, payments) is served by the PHP API.
let H = [], BK = [], CFG = null;
let q = "", type = "", area = "All", authMode = "signup", busy = false, listLoaded = false;
const me = () => Auth.current();
const $ = id => document.getElementById(id);

function showBanner(msg) { const b = $("apiBanner"); if (!b) return; b.textContent = msg || ""; b.classList.toggle("on", !!msg); }
function setModal(html) { $("modal").innerHTML = html; }
function closeModal() { setModal(""); }
const sheet = inner => `<div class="ov"><div class="sh" role="dialog" aria-modal="true">${inner}</div></div>`;
const centered = inner => sheet(`<div style="text-align:center">${inner}</div>`);

// ---------- ACCOUNT UI ----------
function renderAuthBar() {
  const u = me(), el = $("authBar");
  el.innerHTML = !u
    ? `<div><b>👋 Student Account</b><p class="mute sm">Create an account to book, track escrow &amp; release payment after key handover.</p></div><div style="display:flex;gap:8px"><button class="btn" onclick="showAuth('signup')">Create Account</button><button class="btn alt" onclick="showAuth('login')">Log in</button></div>`
    : `<div><b>👋 Welcome, ${esc(u.name)}</b><p class="mute sm">${esc(u.email)} · ${esc(u.role)}${u.role === "landlord" ? " · KYC: " + esc(u.kyc) : ""}</p></div><div style="display:flex;gap:8px"><button class="btn" onclick="openBookings()">My Bookings</button><button class="btn alt" onclick="doLogout()">Log out</button></div>`;
}

function showAuth(m) { authMode = m; renderAccountSection(); $("accountSection").scrollIntoView({ behavior: "smooth" }); }

function renderAccountSection() {
  const u = me(), el = $("accountSection");
  if (u) {
    el.innerHTML = `<h2>✅ You are logged in</h2><p><b>${esc(u.name)}</b> · ${esc(u.email)} · Role: <b>${esc(u.role)}</b></p><p class="mute sm">${u.role === "student" ? "You can now book hostels and track escrow below." : 'Landlords manage listings in the <a href="admin.html">Landlord Portal</a>.'}</p><div style="display:flex;gap:8px;margin-top:12px;flex-wrap:wrap">${u.role === "student" ? `<button class="btn g" onclick="openBookings()">View My Bookings</button>` : `<a class="btn" href="admin.html">Go to Landlord Portal →</a>`}<button class="btn alt" onclick="doLogout()">Log out</button></div>`;
    return;
  }
  el.innerHTML = `<h2>👤 Student / Landlord Account — Log in or Sign up</h2><p class="mute sm">Browsing hostels is free. You need an account to book + use escrow. Landlords: create a landlord account here, then manage listings in the Landlord Portal.</p>
<div class="tabs" style="margin-top:14px"><button class="${authMode === "signup" ? "on" : ""}" onclick="showAuth('signup')">Sign up — Create Account</button><button class="${authMode === "login" ? "on" : ""}" onclick="showAuth('login')">Log in</button></div><div id="authForm"></div>`;
  renderAuthForm();
}

function renderAuthForm() {
  const el = $("authForm"); if (!el) return;
  el.innerHTML = `${authMode === "signup" ? `<div class="field"><label for="a-name">Full name</label><input id="a-name" autocomplete="name" placeholder="Your full name"></div><div class="field"><label for="a-role">I am a…</label><select id="a-role"><option value="student">Student — looking for a hostel</option><option value="landlord">Landlord — I own hostels</option></select></div><div class="field"><label for="a-phone">Phone / WhatsApp</label><input id="a-phone" autocomplete="tel" placeholder="0803 123 4567"></div><div class="field" id="ninField" style="display:none"><label for="a-nin">NIN — 11 digits (landlords only)</label><input id="a-nin" inputmode="numeric" maxlength="11" placeholder="12345678901"><p class="mute sm">You can also verify your NIN later in the Landlord Portal.</p></div>` : ""}
<div class="field"><label for="a-email">Email</label><input id="a-email" type="email" autocomplete="email" placeholder="you@example.com"></div><div class="field"><label for="a-pass">Password (8+ characters)</label><input id="a-pass" type="password" autocomplete="${authMode === "signup" ? "new-password" : "current-password"}" placeholder="••••••••"></div><div id="a-msg"></div>
<button class="btn g w" id="a-go" onclick="doAuth()">${authMode === "signup" ? "Create My Account →" : "Log in →"}</button>`;
  if (authMode === "signup") { const r = $("a-role"); if (r) r.onchange = e => { $("ninField").style.display = e.target.value === "landlord" ? "block" : "none"; }; }
  ["a-email", "a-pass"].forEach(id => { const i = $(id); if (i) i.onkeydown = e => { if (e.key === "Enter") doAuth(); }; });
}

async function doAuth() {
  if (busy) return;
  const msg = $("a-msg"), btn = $("a-go");
  const email = $("a-email").value.trim(), pass = $("a-pass").value;
  if (!email.includes("@") || pass.length < 8) { msg.innerHTML = `<div class="note err">Enter a valid email and a password of 8+ characters.</div>`; return; }
  busy = true; btn.disabled = true; btn.textContent = "Please wait…";
  try {
    let u;
    if (authMode === "signup") {
      u = await Auth.signup({ name: $("a-name").value.trim(), email, pass, phone: $("a-phone").value.trim(), role: $("a-role").value, nin: $("a-nin") ? $("a-nin").value.trim() : "" });
      msg.innerHTML = `<div class="note ok">✅ Account created! Welcome, ${esc(u.name)}. ${u.role === "landlord" ? "Now go to the Landlord Portal to verify your NIN and upload hostels." : "You can now book hostels."}</div>`;
    } else {
      u = await Auth.login(email, pass);
      msg.innerHTML = `<div class="note ok">✅ Logged in as ${esc(u.name)}.</div>`;
    }
    setTimeout(async () => { renderAuthBar(); renderAccountSection(); await loadBookings(); }, 500);
  } catch (e) {
    msg.innerHTML = `<div class="note err">${esc(errText(e))}</div>`;
    btn.disabled = false; btn.textContent = authMode === "signup" ? "Create My Account →" : "Log in →";
  } finally { busy = false; }
}

async function doLogout() {
  await Auth.logout(); BK = [];
  renderAuthBar(); renderAccountSection(); renderBookings(); renderList();
}

// ---------- LISTINGS (students see all published hostels) ----------
async function loadHostels() {
  try {
    H = await Api.get("/hostels", { auth: false });
    listLoaded = true; showBanner("");
  } catch (e) {
    showBanner("Couldn't load hostels: " + e.message);
    if (!listLoaded) H = [];
  }
  renderAreas(); renderList();
}

function filtered() { return H.filter(h => (!q || (h.name + " " + h.area).toLowerCase().includes(q)) && (!type || h.type === type) && (!area || area === "All" || h.area === area)); }

function renderAreas() {
  const areas = ["All", ...new Set(H.map(h => h.area))];
  const box = $("areas");
  box.innerHTML = areas.map(a => `<button class="chip ${a === area ? "on" : ""}" data-area="${esc(a)}">${esc(a)}</button>`).join("");
  box.onclick = e => { const b = e.target.closest("[data-area]"); if (b) { area = b.dataset.area; renderAreas(); renderList(); } };
}

function kycBadge(h) {
  return h.kyc === "verified" ? `<span class="badge kyc">✓ NIN Verified</span>` : `<span class="badge" style="position:static;background:#fef3c7;color:#92400e">⏳ KYC Pending</span>`;
}

function renderList() {
  const list = filtered();
  $("count").textContent = listLoaded ? list.reduce((s, h) => s + h.available, 0) + " vacant rooms · " + list.length + " hostels · " + H.length + " total published" : "Loading…";
  $("list").innerHTML = list.length ? list.map(h => `<article class="hc"><div class="ph"><img src="${esc(Media.url(h.img) || PLACEHOLDER)}" alt="${esc(h.name)}" loading="lazy" onerror="this.onerror=null;this.src=PLACEHOLDER"><span class="badge ${h.available > 0 ? "vacant" : "full"}">${h.available > 0 ? h.available + " vacant" : "Fully occupied"}</span></div><div class="info"><div class="meta"><span class="mono">${esc(h.type)}</span><i>· ${esc(h.area)}</i></div><h3>${esc(h.name)}</h3><p class="sm">${kycBadge(h)} <span class="badge escrow">🔒 Escrow</span> ${h.video ? `<span class="badge" style="position:static;background:#dbeafe;color:#1d4ed8">🎥 Video tour</span>` : ""}</p><p class="mute sm" style="margin-top:10px">${esc(h.desc)}</p><p class="mute sm" style="margin-top:10px">🚶 ${h.walk} min · ${esc(h.gate)} · 🛏 ${h.rooms} rooms · Owner: ${esc(h.owner)}</p></div><div class="foot"><div class="price">${N(h.price)}<small> / year</small></div><button class="btn" onclick="openDetail(${h.id})">View</button></div></article>`).join("")
    : listLoaded ? `<p class="empty">No hostel matches that search. <button class="btn alt" onclick="resetFilters()">Show all hostels</button></p>` : `<div class="skeleton"></div><div class="skeleton"></div>`;
}

function resetFilters() { q = ""; area = "All"; type = ""; $("q").value = ""; $("type").value = ""; renderAreas(); renderList(); }

async function openDetail(id) {
  const h = H.find(x => x.id === id);
  if (!h) { alert("That hostel is no longer listed."); return; }
  const photos = Media.resolveList(h.photos && h.photos.length ? h.photos : [h.img]);
  const video = Media.url(h.video), dir = Media.url(h.directionVideo);
  const u = me(), override = CFG && CFG.interswitch && CFG.interswitch.amount_override_ngn;
  let cta;
  if (h.available <= 0) cta = `<button class="btn alt w" disabled>Fully occupied</button>`;
  else if (h.kyc !== "verified") cta = `<button class="btn alt w" disabled>Landlord NIN verification pending — booking opens once verified</button>`;
  else if (u && u.role === "landlord") cta = `<button class="btn alt w" disabled>Log in as a student to book</button>`;
  else cta = `<button class="btn g w" onclick="startEscrow(${h.id})">Pay into Escrow — ${N(override || h.price)}</button>`;
  setModal(`<div class="ov" onclick="if(event.target===this)closeModal()"><div class="sh" role="dialog" aria-modal="true">${video ? `<video class="detail-video" controls preload="metadata" src="${esc(video)}"></video>` : `<img class="detail-img" src="${esc(photos[0] || PLACEHOLDER)}" alt="${esc(h.name)}" onerror="this.onerror=null;this.src=PLACEHOLDER">`}
<div class="warn-banner">⚠️ Never transfer money outside Comfort Housing. Payments made directly to individuals are NOT protected.</div><div class="row"><h2>${esc(h.name)}</h2><span class="badge ${h.available > 0 ? "vacant" : "full"}" style="position:static">${h.available > 0 ? h.available + " vacant" : "Full"}</span></div><p class="mute">${esc(h.type)} · ${esc(h.area)} · ${h.walk} min from ${esc(h.gate)} · Owner: ${esc(h.owner)} ${h.kyc === "verified" ? "✓ NIN Verified" : "(KYC pending)"}</p><p style="margin:12px 0">${esc(h.desc)}</p><div class="chips">${(h.amenities || []).map(a => `<span class="chip">${esc(a)}</span>`).join("")}</div>${photos.length > 1 ? `<div class="gallery">${photos.slice(1).map(p => `<img src="${esc(p)}" loading="lazy" alt="">`).join("")}</div>` : ""}
${dir ? `<h3 style="margin-top:16px">📍 Directions video</h3><video class="detail-video" controls preload="metadata" src="${esc(dir)}" style="margin-top:8px"></video>` : `<p class="mute sm" style="margin-top:10px">No directions video yet.</p>`}
<div class="card" style="margin-top:14px"><div class="row"><b>🗺️ Walking route from ${esc(h.gate)}</b></div><div id="routeBox"><div class="inline-form"><button class="btn alt" onclick="loadRoute(${h.id})">${CFG && CFG.maps && CFG.maps.enabled ? "Show map &amp; steps" : "Route"}</button><a class="btn alt" target="_blank" rel="noopener" href="${esc(h.directions_url)}">Open in Google Maps</a></div></div></div>
<div class="escrow-box"><b>🔒 Escrow Payment (Interswitch)</b><p class="mute sm">You pay Comfort Housing via Interswitch, not the landlord directly. Funds are held safely until you receive your keys and enter your 6-digit code.</p></div>${override ? `<div class="note blue" style="margin-bottom:10px">Test mode: this deployment charges <b>${N(override)}</b> instead of the full rent so the live Interswitch flow can be demonstrated.</div>` : ""}<div class="card"><div class="line"><span>Rent / year</span><b>${N(h.price)}</b></div><div class="line t"><span>Total held in escrow</span><span>${N(override || h.price)}</span></div></div>${cta}<button class="btn alt w" style="margin-top:10px" onclick="closeModal()">Close</button></div></div>`);
}

async function loadRoute(id) {
  const box = $("routeBox"), h = H.find(x => x.id === id);
  if (!box || !h) return;
  if (!(CFG && CFG.maps && CFG.maps.enabled)) { window.open(h.directions_url, "_blank", "noopener"); return; }
  box.innerHTML = `<p class="mute sm" style="margin-top:8px"><span class="spin"></span>Finding the best walking route…</p>`;
  try {
    const r = await Api.get("/maps/directions", { auth: false, query: { hostel_id: id, mode: "walking" } });
    const img = Api.base + "/maps/static?hostel_id=" + id + "&route=1&w=640&h=360";
    box.innerHTML = `<p style="margin-top:8px"><b>${r.duration_text}</b> · ${r.distance_m} m on foot</p><img class="map-img" src="${esc(img)}" alt="Map from ${esc(h.gate)} to ${esc(h.name)}" loading="lazy"><ol class="steps">${(r.steps || []).filter(s => s.instruction).map(s => `<li>${esc(s.instruction)}</li>`).join("")}</ol><a class="btn alt" style="margin-top:10px" target="_blank" rel="noopener" href="${esc(r.google_maps_url)}">Open in Google Maps</a>`;
  } catch (e) {
    box.innerHTML = `<div class="note err" style="margin-top:8px">${esc(e.message)}</div><a class="btn alt" style="margin-top:8px" target="_blank" rel="noopener" href="${esc(h.directions_url)}">Open in Google Maps</a>`;
  }
}

// ============ INTERSWITCH ESCROW FLOW (server decides everything) ============
function upsertBooking(b) {
  if (!b) return;
  const i = BK.findIndex(x => x.ref === b.ref);
  if (i >= 0) BK[i] = b; else BK.unshift(b);
}

async function loadBookings(autoVerify) {
  const u = me();
  if (!u || u.role !== "student") { BK = []; renderBookings(); return; }
  try {
    BK = await Api.get("/my/bookings");
  } catch (e) { /* keep the previous list; renderBookings shows what we have */ }
  renderBookings();
  if (autoVerify) {
    // recover payments where the tab was closed before the popup finished
    const recent = BK.filter(b => b.status === "pending_payment" && Date.now() - new Date(b.created).getTime() < 2 * 3600 * 1000);
    for (const b of recent) { await verifyBooking(b.ref); }
    if (recent.length) { renderBookings(); loadHostels(); }
  }
}

async function startEscrow(id) {
  if (busy) return;
  const u = me();
  if (!u) { closeModal(); showAuth("signup"); alert("Create a student account first. You will find the Account section above."); return; }
  if (u.role !== "student") { alert("Log in as a student to book."); return; }
  busy = true;
  setModal(centered(`<h2><span class="spin"></span>Preparing secure payment…</h2><p class="mute sm">Reserving your room.</p>`));
  try {
    const d = await Api.post("/bookings", { hostel_id: id });
    upsertBooking(d.booking);
    renderBookings();
    if (d.already_paid) { showHeld(d.booking); loadHostels(); return; }
    openCheckout(d.booking, d.payment);
  } catch (e) {
    const hint = e.code === "unauthorized" ? " Please log in again." : "";
    setModal(centered(`<h2>Couldn't start payment</h2><p class="mute">${esc(e.message)}${hint}</p><button class="btn alt w" style="margin-top:12px" onclick="closeModal()">Close</button>`));
    if (e.code === "unauthorized") { Auth.set(null); renderAuthBar(); renderAccountSection(); }
    if (e.code === "fully_occupied") loadHostels();
  } finally { busy = false; }
}

function openCheckout(booking, pay) {
  const demo = booking.demo_charge ? ` <span class="mute sm">(test charge — listed rent is ${N(booking.rent)})</span>` : "";
  setModal(centered(`<h2>🔒 Pay into Escrow via Interswitch</h2><p class="mute">${esc(booking.hostel)} — ${N(booking.amount)}${demo}</p><p class="mute sm">Merchant ${esc(pay.merchant_code)} · Ref <span class="mono">${esc(booking.ref)}</span> · ${esc(pay.mode)}</p><div class="note blue" style="margin-top:12px"><span class="spin"></span>Opening Interswitch checkout…<br><span class="mute sm">After payment you will receive your <b>6-digit key-handover code</b>. The money stays HELD in escrow until that code is entered.</span></div><button class="btn alt w" style="margin-top:12px" onclick="cancelPending('${booking.ref}')">Cancel</button>`));
  WebPayModal({
    isOpen: true,
    onClose: () => {},
    paymentRequest: { ...pay, scriptUrl: pay.script_url, site_redirect_url: location.origin + location.pathname },
    options: {
      onSuccess: res => afterCheckout(booking, res, 4),
      onError: res => afterCheckout(booking, res, 1),
      onCancel: () => paymentCancelled(booking),
      onLoadError: err => setModal(centered(`<h2>Checkout unavailable</h2><p class="mute">${esc(err.desc)}</p><button class="btn g w" style="margin-top:12px" onclick="retryCheckout('${booking.ref}')">Try again</button><button class="btn alt w" style="margin-top:10px" onclick="cancelPending('${booking.ref}')">Cancel booking</button>`)),
    },
  });
}

function retryCheckout(ref) {
  const b = BK.find(x => x.ref === ref);
  if (b) startEscrow(b.hostelId);   // creates a fresh txn_ref; the old unpaid attempt is settled/cancelled server-side
}

async function verifyBooking(ref) {
  try {
    const d = await Api.post("/bookings/" + ref + "/verify");
    upsertBooking(d.booking);
    return d;
  } catch (e) {
    return { ok: false, reason: e.message, error: e };
  }
}

async function afterCheckout(booking, res, tries) {
  setModal(centered(`<h2><span class="spin"></span>Verifying with Interswitch…</h2><p class="mute">Confirming Ref <span class="mono">${esc(booking.ref)}</span>.<br>Please wait…</p>`));
  let d;
  for (let i = 0; i < tries; i++) {
    d = await verifyBooking(booking.ref);
    if (d.ok || (d.error && d.error.status === 401)) break;
    if (i < tries - 1) await new Promise(r => setTimeout(r, 2500));
  }
  renderBookings();
  if (d.ok) { showHeld(d.booking); loadHostels(); return; }
  const gw = res && res.desc ? " Interswitch says: " + res.desc : "";
  notConfirmed(booking, (d.reason || "Payment not confirmed.") + (d.reason && gw && !d.reason.includes(res.desc) ? gw : ""));
}

function notConfirmed(booking, reason) {
  setModal(centered(`<h2>Payment not confirmed</h2><p class="mute">${esc(reason)}</p><p class="mute sm" style="margin-top:8px">If money left your account, tap “Check again” — banks can take a minute to confirm. You are never charged twice for the same reference.</p><button class="btn g w" style="margin-top:12px" onclick="checkAgain('${booking.ref}')">Check again</button><button class="btn alt w" style="margin-top:10px" onclick="retryCheckout('${booking.ref}')">Pay again</button><button class="btn alt w" style="margin-top:10px" onclick="cancelPending('${booking.ref}')">Cancel booking</button>`));
}

function paymentCancelled(booking) {
  setModal(centered(`<h2>Checkout closed</h2><p class="mute">You closed the Interswitch window before finishing. Your room is reserved for a few minutes.</p><button class="btn g w" style="margin-top:12px" onclick="retryCheckout('${booking.ref}')">Try payment again</button><button class="btn alt w" style="margin-top:10px" onclick="checkAgain('${booking.ref}')">I already paid — check status</button><button class="btn alt w" style="margin-top:10px" onclick="cancelPending('${booking.ref}')">Cancel booking</button>`));
  renderBookings();
}

async function checkAgain(ref) {
  setModal(centered(`<h2><span class="spin"></span>Checking with Interswitch…</h2>`));
  const d = await verifyBooking(ref);
  renderBookings();
  if (d.ok) { showHeld(d.booking); loadHostels(); }
  else { const b = BK.find(x => x.ref === ref) || { ref }; notConfirmed(b, d.reason || "Not confirmed yet."); }
}

function showHeld(b) {
  setModal(centered(`<h2>🔒 Payment held in escrow</h2><p class="mute">${N(b.amount)} paid via Interswitch and held by Comfort Housing.</p><div class="card" style="text-align:left;margin-top:14px"><div class="line"><span>Reference</span><b class="mono">${esc(b.ref)}</b></div><div class="line"><span>Hostel</span><b>${esc(b.hostel)}</b></div><div class="line t"><span>Held in Escrow</span><span>${N(b.amount)}</span></div></div>${b.landlord ? `<div class="note ok" style="margin-top:10px;text-align:left">Landlord: <b>${esc(b.landlord.name)}</b> · <a href="tel:${esc(String(b.landlord.phone).replace(/\s/g, ""))}">${esc(b.landlord.phone)}</a></div>` : ""}<div class="note blue" style="margin-top:10px"><b>Key-handover code: <span class="mono" style="font-size:22px;letter-spacing:2px">${esc(b.code || "")}</span></b><br>Do NOT share this 6-digit code until you are at the hostel and have received your keys.</div><button class="btn g w" style="margin-top:12px" onclick="closeModal();openBookings()">View my bookings &amp; enter code</button>`));
}

async function cancelPending(ref) {
  try {
    await Api.post("/bookings/" + ref + "/cancel");
    BK = BK.filter(b => b.ref !== ref);
    closeModal(); renderBookings();
  } catch (e) {
    if (e.code === "already_paid") { await checkAgain(ref); return; }
    setModal(centered(`<h2>Couldn't cancel</h2><p class="mute">${esc(e.message)}</p><button class="btn alt w" style="margin-top:12px" onclick="closeModal()">Close</button>`));
  }
}

// ---------- MY BOOKINGS ----------
const STATUS = {
  pending_payment: ["⏳ Pending Payment", "background:#fef3c7;color:#92400e"],
  held: ["🔒 Held in Escrow", "background:#dbeafe;color:#1d4ed8"],
  released: ["✅ Released", "background:#dcfce7;color:#166534"],
  flagged: ["⚠️ Under review", "background:#fee2e2;color:#991b1b"],
};

function renderBookings() {
  const u = me(), el = $("myBookings");
  if (!u) { el.innerHTML = `<h3>My bookings</h3><p class="mute sm">Create an account above to see escrow bookings.</p><button class="btn" style="margin-top:8px" onclick="showAuth('signup')">Create Account</button>`; return; }
  if (u.role !== "student") { el.innerHTML = `<h3>My bookings</h3><p class="mute sm">Landlord accounts see escrow payouts in the <a href="admin.html">Landlord Portal</a>.</p>`; return; }
  const mine = BK.filter(b => b.status !== "cancelled");
  el.innerHTML = `<h3>My bookings</h3>${mine.length ? mine.map(bookingCard).join("") : `<p class="mute sm">No bookings yet.</p>`}`;
}

function bookingCard(b) {
  const [label, style] = STATUS[b.status] || [b.status, ""];
  const head = `<div class="row"><b>${esc(b.hostel)}</b><span class="badge" style="position:static;${style}">${label}</span></div><p class="mute sm">Ref ${esc(b.ref)} · ${N(b.amount)}${b.demo_charge ? " (test charge)" : ""} · ${esc(fmtDate(b.created))}</p>`;
  if (b.status === "pending_payment") {
    return `<div class="card">${head}<div style="display:flex;gap:8px;margin-top:10px;flex-wrap:wrap"><button class="btn g" onclick="checkAgain('${b.ref}')">I paid — check status</button><button class="btn alt" onclick="retryCheckout('${b.ref}')">Pay again</button><button class="btn alt" onclick="cancelPending('${b.ref}')">Cancel</button></div></div>`;
  }
  if (b.status === "held") {
    return `<div class="card">${head}${b.landlord ? `<p class="sm" style="margin-top:6px">Landlord: <b>${esc(b.landlord.name)}</b> · <a href="tel:${esc(String(b.landlord.phone).replace(/\s/g, ""))}">${esc(b.landlord.phone)}</a></p>` : ""}<p class="sm" style="margin-top:6px">Your 6-digit code: <b class="mono">${esc(b.code || "")}</b></p>${b.locked ? `<div class="note err" style="margin-top:8px">Too many wrong codes — this escrow is locked. Contact support.</div>` : `<div class="field" style="margin-top:10px"><label for="code-${b.ref}">Enter 6-digit key-handover code (only after you get keys)</label><input id="code-${b.ref}" maxlength="6" inputmode="numeric" autocomplete="one-time-code" placeholder="6-digit code"></div><div id="rel-${b.ref}"></div><button class="btn g" onclick="releaseEscrow('${b.ref}')">I got my keys — release payment</button>`}</div>`;
  }
  if (b.status === "released") return `<div class="card">${head}<p class="mute sm" style="margin-top:6px">✅ Money released to the landlord.</p></div>`;
  return `<div class="card">${head}${b.note ? `<p class="sm" style="margin-top:6px">${esc(b.note)}</p>` : ""}</div>`;
}

function openBookings() { renderBookings(); loadBookings(); $("myBookings").scrollIntoView({ behavior: "smooth" }); }

async function releaseEscrow(ref) {
  const input = $("code-" + ref), msg = $("rel-" + ref);
  const code = input ? input.value.trim() : "";
  if (!/^\d{6}$/.test(code)) { msg.innerHTML = `<div class="note err" style="margin-bottom:8px">Enter the 6-digit code.</div>`; return; }
  if (!confirm("Only release the payment if you already have your keys. Continue?")) return;
  try {
    const d = await Api.post("/bookings/" + ref + "/release", { code });
    upsertBooking(d.booking); renderBookings(); loadHostels();
    alert("✅ Code verified! Payment (" + N(d.booking.amount) + ") has been released to the landlord.");
  } catch (e) {
    msg.innerHTML = `<div class="note err" style="margin-bottom:8px">${esc(e.message)}</div>`;
    if (e.code === "locked" || e.code === "wrong_code") loadBookings();
  }
}

// ---------- BOOT ----------
$("q").oninput = e => { q = e.target.value.toLowerCase(); renderList(); };
$("type").onchange = e => { type = e.target.value; renderList(); };

(async function boot() {
  renderAuthBar(); renderAccountSection(); renderBookings(); renderAreas(); renderList();
  try { CFG = await Api.get("/config", { auth: false }); } catch (e) { showBanner("Can't reach the Comfort Housing server (" + Api.base + "). " + e.message); }
  await Auth.init();
  renderAuthBar(); renderAccountSection();
  await loadHostels();
  await loadBookings(true);
  // Interswitch may return to this page with ?txnref=... after a redirect-style checkout
  const p = new URLSearchParams(location.search), tr = p.get("txnref") || p.get("txn_ref");
  if (tr && me() && me().role === "student" && /^[A-Za-z0-9._=-]{6,40}$/.test(tr)) {
    history.replaceState(null, "", location.pathname);
    checkAgain(tr);
  }
})();
