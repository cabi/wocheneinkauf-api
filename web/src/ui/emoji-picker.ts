import type { Controller } from "../controller";
import type { EmojiEntry } from "../model";
import { searchEmoji, recentEmoji } from "../suggestions";
import { el, button, dialog, field, text } from "./dom";
let catalog: EmojiEntry[] | null = null;
export function emojiButton(c: Controller, input: HTMLInputElement) {
  const b = button(
    "☺",
    async () => {
      const start = input.selectionStart ?? input.value.length,
        end = input.selectionEnd ?? start;
      const d = dialog(c, text(c, "emoji"));
      const search = field(text(c, "searchEmoji"));
      const group = el("select");
      group.setAttribute("aria-label", text(c, "emoji"));
      for (const key of [
        "recent",
        "food",
        "smileys",
        "people",
        "nature",
        "travel",
        "activities",
        "objects",
        "symbols",
        "flags",
      ] as const) {
        const o = el("option", "", text(c, key));
        o.value = key;
        group.append(o);
      }
      group.value = "food";
      const grid = el("div", "emoji-grid");
      d.body.append(search.wrap, group, grid);
      if (!catalog) {
        try {
          const r = await fetch(new URL("emoji/emoji.json", c.base), {
            mode: "same-origin",
            credentials: "omit",
          });
          if (!r.ok) throw Error();
          const data = await r.json();
          catalog = data.emojis.map((e: any) => ({
            emoji: e.e,
            group: e.g,
            en: e.en,
            de: e.de,
            keywords: e.k,
          }));
        } catch {
          grid.textContent = text(c, "unreachable");
          return;
        }
      }
      const draw = () => {
        grid.replaceChildren();
        let entries = search.input.value
          ? searchEmoji(search.input.value, c.prefs.language, catalog!)
          : catalog!;
        if (!search.input.value)
          entries =
            group.value === "recent"
              ? (c.prefs.recentEmojis
                  .map((e) => catalog!.find((x) => x.emoji === e))
                  .filter(Boolean) as EmojiEntry[])
              : entries.filter((e) => e.group === group.value);
        for (const entry of entries) {
          const pick = button(
            entry.emoji,
            () => {
              input.value =
                input.value.slice(0, start) +
                entry.emoji +
                input.value.slice(end);
              input.dispatchEvent(new Event("input", { bubbles: true }));
              c.prefs = {
                ...c.prefs,
                recentEmojis: recentEmoji(entry.emoji, c.prefs.recentEmojis),
              };
              c.save();
              d.close();
              input.focus();
              input.setSelectionRange(
                start + entry.emoji.length,
                start + entry.emoji.length,
              );
            },
            "emoji-choice",
          );
          pick.title = String(entry[c.prefs.language]);
          pick.setAttribute("aria-label", pick.title);
          grid.append(pick);
        }
        if (!entries.length) grid.append(el("p", "", text(c, "noEmoji")));
      };
      search.input.addEventListener("input", draw);
      group.addEventListener("change", draw);
      draw();
      search.input.focus();
    },
    "icon",
  );
  b.setAttribute("aria-label", text(c, "emoji"));
  return b;
}
