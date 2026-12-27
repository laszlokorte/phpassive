(() => {
  const script =
    document.currentScript ||
    Array.from(document.scripts).find((candidate) =>
      /(?:^|\/)push\.js(?:[?#]|$)/.test(candidate.src),
    );
  if (!script) {
    return;
  }

  const scriptUrl = new URL(script.src, window.location.href);
  const baseUrl = new URL(".", scriptUrl);
  const swUrl = new URL("sw.js", baseUrl);
  const configUrl = new URL("push.php?action=config", baseUrl);
  const apiUrl = new URL("push.php", baseUrl);

  function urlBase64ToUint8Array(value) {
    const padding = "=".repeat((4 - (value.length % 4)) % 4);
    const base64 = (value + padding).replace(/-/g, "+").replace(/_/g, "/");
    const raw = atob(base64);
    const output = new Uint8Array(raw.length);
    for (let i = 0; i < raw.length; i++) {
      output[i] = raw.charCodeAt(i);
    }
    return output;
  }

  async function getPublicKey() {
    const response = await fetch(configUrl, { credentials: "same-origin" });
    if (!response.ok) {
      throw new Error("Push-Konfiguration konnte nicht geladen werden.");
    }
    const data = await response.json();
    if (!data || typeof data.publicKey !== "string" || data.publicKey === "") {
      throw new Error("Push-Schlüssel fehlt.");
    }
    return data.publicKey;
  }

  async function registerWorker() {
    if (
      !("serviceWorker" in navigator) ||
      !("PushManager" in window) ||
      !("Notification" in window)
    ) {
      throw new Error(
        "Dieser Browser unterstützt keine Push-Benachrichtigungen.",
      );
    }

    const registration = await navigator.serviceWorker.register(swUrl.href, {
      scope: baseUrl.href,
    });
    await navigator.serviceWorker.ready;
    return registration;
  }

  async function post(payload) {
    const response = await fetch(apiUrl, {
      method: "POST",
      credentials: "same-origin",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify(payload),
    });

    let data = {};
    try {
      data = await response.json();
    } catch {
      // Keep the status-based error below.
    }

    if (!response.ok) {
      throw new Error(data.error || "Anfrage fehlgeschlagen.");
    }
    return data;
  }

  async function subscribe(channel, token) {
    if (
      !("serviceWorker" in navigator) ||
      !("PushManager" in window) ||
      !("Notification" in window)
    ) {
      throw new Error(
        "Dieser Browser unterstützt keine Push-Benachrichtigungen.",
      );
    }

    const permission = await Notification.requestPermission();
    if (permission !== "granted") {
      throw new Error("Benachrichtigungen wurden nicht erlaubt.");
    }

    const registration = await registerWorker();
    const publicKey = await getPublicKey();
    let subscription = await registration.pushManager.getSubscription();

    if (!subscription) {
      subscription = await registration.pushManager.subscribe({
        userVisibleOnly: true,
        applicationServerKey: urlBase64ToUint8Array(publicKey),
      });
    }

    await post({
      action: "subscribe",
      token,
      channel,
      subscription: subscription.toJSON(),
    });
  }

  async function unsubscribe(channel, token) {
    const registration = await registerWorker();
    const subscription = await registration.pushManager.getSubscription();
    if (!subscription) {
      return;
    }

    await post({
      action: "unsubscribe",
      token,
      channel,
      endpoint: subscription.endpoint,
    });
    await subscription.unsubscribe();
  }

  window.BrowserPush = { subscribe, unsubscribe };

  function init() {
    document.querySelectorAll("[data-push-admin]").forEach((form) => {
      const channel = form.getAttribute("data-channel") || "contact";
      const tokenInput = form.querySelector('input[name="token"]');
      const status = form.querySelector("[data-push-status]");
      const subscribeButton = form.querySelector("[data-push-subscribe]");
      const unsubscribeButton = form.querySelector("[data-push-unsubscribe]");

      const setStatus = (message, isError = false) => {
        if (!status) {
          return;
        }
        status.textContent = message;
        status.dataset.error = isError ? "true" : "false";
      };

      const getToken = () => (tokenInput ? tokenInput.value.trim() : "");

      if (subscribeButton) {
        subscribeButton.addEventListener("click", async () => {
          const token = getToken();
          if (!token) {
            setStatus("Bitte Admin-Token eingeben.", true);
            return;
          }
          subscribeButton.disabled = true;
          setStatus("Verbinde…");
          try {
            await subscribe(channel, token);
            setStatus("Benachrichtigungen aktiviert.");
          } catch (error) {
            setStatus(error.message || "Fehler beim Aktivieren.", true);
          } finally {
            subscribeButton.disabled = false;
          }
        });
      }

      if (unsubscribeButton) {
        unsubscribeButton.addEventListener("click", async () => {
          const token = getToken();
          if (!token) {
            setStatus("Bitte Admin-Token eingeben.", true);
            return;
          }
          unsubscribeButton.disabled = true;
          setStatus("Entferne…");
          try {
            await unsubscribe(channel, token);
            setStatus("Benachrichtigungen deaktiviert.");
          } catch (error) {
            setStatus(error.message || "Fehler beim Deaktivieren.", true);
          } finally {
            unsubscribeButton.disabled = false;
          }
        });
      }
    });
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", init);
  } else {
    init();
  }
})();
