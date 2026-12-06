import type { Controller } from "../controller";
import type { SessionImages } from "../image-cache";
import type { Item, BundleList } from "../model";
import { displayText } from "../model";
import { isBulk } from "../item-links";
import {
  parseJoin,
  safeHttp,
  makeAndroidLink,
  makeAndroidBundleLink,
} from "../links";
import { suggestWords, fold } from "../suggestions";
import { errorText } from "../i18n";
import { preparePhoto } from "../photos";
import {
  el,
  button,
  dialog,
  field,
  text,
  formDialog,
  confirmation,
} from "./dom";
import { emojiButton } from "./emoji-picker";
export function settings(c: Controller, initial = false, onDone?: () => void) {
  const d = dialog(c, text(c, "settings"));
  if (initial) {
    d.node.querySelector(".close")?.remove();
    d.node.addEventListener("cancel", (e) => e.preventDefault());
  }
  const f = el("form");
  const name = field(text(c, "name"), c.prefs.author, 40);
  name.input.required = true;
  name.input.setAttribute("autocomplete", "nickname");
  const lang = el("select");
  lang.setAttribute("aria-label", text(c, "language"));
  for (const [value, label] of [
    ["de", "Deutsch"],
    ["en", "English"],
  ]) {
    const o = el("option", "", label);
    o.value = value;
    lang.append(o);
  }
  lang.value = c.prefs.language;
  const theme = el("select");
  theme.setAttribute("aria-label", text(c, "theme"));
  for (const value of ["system", "light", "dark"] as const) {
    const o = el("option", "", text(c, `theme_${value}`));
    o.value = value;
    theme.append(o);
  }
  theme.value = c.prefs.theme;
  const save = el(
    "button",
    "button primary",
    text(c, initial ? "continue" : "save"),
  );
  save.type = "submit";
  f.append(
    name.wrap,
    el("label", "field", text(c, "language"), lang),
    el("label", "field", text(c, "theme"), theme),
    save,
  );
  f.addEventListener("submit", (e) => {
    e.preventDefault();
    if (!name.input.value.trim()) return;
    c.settings(
      name.input.value,
      lang.value === "de" ? "de" : "en",
      theme.value === "light" || theme.value === "dark"
        ? theme.value
        : "system",
    );
    d.close();
    onDone?.();
  });
  d.body.append(f);
  if (initial && location.hash) {
    const target = parseJoin(
      location.href,
      c.base,
      safeHttp(c.info?.share_url ?? null),
    );
    if (target.kind === "local")
      d.body.append(androidInvitation(c, target.code));
    if (target.kind === "bundle")
      d.body.append(androidBundleInvitation(c, target.token));
  }
  name.input.focus();
}
export function createList(c: Controller) {
  formDialog(
    c,
    text(c, "newList"),
    text(c, "listName"),
    "",
    (name) => c.create(name),
    60,
  );
}
export function joinList(c: Controller, input?: string) {
  if (input) {
    showJoin(c, input);
    return;
  }
  const d = dialog(c, text(c, "join"));
  const f = el("form");
  const link = field(text(c, "linkCode"), "", 4096);
  link.input.required = true;
  const submit = el("button", "button primary", text(c, "join"));
  submit.type = "submit";
  f.append(link.wrap, submit);
  f.addEventListener("submit", (e) => {
    e.preventDefault();
    d.close();
    showJoin(c, link.input.value);
  });
  d.body.append(f);
  link.input.focus();
}
function showJoin(c: Controller, input: string) {
  const target = parseJoin(input, c.base, safeHttp(c.info?.share_url ?? null));
  if (target.kind === "invalid") {
    const d = dialog(c, text(c, "join"));
    d.body.append(el("p", "error", text(c, "invalid_code")));
    return;
  }
  if (target.kind === "external") {
    const d = dialog(c, text(c, "join"));
    const a = el("a", "button primary", text(c, "openExternal"));
    a.href = target.url;
    d.body.append(
      el("p", "", text(c, "external")),
      el(
        "p",
        "code",
        new URL(target.url).origin + new URL(target.url).pathname,
      ),
      a,
    );
    return;
  }
  if (target.kind === "bundle") {
    showBundle(c, target.token);
    return;
  }
  const d = confirmation(c, text(c, "confirmJoin"), text(c, "joinBody"), () =>
    c.join(target.code),
  );
  d.body.append(el("p", "muted", c.base.origin + c.base.pathname));
  d.body.append(androidInvitation(c, target.code));
  d.node.addEventListener("close", clearHash, { once: true });
}
function clearHash() {
  if (location.hash)
    history.replaceState(null, "", location.pathname + location.search);
}
function showBundle(c: Controller, token: string) {
  const d = dialog(c, text(c, "bundleTitle"));
  d.node.addEventListener("close", clearHash, { once: true });
  const status = el("progress", "");
  status.setAttribute("aria-label", text(c, "loading"));
  d.body.append(status);
  const finish = (message: HTMLElement) => {
    d.body.append(message);
    d.actions.append(button(text(c, "close"), d.close, "button primary"));
  };
  void c.bundleLists(token).then(
    (lists: BundleList[]) => {
      status.remove();
      if (!lists.length) {
        finish(el("p", "", text(c, "bundleKnown")));
        return;
      }
      const picks = new Map(lists.map((x) => [x.code, true]));
      const box = el("fieldset", "share-lists");
      const error = el("p", "error");
      error.setAttribute("role", "alert");
      const ok = button(
        text(c, "bundleJoin"),
        async () => {
          ok.disabled = true;
          try {
            if (await c.joinBundle(lists.filter((x) => picks.get(x.code))))
              d.close();
            else error.textContent = errorText(c.prefs.language, c.error);
          } finally {
            ok.disabled = ![...picks.values()].some(Boolean);
          }
        },
        "button primary",
      );
      for (const x of lists) {
        const input = el("input");
        input.type = "checkbox";
        input.checked = true;
        input.addEventListener("change", () => {
          picks.set(x.code, input.checked);
          ok.disabled = ![...picks.values()].some(Boolean);
        });
        box.append(el("label", "check", input, x.name));
      }
      d.body.append(
        el("p", "", text(c, "bundleBody")),
        el("p", "muted", c.base.origin + c.base.pathname),
        box,
        error,
        androidBundleInvitation(c, token),
      );
      d.actions.append(button(text(c, "cancel"), d.close, "button subtle"), ok);
    },
    (e: unknown) => {
      status.remove();
      finish(el("p", "error", errorText(c.prefs.language, e)));
    },
  );
}
function androidBundleInvitation(
  c: Controller,
  token: string,
): HTMLAnchorElement {
  const native = el("a", "button subtle", text(c, "openAndroid"));
  native.href = makeAndroidBundleLink(
    safeHttp(c.info?.api_url ?? null) ?? c.base,
    token,
  );
  return native;
}
function androidInvitation(c: Controller, code: string): HTMLAnchorElement {
  const native = el("a", "button subtle", text(c, "openAndroid"));
  native.href = makeAndroidLink(
    safeHttp(c.info?.api_url ?? null) ?? c.base,
    code,
  );
  return native;
}
export function itemDialog(c: Controller, images: SessionImages, item?: Item) {
  const generation = c.session;
  const d = dialog(c, text(c, item ? "edit" : "add"));
  const f = el("form");
  const value = field(text(c, "what"), item ? displayText(item) : "", 4000);
  value.input.required = !item?.photo;
  const inputRow = el(
    "div",
    "input-row",
    value.input,
    emojiButton(c, value.input),
  );
  value.wrap.append(inputRow);
  const note = el("textarea", "note-input");
  note.id = "item-note";
  note.rows = 2;
  note.maxLength = 1000;
  note.value = item?.note ?? "";
  const noteHint = el("p", "muted", text(c, "noteSingleOnly"));
  const noteField = el(
    "div",
    "field",
    el("label", "", text(c, "note")),
    note,
    noteHint,
  );
  (noteField.firstChild as HTMLLabelElement).htmlFor = note.id;
  // Notes belong to one item: bulk text (several items) disables the field.
  const bulk = () => !item && !prepared && isBulk(value.input.value);
  const refreshNote = () => {
    note.disabled = bulk();
    noteHint.hidden = !note.disabled;
  };
  const hint = el(
    "p",
    "muted",
    text(c, item?.photo ? "photoEditHint" : "bulk"),
  );
  const suggestions = el("div", "suggestions");
  const photoSuggestions = el("div", "suggestions");
  const photoControls = el("div", "photo-controls");
  const preview = el("img", "upload-preview");
  preview.hidden = true;
  let preparation = 0;
  let prepared: { full: Blob; thumb: Blob } | null = null,
    previewURL: string | null = null,
    preparing = false;
  // Photos, the library and moving need the server; text changes do not.
  const online = !c.offline && navigator.onLine;
  const remember = el("input");
  remember.type = "checkbox";
  remember.disabled = !online;
  remember.checked =
    !!item?.photo && !!c.data?.photos.some((p) => p.id === item.photo?.id);
  const rememberLabel = el(
    "label",
    "check-label",
    remember,
    text(c, "remember"),
  );
  rememberLabel.hidden = !item?.photo;
  const error = el("p", "error");
  error.setAttribute("role", "alert");
  const save = el("button", "button primary", text(c, item ? "save" : "add"));
  save.type = "submit";
  const destination = item ? el("select") : null;
  const destinationField = el("div", "field");
  if (destination) {
    destination.id = "item-destination";
    const label = el("label", "", text(c, "destinationList"));
    label.htmlFor = destination.id;
    for (const membership of c.prefs.memberships) {
      const option = el("option", "", membership.name);
      option.value = membership.code;
      destination.append(option);
    }
    destination.value = c.prefs.activeCode ?? "";
    destination.disabled = !online || item!.id < 0;
    if (!online) destination.title = text(c, "offline_unavailable");
    destination.addEventListener("change", () => {
      save.textContent = text(
        c,
        destination.value === c.prefs.activeCode ? "save" : "transfer",
      );
    });
    destinationField.append(label, destination);
  }
  const refreshSuggestions = () => {
    suggestions.replaceChildren();
    photoSuggestions.replaceChildren();
    if (item || prepared) return;
    for (const word of suggestWords(value.input.value, c.words))
      suggestions.append(
        button(
          word.emoji + " " + word.word,
          () => {
            const textInput = value.input.value;
            const index = Math.max(
              textInput.lastIndexOf(","),
              textInput.lastIndexOf(";"),
              textInput.lastIndexOf("\n"),
            );
            value.input.value =
              textInput.slice(0, index + 1) +
              (index >= 0 ? " " : "") +
              word.word;
            f.requestSubmit();
          },
          "chip",
        ),
      );
    const query = fold(value.input.value.trim());
    for (const p of (online ? (c.data?.photos ?? []) : [])
      .filter((p) => query.length >= 2 && fold(p.label).includes(query))
      .slice(0, 8))
      photoSuggestions.append(
        button(
          "📷 " + p.label,
          async () => {
            if (await c.reuse(p)) d.close();
          },
          "chip",
        ),
      );
  };
  value.input.addEventListener("input", refreshSuggestions);
  value.input.addEventListener("input", refreshNote);
  if (!item) {
    for (const camera of [false, true]) {
      const file = el("input");
      file.type = "file";
      file.accept = "image/*";
      file.hidden = true;
      if (camera) file.setAttribute("capture", "environment");
      const choose = button(
        text(c, camera ? "camera" : "gallery"),
        () => file.click(),
        "button subtle",
      );
      choose.disabled = !online;
      if (!online) choose.title = text(c, "offline_unavailable");
      file.addEventListener("change", async () => {
        if (!file.files?.[0]) return;
        const selection = ++preparation;
        preparing = true;
        save.disabled = true;
        error.textContent = "";
        try {
          const result = await preparePhoto(file.files[0]);
          if (
            !d.node.isConnected ||
            generation !== c.session ||
            selection !== preparation
          )
            return;
          prepared = result;
          if (previewURL) URL.revokeObjectURL(previewURL);
          previewURL = URL.createObjectURL(result.full);
          preview.src = previewURL;
          preview.hidden = false;
          rememberLabel.hidden = false;
          value.input.required = false;
          refreshSuggestions();
          refreshNote();
        } catch (e) {
          if (selection === preparation)
            error.textContent = errorText(c.prefs.language, e);
        } finally {
          if (selection === preparation) {
            preparing = false;
            save.disabled = false;
          }
        }
      });
      photoControls.append(file, choose);
    }
  }
  f.append(
    value.wrap,
    noteField,
    hint,
    suggestions,
    photoSuggestions,
    photoControls,
    preview,
    rememberLabel,
    destinationField,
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
    if (preparing || generation !== c.session) return;
    const remembered =
      !!item?.photo && !!c.data?.photos.some((p) => p.id === item.photo?.id);
    if (
      (!navigator.onLine || c.offline) &&
      (prepared ||
        (destination && destination.value !== c.prefs.activeCode) ||
        (item?.photo && remember.checked !== remembered))
    ) {
      error.textContent = text(c, "onlineNeeded");
      return;
    }
    if (
      (prepared || item?.photo) &&
      remember.checked &&
      !value.input.value.trim()
    ) {
      error.textContent = text(c, "rememberHint");
      return;
    }
    save.disabled = true;
    let success = false;
    const sentNote = bulk() ? undefined : note.value;
    try {
      if (item && destination && destination.value !== c.prefs.activeCode)
        success = await c.transfer(
          item,
          value.input.value,
          destination.value,
          item.photo ? remember.checked : undefined,
          sentNote,
        );
      else if (item)
        success = await c.edit(
          item,
          value.input.value,
          item.photo ? remember.checked : undefined,
          sentNote,
        );
      else if (prepared) {
        const image = prepared;
        success = await c.perform(async (api, signal) => {
          const r = await api.upload(
            image.full,
            {
              text: value.input.value,
              author: c.prefs.author,
              persist: remember.checked,
              note: sentNote?.trim() || undefined,
            },
            signal,
          );
          const photo = r.created[0]?.photo;
          if (photo) {
            try {
              await api.thumbnail(photo.id, image.thumb, signal);
            } catch {
              if (!signal.aborted)
                setTimeout(() => {
                  if (c.session === generation) {
                    c.message = "thumbnail_failed";
                    c.emit();
                  }
                }, 0);
            }
          }
          return r;
        }, "added");
      } else success = await c.add(value.input.value, sentNote);
      if (success) d.close();
      else error.textContent = errorText(c.prefs.language, c.error);
    } finally {
      save.disabled = false;
    }
  });
  d.node.addEventListener(
    "close",
    () => {
      if (previewURL) URL.revokeObjectURL(previewURL);
    },
    { once: true },
  );
  value.input.focus();
  refreshSuggestions();
  refreshNote();
  return d;
}
