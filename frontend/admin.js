// admin.js — Landlord portal. Accounts, hostels, uploads and escrow payouts all live on the PHP API.
let CFG = null, H = [], MEDIA = [], PAY = [], QUOTA = null;
let mode = "signup", editing = null, tab = "hostels", mediaFilter = "all", busy = false;
let draftPhotos = [], draftVideo = "", draftDirection = "";
const me = () => Auth.current();
const $ = id => document.getElementById(id);

function showBanner(msg) { const b = $("apiBanner"); if (!b) return; b.textContent = msg || ""; b.classList.toggle("on", !!msg); }
const note = (t, k = "") => `<div class="note ${k}">${esc(t)}</div>`;

// ---------- AUTH ----------
function renderAuth() {
  const u = me();
  $("portal").style.display = "none";
  if (u && u.role === "student") {
    $("auth").innerHTML = `<div style="max-width:560px;margin:10px auto"><div class="card"><h2>You're logged in as a student</h2><p class="mute">The landlord portal needs a landlord account. Log out to sign up or log in as a landlord.</p><button class="btn g w" style="margin-top:12px" onclick="logout()">Log out</button><a class="btn alt w" style="margin-top:10px" href="index.html">Back to the public site</a></div></div>`;
    return;
  }
  $("auth").innerHTML = `<div style="max-width:560px;margin:10px auto"><div class="auth-bar"><div><b>🏠 Landlord Account</b><p class="mute sm" style="color:#dbeafe">Log in or create a landlord account to upload hostels, photos &amp; videos.</p></div></div>
<h1>${mode === "login" ? "Log in — Landlord" : "Sign up — Create Landlord Account"}</h1><p class="mute">Students: use the account section on the <a href="index.html">public site</a>. Landlords sign up here.</p>
<div class="tabs" style="margin-top:18px"><button class="${mode === "signup" ? "on" : ""}" onclick="setMode('signup')">Sign up</button><button class="${mode === "login" ? "on" : ""}" onclick="setMode('login')">Log in</button></div>
<div class="card"><div id="msg"></div>${mode === "signup" ? `<div class="field"><label for="name">Full name (must match NIN)</label><input id="name" autocomplete="name" placeholder="As on your NIN"></div><div class="field"><label for="phone">Phone / WhatsApp</label><input id="phone" autocomplete="tel" placeholder="0803 123 4567"></div><div class="field"><label for="nin">NIN — 11 digits</label><input id="nin" inputmode="numeric" maxlength="11" placeholder="12345678901"></div>` : ""}
<div class="field"><label for="email">Email</label><input id="email" type="email" autocomplete="email" placeholder="owner@example.com"></div><div class="field"><label for="pass">Password (8+ characters)</label><input id="pass" type="password" autocomplete="${mode === "signup" ? "new-password" : "current-password"}"></div><button class="btn g w" id="go" onclick="submitAuth()">${mode === "login" ? "Log in →" : "Create Landlord Account →"}</button></div></div>`;
  ["email", "pass"].forEach(id => { const i = $(id); if (i) i.onkeydown = e => { if (e.key === "Enter") submitAuth(); }; });
}
function setMode(m) { mode = m; renderAuth(); }
function showMsg(t, k) { $("msg").innerHTML = note(t, k); }

async function submitAuth() {
  if (busy) return;
  const email = $("email").value.trim(), pass = $("pass").value;
  if (!email.includes("@") || pass.length < 8) { showMsg("Valid email + 8+ char password required.", "err"); return; }
  busy = true; $("go").disabled = true;
  try {
    if (mode === "signup") {
      await Auth.signup({ name: $("name").value.trim(), email, pass, phone: $("phone").value.trim(), role: "landlord", nin: $("nin").value.trim() });
    } else {
      const u = await Auth.login(email, pass);
      if (u.role !== "landlord") { await Auth.logout(); showMsg("That is a student account. Sign up as a landlord above, or log in as a student on the public site.", "err"); return; }
    }
    await renderPortal();
  } catch (e) { showMsg(errText(e), "err"); $("go").disabled = false; }
  finally { busy = false; }
}
async function logout() { await Auth.logout(); renderAuth(); }

