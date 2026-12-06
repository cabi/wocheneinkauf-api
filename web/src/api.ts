import type {
  AddResult,
  Info,
  Item,
  ListData,
  Word,
  LibraryPhoto,
  BundleList,
} from "./model";
import { cleanBase } from "./links";
export class ApiError extends Error {
  constructor(
    public status: number,
    public detail: string,
    public retryAfterMs = 0,
  ) {
    super(detail);
  }
}
export function retryDelay(value: string | null): number {
  if (!value) return 0;
  const seconds = Number(value);
  return (
    Math.max(
      0,
      Number.isFinite(seconds)
        ? seconds * 1000
        : Date.parse(value) - Date.now(),
    ) || 0
  );
}
function defaultTimeouts(): { requestMs: number; eventsMs: number } {
  const supplied =
    typeof document === "undefined"
      ? 25
      : Number(
          document.querySelector<HTMLMetaElement>(
            'meta[name="wocheneinkauf-poll-seconds"]',
          )?.content,
        );
  const pollSeconds = Number.isFinite(supplied) && supplied > 0 ? supplied : 25;
  return {
    requestMs: 40_000,
    eventsMs: Math.max(40_000, pollSeconds * 1000 + 15_000),
  };
}
async function withDeadline<T>(
  parent: AbortSignal | undefined,
  ms: number,
  run: (signal: AbortSignal) => Promise<T>,
): Promise<T> {
  const abort = new AbortController();
  const cancel = () => abort.abort(parent?.reason);
  if (parent?.aborted) cancel();
  else parent?.addEventListener("abort", cancel, { once: true });
  const timer = setTimeout(
    () => abort.abort(new DOMException("Request timed out", "TimeoutError")),
    Math.min(ms, 2_147_483_647),
  );
  try {
    return await run(abort.signal);
  } finally {
    clearTimeout(timer);
    parent?.removeEventListener("abort", cancel);
  }
}
/** items/<id>, with ?base=<rev> for changes based on a known item state. */
function itemPath(id: number, base?: number) {
  return "items/" + id + (base === undefined ? "" : "?base=" + base);
}
export class ApiClient {
  readonly base: URL;
  constructor(
    base: URL,
    readonly code: string | null,
    private fetcher: typeof fetch = fetch,
    private timeouts = defaultTimeouts(),
  ) {
    this.base = cleanBase(base);
  }
  private async request<T>(
    path: string,
    method = "GET",
    body?: unknown,
    signal?: AbortSignal,
    blob = false,
    targetCode?: string,
    bundleToken?: string,
  ): Promise<T> {
    return withDeadline(
      signal,
      path.startsWith("events?")
        ? this.timeouts.eventsMs
        : this.timeouts.requestMs,
      async (signal) => {
        const url = new URL(path, this.base);
        if (
          url.origin !== this.base.origin ||
          !url.pathname.startsWith(this.base.pathname)
        )
          throw new ApiError(0, "invalid_response");
        const headers = new Headers();
        if (this.code) headers.set("X-Wocheneinkauf-List", this.code);
        if (targetCode) headers.set("X-Wocheneinkauf-Target-List", targetCode);
        if (bundleToken) headers.set("X-Wocheneinkauf-Bundle", bundleToken);
        if (body !== undefined)
          headers.set(
            "Content-Type",
            body instanceof Blob ? "image/jpeg" : "application/json",
          );
        const response = await (0, this.fetcher)(url, {
          method,
          headers,
          body:
            body === undefined
              ? undefined
              : body instanceof Blob
                ? body
                : JSON.stringify(body),
          signal,
          mode: "same-origin",
          credentials: "omit",
          redirect: "error",
          cache: "no-store",
        });
        if (!response.ok) {
          let detail = "http_error";
          try {
            const data = await response.json();
            if (typeof data.detail === "string") detail = data.detail;
          } catch {
            /* Proxy error body. */
          }
          throw new ApiError(
            response.status,
            detail,
            retryDelay(response.headers.get("Retry-After")),
          );
        }
        if (blob) return (await response.blob()) as T;
        try {
          return (await response.json()) as T;
        } catch {
          throw new ApiError(response.status, "invalid_response");
        }
      },
    );
  }
  info(signal?: AbortSignal) {
    return this.request<Info>("info", "GET", undefined, signal);
  }
  words(signal?: AbortSignal) {
    return this.request<{ hash: string; words: Word[] }>(
      "words",
      "GET",
      undefined,
      signal,
    );
  }
  async privacy(language: string, signal?: AbortSignal): Promise<string> {
    return withDeadline(signal, this.timeouts.requestMs, async (signal) => {
      const r = await (0, this.fetcher)(
        new URL("privacy?lang=" + language, this.base),
        {
          signal,
          mode: "same-origin",
          credentials: "omit",
          redirect: "error",
          cache: "no-store",
        },
      );
      if (!r.ok) throw new ApiError(r.status, "privacy_unavailable");
      return r.text();
    });
  }
  create(name: string, signal?: AbortSignal) {
    return this.request<{ code: string; name: string }>(
      "lists",
      "POST",
      { name },
      signal,
    );
  }
  async createBundle(codes: string[], signal?: AbortSignal) {
    const data = await this.request<{ token: string }>(
      "bundles",
      "POST",
      { codes },
      signal,
    );
    if (typeof data?.token !== "string")
      throw new ApiError(200, "invalid_response");
    return data;
  }
  async bundle(token: string, signal?: AbortSignal) {
    const data = await this.request<{ lists: BundleList[] }>(
      "bundle",
      "GET",
      undefined,
      signal,
      false,
      undefined,
      token,
    );
    if (!Array.isArray(data?.lists))
      throw new ApiError(200, "invalid_response");
    return data;
  }
  async list(signal?: AbortSignal) {
    const data = await this.request<ListData>("list", "GET", undefined, signal);
    if (
      !data ||
      typeof data.name !== "string" ||
      !Number.isFinite(data.revision) ||
      !Array.isArray(data.items) ||
      !Array.isArray(data.photos)
    )
      throw new ApiError(200, "invalid_response");
    return data;
  }
  rename(name: string, signal?: AbortSignal) {
    return this.request("list", "PATCH", { name }, signal);
  }
  add(
    payload: {
      text?: string;
      author?: string | null;
      photo_id?: number;
      note?: string;
    },
    signal?: AbortSignal,
  ) {
    return this.request<AddResult>("items", "POST", payload, signal);
  }
  patchItem(
    id: number,
    payload: {
      text?: string;
      done?: boolean;
      persist?: boolean;
      note?: string;
    },
    signal?: AbortSignal,
    base?: number,
  ) {
    return this.request<Item>(itemPath(id, base), "PATCH", payload, signal);
  }
  /** base: the item's rev the removal builds on (409 item_changed when it changed). */
  removeItem(id: number, signal?: AbortSignal, base?: number) {
    return this.request(itemPath(id, base), "DELETE", undefined, signal);
  }
  clearDone(signal?: AbortSignal) {
    return this.request<{ removed: number }>(
      "items?done=true",
      "DELETE",
      undefined,
      signal,
    );
  }
  move(id: number, after: number | null, signal?: AbortSignal) {
    return this.request("items/" + id + "/move", "POST", { after }, signal);
  }
  async transfer(
    item: Item,
    targetCode: string,
    text: string,
    persist: boolean | undefined,
    operationId: string,
    signal?: AbortSignal,
    note?: string,
  ) {
    try {
      return await this.request<{ operation_id: string; item: Item }>(
        `items/${item.id}/transfer`,
        "POST",
        {
          operation_id: operationId,
          expected: item,
          text,
          ...(persist === undefined ? {} : { persist }),
          ...(note === undefined ? {} : { note }),
        },
        signal,
        false,
        targetCode,
      );
    } catch (error) {
      if (
        error instanceof ApiError &&
        error.status === 404 &&
        ["Not Found", "http_error"].includes(error.detail)
      )
        throw new ApiError(404, "transfer_unavailable");
      throw error;
    }
  }
  undoTransfer(
    id: number,
    targetCode: string,
    operationId: string,
    signal?: AbortSignal,
  ) {
    return this.request(
      `items/${id}/transfer/undo`,
      "POST",
      { operation_id: operationId },
      signal,
      false,
      targetCode,
    );
  }
  events(since: number, signal?: AbortSignal) {
    return this.request<{ revision: number }>(
      "events?since=" + since,
      "GET",
      undefined,
      signal,
    );
  }
  upload(
    blob: Blob,
    options: { text: string; author: string; persist: boolean; note?: string },
    signal?: AbortSignal,
  ) {
    const q = new URLSearchParams({
      text: options.text,
      author: options.author,
      persist: String(options.persist),
      ...(options.note ? { note: options.note } : {}),
    });
    return this.request<AddResult>("photos?" + q, "POST", blob, signal);
  }
  thumbnail(id: number, blob: Blob, signal?: AbortSignal) {
    return this.request("photos/" + id + "/thumb", "PUT", blob, signal);
  }
  renamePhoto(id: number, label: string, signal?: AbortSignal) {
    return this.request<{ photo: LibraryPhoto }>(
      "photos/" + id,
      "PATCH",
      { label },
      signal,
    );
  }
  forgetPhoto(id: number, signal?: AbortSignal) {
    return this.request("photos/" + id, "DELETE", undefined, signal);
  }
  image(name: string, size: "thumb" | "full", signal?: AbortSignal) {
    return this.request<Blob>(
      "images/" + encodeURIComponent(name) + "?size=" + size,
      "GET",
      undefined,
      signal,
      true,
    );
  }
}
