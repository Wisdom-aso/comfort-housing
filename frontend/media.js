// media.js — photos/videos are uploaded to the PHP backend (not the browser). Hostels store small refs:
// "media:<uid>" (an upload) or a plain https:// URL (external link).
const Media = {
  isRef(ref) { return typeof ref === "string" && ref.startsWith("media:"); },
  /** ref -> URL usable in <img>/<video>. Sync. */
  url(ref, { download = false } = {}) {
    if (!ref) return "";
    if (!this.isRef(ref)) return ref;
    return Api.base + "/media/" + ref.slice(6) + "/file" + (download ? "?dl=1" : "");
  },
  urlFor(ref) { return this.url(ref); },                                   // legacy alias
  resolveList(refs) { return (refs || []).map(r => this.url(r)).filter(Boolean); },

  async list() { return Api.get("/my/media"); },
  async remove(id) { return Api.del("/media/" + id); },
  async rename(id, name) { return Api.patch("/media/" + id, { name }); },

  /** Uploads one file. Photos are downscaled in the browser first (max 1600px, JPEG) to save storage and data. */
  async add(file, kind) {
    let f = file;
    if (kind === "photo" && /^image\/(jpeg|png|webp)$/.test(file.type)) f = await this.shrink(file).catch(() => file);
    const fd = new FormData();
    fd.append("file", f, f.name || file.name);
    fd.append("kind", kind === "photo" ? "photo" : "video");
    return Api.request("POST", "/media", { form: fd });
  },
  shrink(file, max = 1600, quality = 0.82) {
    return new Promise((resolve, reject) => {
      const img = new Image(), u = URL.createObjectURL(file);
      img.onload = () => {
        URL.revokeObjectURL(u);
        const s = Math.min(1, max / Math.max(img.width, img.height));
        if (s === 1 && file.size < 600 * 1024) return resolve(file);
        const c = document.createElement("canvas");
        c.width = Math.round(img.width * s); c.height = Math.round(img.height * s);
        c.getContext("2d").drawImage(img, 0, 0, c.width, c.height);
        c.toBlob(b => b ? resolve(new File([b], file.name.replace(/\.\w+$/, "") + ".jpg", { type: "image/jpeg" })) : reject(new Error("shrink failed")), "image/jpeg", quality);
      };
      img.onerror = () => { URL.revokeObjectURL(u); reject(new Error("bad image")); };
      img.src = u;
    });
  },
  fmt(n) { if (n < 1024) return n + " B"; if (n < 1048576) return (n / 1024).toFixed(0) + " KB"; return (n / 1048576).toFixed(1) + " MB"; },
};
