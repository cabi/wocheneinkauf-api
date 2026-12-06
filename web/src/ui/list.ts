import type { Controller } from "../controller";
import type { Item } from "../model";
import type { SessionImages } from "../image-cache";
import { el, button, text, confirmation, dialog } from "./dom";
import { itemLink, listText, noteLine } from "../item-links";
import { itemDialog } from "./dialogs";
import { viewer } from "./viewer";
/** Material symbol "cloud_off" (static markup, no user data). */
export const CLOUD_OFF_SVG =
  '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path fill="currentColor" d="M19.35 10.04C18.67 6.59 15.64 4 12 4c-1.48 0-2.85.43-4.01 1.17l1.46 1.46C10.21 6.23 11.08 6 12 6c3.04 0 5.5 2.46 5.5 5.5v.5H19c1.66 0 3 1.34 3 3 0 1.13-.64 2.11-1.56 2.62l1.45 1.45C23.16 18.16 24 16.68 24 15c0-2.64-2.05-4.78-4.65-4.96zM3 5.27l2.75 2.74C2.56 8.15 0 10.77 0 14c0 3.31 2.69 6 6 6h11.73l2 2L21 20.73 4.27 4 3 5.27zM7.73 10l8 8H6c-2.21 0-4-1.79-4-4s1.79-4 4-4h1.73z"/></svg>';
function offlineDialog(c: Controller) {
  const d = dialog(c, text(c, "offline_title"));
  d.body.append(el("p", "", text(c, "offline_explanation")));
  d.actions.append(button(text(c, "close"), d.close, "button primary"));
}
export function listView(
  c: Controller,
  images: SessionImages,
  onDrag: (active: boolean) => void,
): HTMLElement {
  const main = el("main", "list-content");
  const data = c.data;
  if (!data) {
    main.append(el("p", "muted", text(c, "loading")));
    return main;
  }
  const open = data.items.filter((i) => !i.done),
    done = data.items.filter((i) => i.done);
  const openList = el("div", "items");
  openList.setAttribute("role", "list");
  function row(item: Item) {
    const shown = listText(item.text);
    const link = itemLink(item.text, item.note);
    const note = noteLine(item.note);
    const unsynced = c.isUnsynced(item);
    const card = el(
      "article",
      "item" + (item.done ? " completed" : "") + (unsynced ? " unsynced" : ""),
    );
    card.dataset.id = String(item.id);
    card.setAttribute("role", "listitem");
    const check = el("input", "item-check");
    check.type = "checkbox";
    check.checked = item.done;
    check.setAttribute("aria-label", shown || text(c, "photo"));
    check.addEventListener("change", () => void c.toggle(item));
    const label = el(
      "div",
      "item-label",
      el("strong", "item-text", shown || text(c, "photo")),
      note ? el("span", "item-note", note) : null,
    );
    if (item.photo) {
      const photo = item.photo;
      const img = el("img", "item-photo");
      img.alt = shown || text(c, "photo");
      void images.get(photo.name, "thumb", c.signal).then(
        (url) => {
          if (img.isConnected) img.src = url;
        },
        () => {
          img.alt = text(c, "photo_missing");
        },
      );
      const view = button(
        "",
        () => viewer(c, images, photo.name),
        "image-button",
      );
      view.setAttribute("aria-label", text(c, "photo") + " " + shown);
      view.append(img);
      card.append(view);
    } else card.append(el("span", "item-emoji", item.emoji || "•"));
    card.append(check, label);
    const edit = button("✎", () => itemDialog(c, images, item), "icon");
    edit.setAttribute("aria-label", text(c, "edit") + " " + shown);
    const remove = button("×", () => c.remove(item), "icon");
    remove.setAttribute("aria-label", text(c, "remove") + " " + shown);
    let open: HTMLAnchorElement | null = null;
    if (link) {
      open = el("a", "icon open-link", "↗");
      open.href = link;
      open.target = "_blank";
      open.rel = "noopener noreferrer";
      open.setAttribute("aria-label", text(c, "openLink") + " " + shown);
      open.title = link;
    }
    let offline: HTMLButtonElement | null = null;
    if (unsynced) {
      offline = button("", () => offlineDialog(c), "icon offline-mark");
      offline.innerHTML = CLOUD_OFF_SVG;
      offline.setAttribute("aria-label", text(c, "offline_icon"));
      offline.title = text(c, "offline_icon");
    }
    // Link first: edit, remove and handle stay in the same columns on every card.
    const actions = el("div", "item-actions", offline, open, edit, remove);
    // Items added offline get their place from the server once synced.
    if (!item.done && item.id > 0) {
      const handle = button("≡", () => {}, "icon drag-handle");
      handle.setAttribute("aria-label", text(c, "reorder") + " " + shown);
      let dragging = false;
      handle.addEventListener("pointerdown", (e) => {
        dragging = true;
        openList.setPointerCapture(e.pointerId);
        card.classList.add("dragging");
        onDrag(true);
        e.preventDefault();
      });
      openList.addEventListener("pointermove", (e) => {
        if (!dragging) return;
        const target = document
          .elementFromPoint(e.clientX, e.clientY)
          ?.closest<HTMLElement>(".items > .item");
        if (target && target !== card && target.parentNode === openList) {
          const bounds = target.getBoundingClientRect();
          openList.insertBefore(
            card,
            e.clientY > bounds.top + bounds.height / 2
              ? target.nextSibling
              : target,
          );
        }
      });
      const drop = () => {
        if (!dragging) return;
        dragging = false;
        card.classList.remove("dragging");
        const ids = [...openList.children].map((n) =>
          Number((n as HTMLElement).dataset.id),
        );
        const position = ids.indexOf(item.id);
        onDrag(false);
        void c.move(item.id, position > 0 ? ids[position - 1] : null);
      };
      openList.addEventListener("pointerup", drop);
      openList.addEventListener("pointercancel", () => {
        if (!dragging) return;
        dragging = false;
        onDrag(false);
        c.emit();
      });
      actions.append(handle);
    }
    card.append(actions);
    // Last line across the whole card: the link (cut off at the end) and the
    // author on the right, whose edge stays the same with and without link
    // button or drag handle.
    if (link || item.author)
      card.append(
        el(
          "div",
          "item-footer",
          el("small", "muted item-link", link ?? ""),
          item.author
            ? el(
                "small",
                "muted item-author",
                text(c, "author") + " " + item.author,
              )
            : null,
        ),
      );
    return card;
  }
  for (const item of open) openList.append(row(item));
  if (!open.length)
    main.append(
      el(
        "section",
        "empty",
        el("span", "empty-icon", "✓"),
        el("h2", "", text(c, "empty")),
        el("p", "muted", text(c, "emptyBody")),
      ),
    );
  main.append(openList);
  if (done.length) {
    const section = el(
      "section",
      "done-section",
      el(
        "div",
        "section-heading",
        el("h2", "", text(c, "done") + " (" + done.length + ")"),
        button(
          text(c, "clearDone"),
          () =>
            confirmation(c, text(c, "clearDone"), text(c, "clearConfirm"), () =>
              c.clearDone(),
            ),
          "button subtle",
        ),
      ),
    );
    const items = el("div", "items");
    for (const item of done) items.append(row(item));
    section.append(items);
    main.append(section);
  }
  main.append(el("p", "muted gesture-hint", text(c, "hint")));
  return main;
}