// ---------- PORTAL ----------
async function loadAll() {
  const [h, m, p] = await Promise.all([Api.get("/my/hostels"), Media.list(), Api.get("/my/payouts")]);
  H = h; MEDIA = m; PAY = p;
}

async function renderPortal() {
  const u = me();
  if (!u || u.role !== "landlord") return renderAuth();
  $("auth").innerHTML = ""; $("portal").style.display = "block";
  $("portal").innerHTML = `<p class="mute"><span class="spin"></span>Loading your portal…</p>`;
  try { await loadAll(); showBanner(""); }
  catch (e) {
    if (e.status === 401) { Auth.set(null); return renderAuth(); }
    showBanner("Couldn't load your data: " + e.message);
  }
  drawPortal();
}

function drawPortal() {
  const u = me();
  const verified = u.kyc === "verified";
  $("portal").innerHTML = `<div class="admin-layout"><nav class="admin-nav card" style="margin:0"><b>👋 ${esc(u.name)}</b><span class="mute sm">${esc(u.email)} · Landlord</span><div class="note ${verified ? "ok" : ""}">${verified ? "✓ NIN Verified — students can book your rooms" : `⏳ KYC: ${esc(u.kyc)} — verify your NIN so students can book`}</div>${verified ? "" : `<div class="field" style="margin:0"><label for="kyc-nin">NIN (11 digits)</label><input id="kyc-nin" inputmode="numeric" maxlength="11" placeholder="12345678901"></div><button class="btn g w" onclick="doKYC()">Verify my NIN now</button><div id="kyc-msg"></div>`}<button class="btn w" onclick="switchTab('hostels')">🏠 My Hostels</button><button class="btn w" onclick="switchTab('uploads')">🖼️ My Uploads</button><button class="btn alt w" onclick="logout()">Log out</button><a class="btn alt w" href="index.html">View public site →</a></nav><div><div id="tabHostels"></div><div id="tabUploads" style="display:none"></div></div></div>`;
  switchTab(tab);
}

function switchTab(t) {
  tab = t;
  $("tabHostels").style.display = t === "hostels" ? "block" : "none";
  $("tabUploads").style.display = t === "uploads" ? "block" : "none";
  if (t === "hostels") renderHostelsTab(); else renderUploadsTab();
}

async function doKYC() {
  const nin = ($("kyc-nin").value || "").trim(), box = $("kyc-msg");
  if (!/^\d{11}$/.test(nin)) { box.innerHTML = note("NIN must be exactly 11 digits.", "err"); return; }
  try {
    const d = await Auth.verifyKYC(nin);
    alert(d.user.kyc === "verified" ? "✅ NIN verified!" + (d.simulated ? " (demo check: 11-digit format only)" : "") : "Submitted. Your NIN is pending review.");
    drawPortal();
  } catch (e) { box.innerHTML = note(errText(e), "err"); }
}

// ---------- HOSTELS TAB ----------
function renderHostelsTab() {
  $("tabHostels").innerHTML = `<h1 style="font-size:28px">Your hostels</h1><p class="mute">Everything here is live for students.</p><div class="card"><h3>💰 Escrow payouts</h3><div id="payouts"></div></div><div id="form"></div><div id="mine" style="margin-top:14px"></div>`;
  renderPayouts(); renderMine(); showForm();
}

function renderPayouts() {
  $("payouts").innerHTML = PAY.length ? PAY.map(b => `<div class="line" style="flex-wrap:wrap"><span>${esc(b.hostel)} · ${esc(b.ref)} · ${esc(b.student)}</span><b>${b.status === "released" ? "✅ Released " + N(b.amount) + (b.payout_status === "paid" ? " · paid out" : " · payout pending") : "🔒 Held " + N(b.amount)}</b>${b.status === "held" ? (b.locked ? `<span class="note err" style="width:100%;margin-top:6px">Locked after too many wrong codes. Contact support.</span>` : `<div class="inline-form" style="width:100%"><input id="pc-${b.ref}" maxlength="6" inputmode="numeric" placeholder="Student's 6-digit code" aria-label="Student's 6-digit code"><button class="small-btn" onclick="landlordRelease('${b.ref}')">Release</button></div><div id="pm-${b.ref}" style="width:100%"></div>`) : ""}</div>`).join("") : `<p class="mute sm">No escrow payments yet.</p>`;
}

