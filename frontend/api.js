// api.js — tiny fetch wrapper for the PHP backend (Bearer-token auth, cross-origin).
class ApiError extends Error {
  constructor(message, { status = 0, code = "error", details = null } = {}) {
    super(message); this.status = status; this.code = code; this.details = details;
  }
}

const Api = {
  base: String((window.CH_CONFIG && window.CH_CONFIG.API_BASE) || "").replace(/\/+$/, ""),
  TOKEN_KEY: "ch_token",
  token() { try { return localStorage.getItem(this.TOKEN_KEY) || ""; } catch (e) { return ""; } },
  setToken(t) { try { t ? localStorage.setItem(this.TOKEN_KEY, t) : localStorage.removeItem(this.TOKEN_KEY); } catch (e) {} },

  async request(method, path, { body, form, auth = true, query } = {}) {
    let url = this.base + path;
    if (query) {
      const qs = new URLSearchParams(Object.entries(query).filter(([, v]) => v !== undefined && v !== null && v !== "")).toString();
      if (qs) url += (url.includes("?") ? "&" : "?") + qs;
    }
    const headers = { Accept: "application/json" };
    const tok = this.token();
    if (auth && tok) headers.Authorization = "Bearer " + tok;
    let payload;
    if (form) payload = form;
    else if (body !== undefined) { headers["Content-Type"] = "application/json"; payload = JSON.stringify(body); }

    let res;
    try {
      res = await fetch(url, { method, headers, body: payload });
    } catch (e) {
      throw new ApiError("Cannot reach the server. Check your internet connection and try again.", { code: "network" });
    }
    let json = null;
    try { json = await res.json(); } catch (e) { /* non-JSON */ }
    if (!res.ok || !json || json.ok === false) {
      const err = (json && json.error) || {};
      if (res.status === 401 && tok && err.code === "unauthorized") { Api.setToken(""); try { localStorage.removeItem("ch_user"); } catch (e) {} }
      throw new ApiError(err.message || "Request failed (" + res.status + ").", { status: res.status, code: err.code || "http_" + res.status, details: err.details || null });
    }
    return json.data;
  },
  get(path, opts) { return this.request("GET", path, opts); },
  post(path, body, opts) { return this.request("POST", path, { ...(opts || {}), body: body === undefined ? {} : body }); },
  put(path, body, opts) { return this.request("PUT", path, { ...(opts || {}), body }); },
  patch(path, body, opts) { return this.request("PATCH", path, { ...(opts || {}), body }); },
  del(path, opts) { return this.request("DELETE", path, opts); },
};

// Human-friendly message from an ApiError (adds field details for 422s).
function errText(e) {
  if (e && e.details && typeof e.details === "object") {
    const parts = Object.entries(e.details).filter(([k]) => k !== "attempts_left").map(([k, v]) => k + ": " + v);
    if (parts.length) return (e.message ? e.message + " " : "") + "(" + parts.join("; ") + ")";
  }
  return (e && e.message) || "Something went wrong.";
}
