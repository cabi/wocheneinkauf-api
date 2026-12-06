import QRCode from "qrcode";
import type { Controller } from "../controller";
import {
  makeAndroidLink,
  makeAndroidBundleLink,
  safeHttp,
  formatCode,
  normalizeBundle,
} from "../links";
import { shareErrorText } from "../i18n";
import { el, button, dialog, text, notify } from "./dom";

const MAX_LISTS = 20;

export function share(c: Controller, mode: "share" | "code" = "share") {
  if (mode === "code") return showCode(c);
  const candidates = c.shareCandidates();
  if (!candidates.length) return;
  c.clearShareCache();
  const d = dialog(c, text(c, "share"));
  const picks = new Map(candidates.map((m, i) => [m.code, i < MAX_LISTS]));
  const box = el(
    "fieldset",
    "share-lists",
    el("legend", "", text(c, "shareLists")),
  );
  const hint = el("p", "muted");
  hint.setAttribute("aria-live", "polite");
  let view: "link" | "qr" = "link";
  const linkTab = button(
    text(c, "shareLink"),
    () => {
      view = "link";
      void draw();
    },
    "segment",
  );
  const qrTab = button(
    text(c, "qr"),
    () => {
      view = "qr";
      void draw();
    },
    "segment",
  );
  const toggle = el("div", "segmented", linkTab, qrTab);
  toggle.setAttribute("role", "group");
  const output = el("div", "share-output");
  const error = el("p", "error");
  error.setAttribute("role", "alert");
  const native = el("a", "button subtle", text(c, "openAndroid"));
  // The resolved link and the codes it was made for. Copy and Share use
  // it synchronously, so clipboard and share sheet run within the click's
  // user activation; without one they request the link again first.
  let ready: { codes: string[]; link: string } | null = null;
  const copy = button(text(c, "copy"), async () => {
    if (!ready) return void draw();
    const { link } = ready;
    try {
      await navigator.clipboard.writeText(link);
      notify(c, "copied");
    } catch {
      const area = output.querySelector("textarea");
      area?.focus();
      area?.select();
    }
  });
  const send = button(text(c, "share"), async () => {
    if (!ready) return void draw();
    const { codes, link } = ready;
    const names = codes.map(
      (code) => candidates.find((m) => m.code === code)!.name,
    );
    try {
      await navigator.share({
        title: "Wocheneinkauf",
        text:
          names.length === 1
            ? text(c, "shareBody") + " „" + names[0] + "“"
            : text(c, "shareListsBody") + ": " + names.join(", "),
        url: link,
      });
    } catch {
      /* Cancel leaves copy controls available. */
    }
  });
  for (const m of candidates) {
    const input = el("input");
    input.type = "checkbox";
    input.checked = picks.get(m.code)!;
    input.addEventListener("change", () => {
      picks.set(m.code, input.checked);
      void draw();
    });
    box.append(el("label", "check", input, m.name));
  }
  const selected = () =>
    candidates.map((m) => m.code).filter((code) => picks.get(code));
  const usable = (codes: string[]) =>
    codes.length > 0 && codes.length <= MAX_LISTS;
  const pending = new Map<string, Promise<string>>();
  const linkFor = (codes: string[]) => {
    const key = codes.join(",");
    let p = pending.get(key);
    if (!p) {
      p = c.shareLink(codes).finally(() => pending.delete(key));
      pending.set(key, p);
    }
    return p;
  };
  async function current(
    codes: string[],
    stale: () => boolean,
  ): Promise<string | null> {
    error.textContent = "";
    try {
      return await linkFor(codes);
    } catch (e) {
      if (!stale()) error.textContent = shareErrorText(c.prefs.language, e);
      return null;
    }
  }
  let request = 0;
  async function draw() {
    const codes = selected();
    for (const input of box.querySelectorAll<HTMLInputElement>("input"))
      input.disabled = !input.checked && codes.length >= MAX_LISTS;
    hint.textContent = !codes.length
      ? text(c, "shareNone")
      : candidates.length > MAX_LISTS && codes.length >= MAX_LISTS
        ? text(c, "shareMax")
        : "";
    linkTab.setAttribute("aria-pressed", String(view === "link"));
    qrTab.setAttribute("aria-pressed", String(view === "qr"));
    const ok = usable(codes);
    linkTab.disabled = qrTab.disabled = !ok;
    copy.disabled = send.disabled = true;
    ready = null;
    native.hidden = true;
    const mine = ++request;
    output.replaceChildren(ok ? el("progress", "") : "");
    if (!ok) {
      error.textContent = "";
      return;
    }
    const link = await current(codes, () => mine !== request);
    if (mine !== request) return;
    output.replaceChildren();
    copy.disabled = send.disabled = false;
    if (!link) return;
    ready = { codes, link };
    const api = safeHttp(c.info?.api_url ?? null) ?? c.base;
    const token =
      codes.length > 1 ? normalizeBundle(new URL(link).hash.slice(1)) : null;
    native.href = token
      ? makeAndroidBundleLink(api, token)
      : makeAndroidLink(api, codes[0]);
    native.hidden = false;
    if (view === "qr") {
      const canvas = el("canvas", "qr");
      canvas.setAttribute("aria-label", text(c, "qr"));
      output.append(canvas);
      void QRCode.toCanvas(canvas, link, {
        width: 280,
        margin: 2,
        errorCorrectionLevel: "M",
      }).catch(() =>
        canvas.replaceWith(el("p", "error", text(c, "http_error"))),
      );
    } else {
      const area = el("textarea", "share-link");
      area.readOnly = true;
      area.value = link;
      area.setAttribute("aria-label", text(c, "shareLink"));
      output.append(area);
    }
  }
  d.body.append(
    box,
    hint,
    toggle,
    output,
    error,
    el("p", "", text(c, "joinBody")),
    native,
  );
  d.actions.append(copy);
  if ("share" in navigator) d.actions.append(send);
  d.actions.append(button(text(c, "close"), d.close));
  void draw();
}

function showCode(c: Controller) {
  const code = c.prefs.activeCode;
  if (!code) return;
  const d = dialog(c, text(c, "code"));
  const area = el("textarea", "share-link");
  area.readOnly = true;
  area.value = formatCode(code);
  area.setAttribute("aria-label", text(c, "code"));
  d.body.append(el("p", "", text(c, "joinBody")), area);
  d.actions.append(
    button(text(c, "copy"), async () => {
      try {
        await navigator.clipboard.writeText(area.value);
        notify(c, "copied");
      } catch {
        area.focus();
        area.select();
      }
    }),
    button(text(c, "close"), d.close),
  );
}