async function landlordRelease(ref) {
  const code = ($("pc-" + ref).value || "").trim(), box = $("pm-" + ref);
  if (!/^\d{6}$/.test(code)) { box.innerHTML = note("Enter the student's 6-digit code.", "err"); return; }
  try {
    await Api.post("/bookings/" + ref + "/release", { code });
    PAY = await Api.get("/my/payouts"); H = await Api.get("/my/hostels");
    renderPayouts(); renderMine();
  } catch (e) { box.innerHTML = note(e.message, "err"); }
}

function renderMine() {
  $("mine").innerHTML = H.length ? `<table><tr><th>Hostel</th><th>Assets</th><th>Vacant</th><th></th></tr>${H.map(h => `<tr><td><b>${esc(h.name)}</b><br><span class="mute">${esc(h.type)} · ${esc(h.area)}</span></td><td>${(h.photos || []).length} photos ${h.video ? "· 🎥 tour" : ""} ${h.directionVideo ? "· 📍 directions" : ""}</td><td><b>${h.vacant} / ${h.rooms}</b>${h.reserved ? `<br><span class="mute sm">${h.reserved} reserved</span>` : ""}</td><td><button class="small-btn" onclick="editHostel(${h.id})">Edit / Upload</button> <button class="small-btn" onclick="toggleVacant(${h.id})">${h.vacant > 0 ? "Mark full" : "Add vacancy"}</button> <button class="small-btn danger" onclick="delHostel(${h.id})">Delete</button></td></tr>`).join("")}</table>` : `<p class="empty">No hostels yet. Add your first one below.</p>`;
}

function showForm() {
  const u = me(), h = editing ? H.find(x => x.id === editing) : null;
  draftPhotos = h ? [...(h.photos || [])] : []; draftVideo = h ? h.video || "" : ""; draftDirection = h ? h.directionVideo || "" : "";
  const ext = v => (v && !Media.isRef(v) ? esc(v) : "");
  $("form").innerHTML = `<div class="card"><h3>${h ? "Edit" : "Add"} hostel</h3><div class="two" style="margin-top:12px"><div class="field"><label for="f-name">Hostel name</label><input id="f-name" value="${h ? esc(h.name) : ""}"></div><div class="field"><label for="f-area">Area</label><input id="f-area" value="${h ? esc(h.area) : ""}"></div><div class="field"><label for="f-gate">Nearest gate</label><input id="f-gate" value="${h ? esc(h.gate) : ""}" placeholder="Main Gate"></div><div class="field"><label for="f-type">Room type</label><select id="f-type">${HOSTEL_TYPES.map(t => `<option ${h && h.type === t ? "selected" : ""}>${esc(t)}</option>`).join("")}</select></div><div class="field"><label for="f-price">Rent / year (₦)</label><input id="f-price" type="number" min="1000" value="${h ? h.price : ""}"></div><div class="field"><label for="f-walk">Walk (mins)</label><input id="f-walk" type="number" min="0" value="${h ? h.walk : ""}"></div><div class="field"><label for="f-rooms">Total rooms</label><input id="f-rooms" type="number" min="1" value="${h ? h.rooms : ""}"></div><div class="field"><label for="f-vacant">Vacant now</label><input id="f-vacant" type="number" min="0" value="${h ? h.vacant : ""}"></div><div class="field"><label for="f-phone">Owner phone</label><input id="f-phone" value="${esc(h ? h.phone : u.phone || "")}"></div><div class="field"><label for="f-img">Cover photo URL (optional)</label><input id="f-img" value="${h ? ext(h.img) : ""}"></div></div>
<div class="field"><label for="f-address">Street / landmark address (helps the map &amp; directions)</label><input id="f-address" value="${h ? esc(h.address || "") : ""}" placeholder="e.g. Opposite First Bank, Under G"></div><div class="field"><label for="f-desc">Description</label><textarea id="f-desc" rows="3">${h ? esc(h.desc) : ""}</textarea></div><div class="field"><label for="f-am">Amenities (comma separated)</label><input id="f-am" value="${h ? esc((h.amenities || []).join(", ")) : "Water, Light, Security"}"></div>
<h3>📸 Upload new assets</h3><div class="field"><label>📷 New photos</label><input type="file" accept="image/*" multiple onchange="uploadToDraft(this,'photo')"></div><div class="field"><label>🎥 New tour video</label><input type="file" accept="video/*" onchange="uploadToDraft(this,'video')"></div><div class="field"><label>📍 New directions video</label><input type="file" accept="video/*" onchange="uploadToDraft(this,'direction')"></div><div id="upMsg"></div><div class="field"><label>Or paste video links</label><input id="f-video-url" placeholder="https://… tour" value="${h ? ext(h.video) : ""}"><input id="f-dir-url" placeholder="https://… directions" style="margin-top:8px" value="${h ? ext(h.directionVideo) : ""}"></div>
<h3>🖼️ Reuse from My Uploads (${MEDIA.length})</h3><div id="reuseLib"></div><div id="draftPreview"></div><div id="fmsg"></div><button class="btn g w" id="saveBtn" onclick="saveHostel()">${h ? "Save changes — students see it instantly" : "Publish hostel — students see it instantly"}</button>${h ? `<button class="btn alt w" style="margin-top:8px" onclick="editing=null;showForm()">Cancel edit</button>` : ""}</div>`;
  renderReuseLib(); renderDraftPreview();
}

