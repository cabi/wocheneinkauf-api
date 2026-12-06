import type { Controller } from "../controller";
import { el, button, dialog, text } from "./dom";
// Render Markdown structure as text nodes. Raw HTML and executable links stay literal.
export function markdown(source: string): HTMLElement {
  const root = el("div", "markdown");
  for (const line of source.split("\n")) {
    const heading = /^(#{1,4})\s+(.*)/.exec(line);
    if (heading) {
      root.append(el(heading[1].length < 3 ? "h3" : "h4", "", heading[2]));
      continue;
    }
    if (!line.trim()) continue;
    root.append(el("p", "", line.replace(/^[-*]\s+/, "• ")));
  }
  return root;
}
export function privacy(c: Controller, required = false) {
  const d = dialog(c, text(c, "privacy"));
  if (required) {
    d.node.dataset.requiredPrivacy = "true";
    d.node.addEventListener("cancel", (e) => e.preventDefault());
    d.node.querySelector(".close")?.remove();
  }
  async function load() {
    d.body.replaceChildren(el("p", "", text(c, "loading")));
    d.actions.replaceChildren();
    try {
      const source = await c.client.privacy(c.prefs.language, c.signal);
      if (!d.node.isConnected) return;
      d.body.replaceChildren(markdown(source));
      d.actions.append(
        button(
          text(c, "understood"),
          () => {
            c.acknowledgePrivacy();
            d.close();
          },
          "button primary",
        ),
      );
    } catch {
      if (!d.node.isConnected) return;
      d.body.replaceChildren(el("p", "error", text(c, "unreachable")));
      d.actions.append(button(text(c, "retry"), load));
      if (!required) d.actions.append(button(text(c, "close"), d.close));
    }
  }
  void load();
  return d;
}
