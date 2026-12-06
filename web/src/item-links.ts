// Links in item texts and notes, same rules as the server (app/links.py)
// and the Android app (ItemLinks.kt). Text and note keep every URL. The
// item's link is the note's first http(s) URL, else the text's (a card has
// room for one link), opened by a button and shown in its own line. Cards
// show text and note without URLs (a text of links only shows the first
// link's host; a note of links only shows nothing); the edit dialog shows
// everything. A link ends at whitespace; trailing .,;:!? and an
// unbalanced closing bracket are not part of it.
const URL_RE = /\bhttps?:\/\/[^\s<>"'/?#.][^\s<>"']*/giu;
const TRAILING = ".,;:!?";
const PAIRS: Record<string, string> = { ")": "(", "]": "[", "}": "{" };

function count(s: string, ch: string): number {
  return s.split(ch).length - 1;
}

function trim(url: string): string {
  while (url) {
    const last = url[url.length - 1];
    const open = PAIRS[last];
    if (TRAILING.includes(last)) url = url.slice(0, -1);
    else if (open && count(url, last) > count(url, open))
      url = url.slice(0, -1);
    else break;
  }
  return url;
}

/** [start, end) of every link in the text, in order. */
export function linkSpans(text: string): [number, number][] {
  const spans: [number, number][] = [];
  for (const m of text.matchAll(URL_RE)) {
    const url = trim(m[0]);
    if (url.split("://", 2)[1]) spans.push([m.index, m.index + url.length]);
  }
  return spans;
}

export function firstLink(text: string): string | null {
  const span = linkSpans(text)[0];
  return span ? text.slice(span[0], span[1]) : null;
}

/** Host in lower case without userinfo, port and a leading "www.". */
export function linkHost(link: string): string {
  let authority = link.slice(link.indexOf("://") + 3).split(/[/?#]/, 1)[0];
  authority = authority.slice(authority.lastIndexOf("@") + 1);
  const name = authority.startsWith("[")
    ? authority.slice(1).split("]", 1)[0]
    : authority.split(":", 1)[0];
  return name.toLowerCase().replace(/^www\./, "") || link;
}

/** True when the text gives several items: , ; or a line break outside links. */
export function isBulk(text: string): boolean {
  const parts = [""];
  let pos = 0;
  for (const [start, end] of [
    ...linkSpans(text),
    [text.length, text.length] as [number, number],
  ]) {
    for (const ch of text.slice(pos, start)) {
      if (ch === "," || ch === ";" || ch === "\n") parts.push("");
      else parts[parts.length - 1] += ch;
    }
    parts[parts.length - 1] += text.slice(start, end);
    pos = end;
  }
  return parts.filter((p) => p.trim()).length > 1;
}

function strip(text: string): string {
  let out = "",
    pos = 0;
  for (const [start, end] of linkSpans(text)) {
    out += text.slice(pos, start) + " ";
    pos = end;
  }
  out += text.slice(pos);
  return out.replace(/\s+/gu, " ").trim();
}

/** The item's link: the note's first link, else the text's. */
export function itemLink(text: string, note?: string | null): string | null {
  return (note ? firstLink(note) : null) ?? firstLink(text);
}

/** Note line of a card: the first line with something left after removing links. */
export function noteLine(note?: string | null): string | null {
  for (const line of (note ?? "").split("\n")) {
    const shown = strip(line);
    if (shown) return shown;
  }
  return null;
}

/** What lists show: the text without links, else the first link's host. */
export function listText(text: string): string {
  const spans = linkSpans(text);
  if (!spans.length) return text;
  return strip(text) || linkHost(text.slice(spans[0][0], spans[0][1]));
}
