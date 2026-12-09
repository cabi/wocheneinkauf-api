import type { Controller } from "../controller";
import { SessionImages } from "../image-cache";
import { el, button, text, confirmation, formDialog } from "./dom";
import { errorText, type Key } from "../i18n";
import { createList, joinList, settings, itemDialog } from "./dialogs";
import { share } from "./sharing";
import { privacy } from "./privacy";
import { library } from "./library";
import { listView } from "./list";
export function mountApp(root: HTMLElement, c: Controller) {
  let images = new SessionImages(c.client),
    generation = c.session,
    dragging = false,
    privacyShown = false;
  let update: (() => void) | null = null;
  function draw() {
    if (dragging) return;
    if (generation !== c.session) {
      images.dispose();
      images = new SessionImages(c.client);
      generation = c.session;
    }
    document.documentElement.lang = c.prefs.language;
    // Read by style.css; "system" leaves it to prefers-color-scheme.
    document.documentElement.dataset.theme = c.prefs.theme;
    // Item changes work offline; these need the server.
    const online = !c.offline && navigator.onLine;
    const needsServer = (b: HTMLButtonElement) => {
      b.disabled = !online;
      if (!online) b.title = text(c, "offline_unavailable");
      return b;
    };
    const logo = el("img", "logo");
    logo.src = new URL("logo.svg", c.base).href;
    logo.alt = "";
    const brand = el("a", "brand", logo, el("span", "", "Wocheneinkauf"));
    brand.href = c.base.href;
    brand.addEventListener("click", (e) => e.preventDefault());
    const header = el("header", "app-header", brand);
    const shell = el("div", "app-shell", header);
    const toolbar = el("nav", "toolbar");
    toolbar.setAttribute("aria-label", text(c, "more"));
    if (c.prefs.memberships.length) {
      const select = el("select", "list-select");
      select.setAttribute("aria-label", text(c, "selectList"));
      for (const m of c.prefs.memberships) {
        const o = el(
          "option",
          "",
          m.name +
            (c.pendingCodes.has(m.code) ? " – " + text(c, "offline_icon") : ""),
        );
        o.value = m.code;
        select.append(o);
      }
      select.value = c.prefs.activeCode ?? "";
      select.addEventListener("change", () => void c.activate(select.value));
      toolbar.append(
        select,
        needsServer(button("+", () => createList(c), "icon")),
      );
      toolbar.lastElementChild!.setAttribute("aria-label", text(c, "new"));
      toolbar.append(
        needsServer(
          button(text(c, "join"), () => joinList(c), "button subtle"),
        ),
      );
    }
    toolbar.append(
      button(text(c, "settings"), () => settings(c), "button subtle"),
    );
    header.append(toolbar);
    if (c.storageFailed)
      shell.append(el("p", "banner warning", text(c, "storageFailed")));
    if (!navigator.onLine)
      shell.append(el("p", "banner warning", text(c, "offline")));
    if (c.error || c.cachedAt !== null) {
      const message =
        c.cachedAt === 0
          ? text(c, "offline_banner_empty")
          : c.cachedAt !== null
            ? text(c, "offline_banner").replace(
                "{time}",
                new Intl.DateTimeFormat(c.prefs.language, {
                  dateStyle: "short",
                  timeStyle: "short",
                }).format(c.cachedAt),
              )
            : errorText(c.prefs.language, c.error);
      const error = el(
        "div",
        "banner error",
        el(
          "span",
          "",
          message,
          c.pendingCount
            ? el(
                "small",
                "banner-detail",
                text(c, "offline_pending").replace(
                  "{count}",
                  String(c.pendingCount),
                ),
              )
            : null,
        ),
        button(text(c, "retry"), () => c.retry(), "button subtle"),
      );
      error.setAttribute("role", "alert");
      shell.append(error);
    }
    if (update)
      shell.append(
        el(
          "div",
          "banner",
          text(c, "update"),
          button(
            text(c, "updateNow"),
            () => {
              if (document.querySelector("dialog[open]")) {
                window.alert(text(c, "updateDraft"));
                return;
              }
              update!();
            },
            "button subtle",
          ),
        ),
      );
    if (!c.prefs.author) {
      shell.append(
        el(
          "main",
          "welcome",
          el("h1", "", "Wocheneinkauf"),
          el("p", "", text(c, "welcome")),
          button(
            text(c, "continue"),
            () => settings(c, true),
            "button primary",
          ),
        ),
      );
    } else if (!c.prefs.activeCode) {
      shell.append(
        el(
          "main",
          "welcome",
          el("h1", "", text(c, "welcome")),
          el("p", "muted", text(c, "noLists")),
          button(text(c, "newList"), () => createList(c), "button primary"),
          button(text(c, "join"), () => joinList(c), "button subtle"),
        ),
      );
    } else {
      const heading = el(
        "div",
        "list-heading",
        el(
          "h1",
          "",
          c.data?.name ??
            c.prefs.memberships.find((x) => x.code === c.prefs.activeCode)
              ?.name ??
            "Wocheneinkauf",
        ),
      );
      const actions = el("div", "row wrap");
      for (const [key, fn] of [
        ["share", () => share(c)],
        ["library", () => library(c, images)],
        ["refresh", () => c.retry()],
      ] as [Key, () => unknown][]) {
        const b = button(text(c, key), fn, "button subtle");
        actions.append(key === "refresh" ? b : needsServer(b));
      }
      const more = el("details", "more-menu");
      const summary = el("summary", "button subtle", "⋯");
      summary.setAttribute("aria-label", text(c, "more"));
      more.append(summary);
      const menu = el("div", "menu-panel");
      const choices: [Key, () => unknown][] = [
        ["code", () => share(c, "code")],
        [
          "rename",
          () =>
            formDialog(
              c,
              text(c, "rename"),
              text(c, "listName"),
              c.data?.name ?? "",
              (name) => c.rename(name),
              60,
            ),
        ],
        [
          "leave",
          () =>
            confirmation(
              c,
              text(c, "leave"),
              text(c, "leaveBody") +
                (c.pendingCount
                  ? " " +
                    text(c, "leave_pending").replace(
                      "{count}",
                      String(c.pendingCount),
                    )
                  : ""),
              () => c.leave(),
            ),
        ],
        ["privacy", () => privacy(c)],
      ];
      for (const [key, fn] of choices) {
        const b = button(
          text(c, key),
          () => {
            more.open = false;
            fn();
          },
          "button subtle",
        );
        menu.append(key === "rename" ? needsServer(b) : b);
      }
      more.append(menu);
      actions.append(more);
      heading.append(actions);
      shell.append(
        heading,
        listView(c, images, (active) => {
          dragging = active;
        }),
      );
      const add = button(
        "+ " + text(c, "add"),
        () => itemDialog(c, images),
        "button primary add-fab",
      );
      add.setAttribute("aria-label", text(c, "add"));
      add.disabled = !c.data;
      shell.append(add);
    }
    const footer = el("footer", "app-footer");
    const download = el("a", "", text(c, "download"));
    download.href = "https://gitlab.com/wocheneinkauf/android-app/-/releases";
    footer.append(download);
    if (c.info?.privacy)
      footer.append(
        button(text(c, "privacy"), () => privacy(c), "text-button"),
      );
    const source = el("a", "", text(c, "source"));
    // Local change: this web client is a modified version, so its users are
    // offered the source code of this repository, as the AGPL requires.
    source.href = "https://github.com/cabi/wocheneinkauf-api";
    footer.append(source);
    shell.append(footer);
    if (c.message) {
      const toast = el(
        "div",
        "toast",
        el(
          "span",
          "",
          c.message === "transferred"
            ? text(c, "transferred").replace("{list}", c.messageTarget)
            : c.message === "offline_discarded"
              ? text(c, "offline_discarded").replace(
                  "{count}",
                  String(c.messageCount),
                )
              : text(c, c.message as Key),
        ),
      );
      toast.setAttribute("role", "status");
      if (c.undo)
        toast.append(
          button(text(c, "undo"), () => c.undo?.(), "button subtle"),
        );
      toast.append(
        button(
          "×",
          () => {
            c.message = "";
            c.undo = null;
            c.emit();
          },
          "icon",
        ),
      );
      shell.append(toast);
    }
    root.replaceChildren(shell);
    if (
      c.needsPrivacy &&
      !privacyShown &&
      c.prefs.author &&
      !document.querySelector("dialog[open]")
    ) {
      privacyShown = true;
      privacy(c, true);
    }
  }
  const unsub = c.subscribe(draw);
  let handledHash = "";
  const initial = () => {
    if (!c.prefs.author) settings(c, true, handleHash);
    else handleHash();
  };
  function handleHash() {
    if (
      !c.prefs.author ||
      c.needsPrivacy ||
      document.querySelector("dialog[open]")
    )
      return;
    if (location.hash && location.hash !== handledHash) {
      handledHash = location.hash;
      joinList(c, location.href);
    }
    if (!location.hash) handledHash = "";
  }
  const afterClose = (event: Event) => {
    if ((event.target as HTMLElement).dataset.requiredPrivacy)
      privacyShown = false;
    queueMicrotask(() => {
      draw();
      handleHash();
    });
  };
  document.addEventListener("close", afterClose, true);
  const online = () => {
    draw();
    void c.retry();
  };
  const offline = () => draw();
  const hash = () => handleHash();
  window.addEventListener("online", online);
  window.addEventListener("offline", offline);
  window.addEventListener("hashchange", hash);
  let startY: number | null = null;
  root.addEventListener(
    "touchstart",
    (e) => {
      startY =
        window.scrollY === 0 && !document.querySelector("dialog[open]")
          ? (e.touches[0]?.clientY ?? null)
          : null;
    },
    { passive: true },
  );
  root.addEventListener(
    "touchend",
    (e) => {
      if (startY !== null && (e.changedTouches[0]?.clientY ?? 0) - startY > 100)
        void c.retry();
      startY = null;
    },
    { passive: true },
  );
  draw();
  void c.initialize().then(initial);
  return {
    setUpdate(fn: () => void) {
      update = fn;
      draw();
    },
    dispose() {
      unsub();
      document.removeEventListener("close", afterClose, true);
      images.dispose();
      window.removeEventListener("online", online);
      window.removeEventListener("offline", offline);
      window.removeEventListener("hashchange", hash);
    },
  };
}
