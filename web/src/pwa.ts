export async function registerPwa(
  base: URL,
  onUpdate: (activate: () => void) => void,
): Promise<void> {
  if (!("serviceWorker" in navigator) || !window.isSecureContext) return;
  try {
    const registration = await navigator.serviceWorker.register(
      new URL("sw.js", base),
      { scope: base.pathname, updateViaCache: "none" },
    );
    let requested = false;
    const offer = () => {
      if (registration.waiting && navigator.serviceWorker.controller)
        onUpdate(() => {
          requested = true;
          registration.waiting?.postMessage({ type: "ACTIVATE" });
        });
    };
    offer();
    registration.addEventListener("updatefound", () => {
      registration.installing?.addEventListener("statechange", offer);
    });
    navigator.serviceWorker.addEventListener("controllerchange", () => {
      if (requested) location.reload();
    });
  } catch {
    /* PWA is optional; the live webclient remains available. */
  }
}
