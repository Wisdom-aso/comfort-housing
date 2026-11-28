// auth.js — accounts live on the server (passwords hashed with bcrypt/argon, sessions = random bearer tokens).
// The current user is cached in localStorage for instant rendering and refreshed from GET /me on page load.
const Auth = {
  KEY: "ch_user",
  current() { try { return JSON.parse(localStorage.getItem(this.KEY)); } catch (e) { return null; } },
  set(u) { try { u ? localStorage.setItem(this.KEY, JSON.stringify(u)) : localStorage.removeItem(this.KEY); } catch (e) {} },

  /** Call once on page load: validates the stored token with the server. */
  async init() {
    if (!Api.token()) { this.set(null); return null; }
    try { const u = await Api.get("/me"); this.set(u); return u; }
    catch (e) {
      if (e.status === 401) { Api.setToken(""); this.set(null); }
      return this.current();   // network error: keep the cached user, the next call will re-check
    }
  },
  async signup({ name, email, pass, phone, role, nin }) {
    const d = await Api.post("/auth/signup", { name, email, password: pass, phone, role, nin: nin || undefined }, { auth: false });
    Api.setToken(d.token); this.set(d.user); return d.user;
  },
  async login(email, pass) {
    const d = await Api.post("/auth/login", { email, password: pass }, { auth: false });
    Api.setToken(d.token); this.set(d.user); return d.user;
  },
  async logout() {
    try { await Api.post("/auth/logout"); } catch (e) { /* token may already be gone */ }
    Api.setToken(""); this.set(null);
  },
  /** Landlord NIN check (server decides: demo mode = 11-digit format check, manual = admin approval). */
  async verifyKYC(nin) {
    const d = await Api.post("/me/kyc", { nin });
    this.set(d.user); return d;
  },
};
