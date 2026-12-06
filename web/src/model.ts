export interface PhotoRef {
  id: number;
  name: string;
  thumb: boolean;
}
export interface Item {
  id: number;
  text: string;
  emoji: string | null;
  created_at: number;
  author: string | null;
  done: boolean;
  photo: PhotoRef | null;
  /** First http(s) URL in the text (servers before links send none). */
  link?: string | null;
  /** Plain multi-line note; servers before notes send none. */
  note?: string | null;
  /** Revision of the last content change; servers before offline send none. */
  rev?: number;
}
export interface LibraryPhoto extends PhotoRef {
  label: string;
  created_at: number;
}
export interface ListData {
  name: string;
  items: Item[];
  photos: LibraryPhoto[];
  revision: number;
}
export interface Info {
  version: string;
  api_url: string | null;
  share_url: string | null;
  privacy: { hash: string } | null;
  words_hash: string;
}
export interface Word {
  word: string;
  emoji: string;
}
export interface Membership {
  code: string;
  name: string;
}
export type Language = "de" | "en";
/** "system" follows the browser's prefers-color-scheme. */
export type Theme = "system" | "light" | "dark";
export interface Preferences {
  version: 1;
  author: string;
  language: Language;
  theme: Theme;
  memberships: Membership[];
  activeCode: string | null;
  recentEmojis: string[];
  privacyHash: string | null;
}
export interface AddResult {
  created: Item[];
  skipped: number;
  revision: number;
  photo_limit_reached?: boolean;
}
export interface EmojiEntry {
  emoji: string;
  group: string;
  [key: string]: unknown;
}
export function displayText(item: Item): string {
  return [item.emoji, item.text].filter(Boolean).join(" ");
}
export interface BundleList {
  code: string;
  name: string;
}
