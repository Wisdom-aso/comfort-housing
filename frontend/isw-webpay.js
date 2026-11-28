// isw-webpay.js — launches Interswitch Web Checkout (inline). Same call shape as the react-isw-webpay package.
// All payment parameters (merchant code, pay item, txn_ref, amount in KOBO, mode, script URL) come from the
// backend (POST /bookings). onComplete only means "the popup finished" — the backend still verifies with Interswitch.
let _iswLoad = { url: null, promise: null };
function _loadIswScript(url) {
  if (window.webpayCheckout) return Promise.resolve(true);
  if (_iswLoad.promise && _iswLoad.url === url) return _iswLoad.promise;
  _iswLoad.url = url;
  _iswLoad.promise = new Promise(res => {
    const s = document.createElement("script");
    s.src = url; s.async = true;
    s.onload = () => res(!!window.webpayCheckout);
    s.onerror = () => { _iswLoad = { url: null, promise: null }; s.remove(); res(false); };
    document.head.appendChild(s);
  });
  return _iswLoad.promise;
}

async function WebPayModal({ isOpen, onClose, paymentRequest, options = {} }) {
  if (!isOpen) return;
  const pr = paymentRequest || {};
  const close = () => onClose && onClose();
  if (!pr.merchant_code || !pr.pay_item_id || !pr.txn_ref || !pr.amount) {
    options.onLoadError && options.onLoadError({ desc: "Payment details are incomplete. Please try again." }); close(); return;
  }
  if (!["TEST", "LIVE"].includes(String(pr.mode || "").toUpperCase())) {
    options.onLoadError && options.onLoadError({ desc: "Payment mode must be TEST or LIVE." }); close(); return;
  }
  const ok = await Promise.race([_loadIswScript(pr.scriptUrl), new Promise(r => setTimeout(() => r(false), 20000))]);
  if (!ok) {
    options.onLoadError && options.onLoadError({ desc: "The Interswitch checkout could not load. Check your connection or disable ad-blockers, then try again." }); close(); return;
  }
  try {
    window.webpayCheckout({
      merchant_code: pr.merchant_code,
      pay_item_id: pr.pay_item_id,
      txn_ref: pr.txn_ref,
      amount: pr.amount,
      currency: pr.currency || 566,
      cust_id: pr.cust_id,
      cust_email: pr.cust_email || pr.cust_id,
      cust_name: pr.cust_name || "",
      pay_item_name: pr.pay_item_name || "",
      mode: pr.mode,
      site_redirect_url: pr.site_redirect_url || (location.origin + location.pathname),
      onComplete: res => {
        const code = String((res && (res.resp || res.ResponseCode || res.responseCode)) || "");
        const desc = String((res && res.desc) || "");
        close();
        if (code === "00") options.onSuccess && options.onSuccess(res);
        else if (code === "Z6" || code === "" || /cancel/i.test(desc)) options.onCancel && options.onCancel(res);
        else options.onError && options.onError(res);
      },
    });
  } catch (e) {
    options.onLoadError && options.onLoadError({ desc: e.message }); close();
  }
}
