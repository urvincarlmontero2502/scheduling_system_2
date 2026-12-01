const siteKey = import.meta.env.VITE_RECAPTCHA_SITE_KEY;
const readinessTimeoutMs = 10000;
const pollIntervalMs = 50;
let scriptPromise;

function waitForRecaptchaReady() {
  return new Promise((resolve, reject) => {
    let pollTimer;
    let settled = false;
    const timeout = setTimeout(() => {
      settled = true;
      clearTimeout(pollTimer);
      reject(new Error("Could not initialize reCAPTCHA. Please try again."));
    }, readinessTimeoutMs);

    function checkReadiness() {
      if (settled) return;
      const recaptcha = window.grecaptcha;
      if (
        typeof recaptcha?.ready !== "function" ||
        typeof recaptcha?.execute !== "function"
      ) {
        pollTimer = setTimeout(checkReadiness, pollIntervalMs);
        return;
      }

      try {
        recaptcha.ready(() => {
          if (settled) return;
          settled = true;
          clearTimeout(timeout);
          if (typeof window.grecaptcha?.execute !== "function") {
            reject(new Error("Could not initialize reCAPTCHA. Please try again."));
            return;
          }
          resolve(window.grecaptcha);
        });
      } catch (error) {
        settled = true;
        clearTimeout(timeout);
        reject(error);
      }
    }

    checkReadiness();
  });
}

function loadRecaptcha() {
  if (!siteKey) {
    return Promise.reject(
      new Error("reCAPTCHA is not configured. Please contact the system administrator."),
    );
  }

  if (window.grecaptcha) return waitForRecaptchaReady();
  if (scriptPromise) return scriptPromise;

  let script;
  scriptPromise = new Promise((resolve, reject) => {
    const loadTimeout = setTimeout(() => {
      reject(new Error("Could not load reCAPTCHA. Check your connection and try again."));
    }, readinessTimeoutMs);
    script = document.createElement("script");
    script.src = `https://www.google.com/recaptcha/api.js?render=${encodeURIComponent(siteKey)}`;
    script.async = true;
    script.defer = true;
    script.onload = () => {
      clearTimeout(loadTimeout);
      waitForRecaptchaReady().then(resolve, reject);
    };
    script.onerror = () => {
      clearTimeout(loadTimeout);
      reject(new Error("Could not load reCAPTCHA. Check your connection and try again."));
    };
    document.head.appendChild(script);
  }).catch((error) => {
    script?.remove();
    scriptPromise = null;
    throw error;
  });

  return scriptPromise;
}

export async function executeLoginRecaptcha() {
  const recaptcha = await loadRecaptcha();
  return recaptcha.execute(siteKey, { action: "login" });
}
