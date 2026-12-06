import type { Word, EmojiEntry, Language } from "./model";
export const fold = (s: string) =>
  s
    .toLowerCase()
    .normalize("NFD")
    .replace(/[\u0300-\u036f]/g, "")
    .replace(/ß/g, "ss");
export function suggestWords(input: string, words: Word[]): Word[] {
  const tail = input
    .split(/[,;\n]/)
    .at(-1)!
    .trim();
  if (tail.length < 2) return [];
  const tokens = fold(tail).split(/\s+/);
  return words
    .filter((w) =>
      tokens.every((t) =>
        fold(w.word)
          .split(/\s+/)
          .some((p) => p.startsWith(t)),
      ),
    )
    .sort(
      (a, b) =>
        Number(fold(b.word) === fold(tail)) -
        Number(fold(a.word) === fold(tail)),
    )
    .slice(0, 8);
}
export function recentEmoji(emoji: string, recent: string[]): string[] {
  return [emoji, ...recent.filter((e) => e !== emoji)].slice(0, 32);
}
export function searchEmoji(
  query: string,
  language: Language,
  catalog: EmojiEntry[],
): EmojiEntry[] {
  const terms = fold(query).trim().split(/\s+/).filter(Boolean);
  return catalog.filter((e) => {
    const text = fold(JSON.stringify([e[language], e.keywords]));
    return terms.every((t) =>
      text.split(/[^\p{L}\p{N}]+/u).some((k) => k.startsWith(t)),
    );
  });
}
