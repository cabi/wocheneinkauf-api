import type { Controller } from "../controller";
import { translate, type Key, errorText } from "../i18n";
export type Child = Node | string | null | undefined | false;
export function el<K extends keyof HTMLElementTagNameMap>(
  tag: K,
  cls = "",
  ...children: Child[]
): HTMLElementTagNameMap[K] {
  const node = document.createElement(tag);
  node.className = cls;
  for (const child of children)
    if (child !== null && child !== undefined && child !== false)
      node.append(child);
  return node;
}
export const text = (c: Controller, key: Key) =>
  translate(c.prefs.language, key);
export function button(
  label: string,
  action: () => unknown,
  cls = "button",
): HTMLButtonElement {
  const b = el("button", cls, label);
  b.type = "button";
  b.addEventListener("click", () => void action());
  return b;
}
export function field(
  label: string,
  value = "",
  max = 200,
): { wrap: HTMLElement; input: HTMLInputElement } {
  const input = el("input");
  input.value = value;
  input.maxLength = max;
  const id = "field-" + Math.random().toString(36).slice(2);
  input.id = id;
  const l = el("label", "", label);
  l.htmlFor = id;
  return { wrap: el("div", "field", l, input), input };
}
export function dialog(
  c: Controller,
  title: string,
): {
  node: HTMLDialogElement;
  body: HTMLElement;
  actions: HTMLElement;
  close: () => void;
} {
  const node = el("dialog", "modal");
  node.setAttribute("aria-label", title);
  const body = el("div", "dialog-body");
  const actions = el("div", "dialog-actions");
  const close = () => node.close();
  node.append(
    el(
      "header",
      "dialog-heading",
      el("h2", "", title),
      button("×", close, "icon close"),
    ),
    body,
    actions,
  );
  node.querySelector("button")!.setAttribute("aria-label", text(c, "close"));
  document.body.append(node);
  node.showModal();
  const generation = c.session;
  const unsubscribe = c.subscribe(() => {
    if (c.session !== generation) close();
  });
  node.addEventListener(
    "close",
    () => {
      unsubscribe();
      node.remove();
    },
    { once: true },
  );
  return { node, body, actions, close };
}
export function formDialog(
  c: Controller,
  title: string,
  label: string,
  initial: string,
  submit: (value: string) => Promise<boolean>,
  max = 200,
) {
  const d = dialog(c, title);
  const f = el("form");
  const { wrap, input } = field(label, initial, max);
  input.required = true;
  const error = el("p", "error");
  error.setAttribute("role", "alert");
  const save = el("button", "button primary", text(c, "save"));
  save.type = "submit";
  f.append(
    wrap,
    error,
    el(
      "div",
      "dialog-actions",
      button(text(c, "cancel"), d.close, "button subtle"),
      save,
    ),
  );
  d.body.append(f);
  f.addEventListener("submit", async (e) => {
    e.preventDefault();
    save.disabled = true;
    try {
      if (await submit(input.value.trim())) d.close();
      else error.textContent = errorText(c.prefs.language, c.error);
    } finally {
      save.disabled = false;
    }
  });
  input.focus();
  return { d, input, f };
}
export function confirmation(
  c: Controller,
  title: string,
  body: string,
  action: () => Promise<boolean | void>,
) {
  const d = dialog(c, title);
  d.body.append(el("p", "", body));
  const error = el("p", "error");
  d.body.append(error);
  const ok = button(
    text(c, "continue"),
    async () => {
      ok.disabled = true;
      try {
        const success = await action();
        if (success !== false) d.close();
        else error.textContent = errorText(c.prefs.language, c.error);
      } finally {
        ok.disabled = false;
      }
    },
    "button primary",
  );
  d.actions.append(button(text(c, "cancel"), d.close, "button subtle"), ok);
  return d;
}
export function notify(c: Controller, message: string) {
  c.message = message;
  c.emit();
}