function renderReuseLib() {
  const el = $("reuseLib"); if (!el) return;
  if (!MEDIA.length) { el.innerHTML = `<p class="mute sm">No past uploads yet.</p>`; return; }
  el.innerHTML = `<div class="media-grid">${MEDIA.map(m => {
    const ref = m.ref, url = Media.url(ref);
    const body = m.kind === "photo"
      ? `<label style="display:block;cursor:pointer"><input type="checkbox" ${draftPhotos.includes(ref) ? "checked" : ""} onchange="togglePhoto('${m.id}',this.checked)" style="margin:8px"> Use as photo<img src="${esc(url)}" alt="" loading="lazy"></label>`
      : `<video src="${esc(url)}" preload="metadata"></video><div style="display:flex;gap:6px;flex-wrap:wrap;padding:8px"><button class="small-btn" style="${draftVideo === ref ? "background:#dbeafe" : ""}" onclick="pickVideo('${m.id}','tour')">${draftVideo === ref ? "✓ Tour video" : "Use as tour"}</button><button class="small-btn" style="${draftDirection === ref ? "background:#dbeafe" : ""}" onclick="pickVideo('${m.id}','dir')">${draftDirection === ref ? "✓ Directions" : "Use as directions"}</button></div>`;
    return `<div class="media-card">${body}<div class="pad"><p class="sm"><b>${esc(m.name)}</b></p><p class="mute sm">${esc(m.kind)} · ${Media.fmt(m.size)}</p></div></div>`;
  }).join("")}</div>`;
}

function togglePhoto(id, on) {
  const ref = "media:" + id;
  if (on) { if (!draftPhotos.includes(ref)) draftPhotos.push(ref); } else draftPhotos = draftPhotos.filter(p => p !== ref);
  renderReuseLib(); renderDraftPreview();
}
function pickVideo(id, slot) {
  const ref = "media:" + id;
  if (slot === "tour") draftVideo = draftVideo === ref ? "" : ref; else draftDirection = draftDirection === ref ? "" : ref;
  const t = $("f-video-url"), d = $("f-dir-url");
  if (slot === "tour" && t) t.value = ""; if (slot === "dir" && d) d.value = "";
  renderReuseLib(); renderDraftPreview();
}

async function uploadToDraft(input, kind) {
  const files = [...input.files], box = $("upMsg"), cfg = CFG || {};
  const maxMb = kind === "photo" ? (cfg.media && cfg.media.max_photo_mb) || 10 : (cfg.media && cfg.media.max_video_mb) || 60;
  let done = 0, errs = [];
  for (const f of files) {
    box.innerHTML = note(`Uploading ${++done}/${files.length}: ${f.name}…`, "blue");
    if (kind !== "photo" && f.size > maxMb * 1048576) { errs.push(`${f.name}: larger than ${maxMb} MB`); continue; }
    try {
      const m = await Media.add(f, kind === "photo" ? "photo" : "video");
      MEDIA.unshift(m);
      if (kind === "photo") draftPhotos.push(m.ref); else if (kind === "video") draftVideo = m.ref; else draftDirection = m.ref;
    } catch (e) { errs.push(`${f.name}: ${e.message}`); }
  }
  input.value = "";
  box.innerHTML = errs.length ? note(errs.join(" | "), "err") : note("✅ Uploaded and added to this hostel's draft.", "ok");
  renderReuseLib(); renderDraftPreview();
}

function renderDraftPreview() {
  const el = $("draftPreview"); if (!el) return;
  const photos = Media.resolveList(draftPhotos), v = Media.url(draftVideo), d = Media.url(draftDirection);
  el.innerHTML = `<h3 style="margin-top:14px">Draft preview</h3>${photos.length ? `<div class="gallery">${photos.map(p => `<img src="${esc(p)}" alt="">`).join("")}</div>` : "<p class='mute sm'>No photos selected.</p>"}${v ? `<video controls preload="metadata" src="${esc(v)}" style="width:100%;border-radius:12px;margin-top:8px"></video>` : ""}${d ? `<video controls preload="metadata" src="${esc(d)}" style="width:100%;border-radius:12px;margin-top:8px"></video>` : ""}`;
}

async function saveHostel() {
  if (busy) return;
  const v = id => $(id).value.trim(), box = $("fmsg");
  const name = v("f-name"), area = v("f-area"), price = +v("f-price"), rooms = +v("f-rooms"), vacant = v("f-vacant") === "" ? NaN : +v("f-vacant");
  if (!name || !area || !price || !rooms || isNaN(vacant) || vacant < 0 || vacant > rooms) { box.innerHTML = note("Fill name, area, price and rooms. Vacant must be between 0 and total rooms.", "err"); return; }
  const videoUrl = v("f-video-url"), dirUrl = v("f-dir-url");
  const data = {
    name, area, gate: v("f-gate") || "Main Gate", type: $("f-type").value, price, walk: +v("f-walk") || 10, rooms, vacant, phone: v("f-phone") || me().phone || "",
    address: v("f-address"), desc: v("f-desc"), amenities: v("f-am").split(",").map(s => s.trim()).filter(Boolean),
    img: draftPhotos[0] || v("f-img"), photos: draftPhotos, video: videoUrl || draftVideo, directionVideo: dirUrl || draftDirection,
  };
  busy = true; $("saveBtn").disabled = true;
  try {
    const saved = editing ? await Api.put("/hostels/" + editing, data) : await Api.post("/hostels", data);
    H = await Api.get("/my/hostels");
    editing = null; renderMine(); showForm();
    $("fmsg").innerHTML = note("✅ Published. Students can now see this hostel + photos/videos.", "ok");
    window.scrollTo({ top: 0, behavior: "smooth" });
  } catch (e) { box.innerHTML = note(errText(e), "err"); $("saveBtn").disabled = false; }
  finally { busy = false; }
}

function editHostel(id) { editing = id; showForm(); window.scrollTo({ top: 0, behavior: "smooth" }); }
async function toggleVacant(id) {
  const h = H.find(x => x.id === id); if (!h) return;
  try { await Api.patch("/hostels/" + id, { vacant: h.vacant > 0 ? 0 : Math.min(1, h.rooms) }); H = await Api.get("/my/hostels"); renderMine(); }
  catch (e) { alert(errText(e)); }
}
async function delHostel(id) {
  if (!confirm("Delete this hostel? Uploads stay in My Uploads.")) return;
  try {
    const d = await Api.del("/hostels/" + id);
    if (d.unpublished) alert("This hostel has booking history, so it was unpublished instead of deleted.");
    H = await Api.get("/my/hostels"); if (editing === id) editing = null; renderMine(); showForm();
  } catch (e) { alert(errText(e)); }
}

// ---------- UPLOADS TAB ----------
function renderUploadsTab() {
  const list = MEDIA.filter(m => mediaFilter === "all" || m.kind === mediaFilter);
  const used = ref => H.filter(h => (h.photos || []).includes(ref) || h.video === ref || h.directionVideo === ref).map(h => h.name).join(", ");
  $("tabUploads").innerHTML = `<h1 style="font-size:28px">My Uploads</h1><p class="mute">Every photo / video you have uploaded. Reuse, preview, rename, download or delete. Deleting a hostel does NOT delete its uploads.</p><div class="card"><h3>⬆️ Upload new files</h3><div class="field"><label>📷 Photos</label><input type="file" accept="image/*" multiple onchange="uploadFiles(this,'photo')"></div><div class="field"><label>🎥 Videos</label><input type="file" accept="video/*" multiple onchange="uploadFiles(this,'video')"></div><div id="uploadMsg"></div></div>
