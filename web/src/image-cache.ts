import type { ApiClient } from "./api";
export class SessionImages {
  private urls = new Map<string, Promise<string>>();
  private disposed = false;
  private abort = new AbortController();
  constructor(private api: ApiClient) {}
  get(
    name: string,
    size: "thumb" | "full",
    signal?: AbortSignal,
  ): Promise<string> {
    const key = name + ":" + size;
    const existing = this.urls.get(key);
    if (existing) return existing;
    const promise = this.api
      .image(name, size, this.abort.signal)
      .then((blob) => {
        if (this.disposed || signal?.aborted)
          throw new DOMException("Aborted", "AbortError");
        return URL.createObjectURL(blob);
      })
      .catch((e) => {
        if (this.urls.get(key) === promise) this.urls.delete(key);
        throw e;
      });
    this.urls.set(key, promise);
    return promise;
  }
  release(name: string, size: "thumb" | "full") {
    const key = name + ":" + size;
    const pending = this.urls.get(key);
    if (!pending) return;
    this.urls.delete(key);
    void pending.then(
      (url) => URL.revokeObjectURL(url),
      () => {},
    );
  }
  dispose() {
    this.disposed = true;
    this.abort.abort();
    for (const p of this.urls.values())
      void p.then(
        (url) => URL.revokeObjectURL(url),
        () => {},
      );
    this.urls.clear();
  }
}