<div class="field"><label for="mediaFilter">Filter</label><select id="mediaFilter" onchange="mediaFilter=this.value;renderUploadsTab()"><option value="all" ${mediaFilter === "all" ? "selected" : ""}>All uploads</option><option value="photo" ${mediaFilter === "photo" ? "selected" : ""}>Photos only</option><option value="video" ${mediaFilter === "video" ? "selected" : ""}>Videos only</option></select></div>
${list.length ? `<p class="mute sm">${list.length} file(s)</p><div class="media-grid">${list.map(m => { const url = Media.url(m.ref), u = used(m.ref); return `<div class="media-card">${m.kind === "photo" ? `<img src="${esc(url)}" alt="" loading="lazy">` : `<video src="${esc(url)}" controls preload="metadata"></video>`}<div class="pad"><p><b>${esc(m.name)}</b></p><p class="mute sm">${esc(m.kind)} · ${Media.fmt(m.size)} · ${new Date(m.created).toLocaleDateString()}</p><p class="mute sm">${u ? "Used in: " + esc(u) : "Not used yet"}</p><div style="display:flex;gap:6px;flex-wrap:wrap;margin-top:8px"><button class="small-btn" onclick="previewMedia('${m.id}')">Preview</button><button class="small-btn" onclick="renameMedia('${m.id}')">Rename</button><a class="small-btn" href="${esc(Media.url(m.ref, { download: true }))}">Download</a><button class="small-btn danger" onclick="deleteMedia('${m.id}')">Delete</button></div></div></div>`; }).join("")}</div>` : `<p class="empty">No uploads yet.</p>`}`;
}

async function uploadFiles(input, kind) {
  const files = [...input.files], box = $("uploadMsg"), errs = [];
  let n = 0;
  for (const f of files) {
    box.innerHTML = note(`Uploading ${++n}/${files.length}: ${f.name}…`, "blue");
    try { MEDIA.unshift(await Media.add(f, kind)); } catch (e) { errs.push(`${f.name}: ${e.message}`); }
  }
  input.value = "";
  renderUploadsTab();
  $("uploadMsg").innerHTML = errs.length ? note(errs.join(" | "), "err") : note("✅ Saved to My Uploads.", "ok");
}

function previewMedia(id) {
  const m = MEDIA.find(x => x.id === id); if (!m) return;
  const url = Media.url(m.ref);
  document.body.insertAdjacentHTML("beforeend", `<div class="ov" onclick="if(event.target===this)this.remove()"><div class="sh"><h3>${esc(m.name)}</h3>${m.kind === "photo" ? `<img src="${esc(url)}" alt="" style="width:100%;border-radius:12px;margin-top:10px">` : `<video src="${esc(url)}" controls style="width:100%;border-radius:12px;margin-top:10px"></video>`}<button class="btn alt w" style="margin-top:10px" onclick="this.closest('.ov').remove()">Close</button></div></div>`);
}
async function renameMedia(id) {
  const m = MEDIA.find(x => x.id === id); if (!m) return;
  const n = prompt("Rename file:", m.name); if (!n || !n.trim()) return;
  try { const u = await Media.rename(id, n.trim()); Object.assign(m, u); renderUploadsTab(); } catch (e) { alert(errText(e)); }
}
async function deleteMedia(id) {
  if (!confirm("Delete this upload? It will be removed from any hostel using it.")) return;
  try { await Media.remove(id); MEDIA = MEDIA.filter(m => m.id !== id); H = await Api.get("/my/hostels"); renderUploadsTab(); renderMine(); }
  catch (e) { alert(errText(e)); }
}

// ---------- BOOT ----------
(async function boot() {
  try { CFG = await Api.get("/config", { auth: false }); } catch (e) { showBanner("Can't reach the Comfort Housing server (" + Api.base + "). " + e.message); }
  await Auth.init();
  if (me() && me().role === "landlord") renderPortal(); else renderAuth();
})();
