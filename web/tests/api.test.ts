import { it, expect, vi } from "vitest";
import { ApiClient, ApiError, retryDelay } from "../src/api";
it("sends secrets only in header and supports path prefix", async () => {
  const fetcher = vi
    .fn()
    .mockResolvedValue(
      new Response(
        JSON.stringify({ name: "X", items: [], photos: [], revision: 1 }),
      ),
    );
  const api = new ApiClient(new URL("https://x/a/"), "secret", fetcher);
  await api.list();
  expect(fetcher.mock.calls[0][0].href).toBe("https://x/a/list");
  expect(
    new Headers(fetcher.mock.calls[0][1].headers).get("X-Wocheneinkauf-List"),
  ).toBe("secret");
});
it("distinguishes API details and retry intervals", async () => {
  const api = new ApiClient(
    new URL("https://x/"),
    null,
    vi
      .fn()
      .mockResolvedValue(
        new Response('{"detail":"photo not found"}', { status: 404 }),
      ),
  );
  await expect(api.list()).rejects.toMatchObject({
    status: 404,
    detail: "photo not found",
  });
  expect(retryDelay("12")).toBe(12000);
  expect(
    retryDelay(new Date(Date.now() + 10000).toUTCString()),
  ).toBeGreaterThan(8000);
});
it("rejects cross-origin and non-JSON redirects", async () => {
  const response = new Response("<html>proxy</html>");
  const api = new ApiClient(
    new URL("https://x/"),
    null,
    vi.fn().mockResolvedValue(response),
  );
  await expect(api.info()).rejects.toMatchObject({
    detail: "invalid_response",
  });
});
it("rejects malformed success bodies before they reach the UI", async () => {
  const api = new ApiClient(
    new URL("https://x/"),
    null,
    vi.fn().mockResolvedValue(new Response("{}")),
  );
  await expect(api.list()).rejects.toMatchObject({
    detail: "invalid_response",
  });
});
it("calls fetch without binding the API object as its receiver", async () => {
  const fetcher = function (this: unknown) {
    expect(this).toBeUndefined();
    return Promise.resolve(new Response('{"version":"test"}'));
  } as typeof fetch;
  await new ApiClient(new URL("https://x/"), null, fetcher).info();
});
it("bounds stalled normal, privacy and long-poll requests with cleaned-up deadlines", async () => {
  vi.useFakeTimers();
  const fetcher = vi.fn(
    (_u: unknown, init?: RequestInit) =>
      new Promise<Response>((_resolve, reject) => {
        init!.signal!.addEventListener(
          "abort",
          () => reject(init!.signal!.reason),
          { once: true },
        );
      }),
  );
  const api = new ApiClient(
    new URL("https://x/"),
    null,
    fetcher as typeof fetch,
    { requestMs: 40, eventsMs: 100 },
  );
  const request = api.info();
  const rejected = expect(request).rejects.toMatchObject({
    name: "TimeoutError",
  });
  await vi.advanceTimersByTimeAsync(40);
  await rejected;
  const events = api.events(0);
  const eventFailure = expect(events).rejects.toMatchObject({
    name: "TimeoutError",
  });
  await vi.advanceTimersByTimeAsync(40);
  expect(fetcher.mock.calls[1][1]!.signal!.aborted).toBe(false);
  await vi.advanceTimersByTimeAsync(60);
  await eventFailure;
  const privacy = api.privacy("de");
  const privacyFailure = expect(privacy).rejects.toMatchObject({
    name: "TimeoutError",
  });
  await vi.advanceTimersByTimeAsync(40);
  await privacyFailure;
  expect(vi.getTimerCount()).toBe(0);
  vi.useRealTimers();
});
it("moves and undoes with both codes confined to headers", async () => {
  const seen: { url: string; headers: Headers; body: any }[] = [];
  const item = {
    id: 17,
    text: "Milk",
    emoji: null,
    created_at: 10,
    author: "Alex",
    done: true,
    photo: null,
  };
  const fetcher = (async (url: URL, options: RequestInit) => {
    seen.push({
      url: url.href,
      headers: new Headers(options.headers),
      body: JSON.parse(options.body as string),
    });
    return new Response(
      JSON.stringify({
        operation_id: "operation",
        item,
        revision: 3,
        target_revision: 4,
      }),
    );
  }) as typeof fetch;
  const api = new ApiClient(
    new URL("https://x/prefix/"),
    "source-code",
    fetcher,
  );
  await api.transfer(
    item,
    "target-code",
    "Shirt, blue",
    undefined,
    "abc",
    undefined,
  );
  await api.undoTransfer(17, "target-code", "abc");
  expect(seen.map((x) => x.url)).toEqual([
    "https://x/prefix/items/17/transfer",
    "https://x/prefix/items/17/transfer/undo",
  ]);
  for (const request of seen) {
    expect(request.headers.get("X-Wocheneinkauf-List")).toBe("source-code");
    expect(request.headers.get("X-Wocheneinkauf-Target-List")).toBe(
      "target-code",
    );
    expect(JSON.stringify(request.body)).not.toContain("target-code");
  }
  expect(seen[0].body).toEqual({
    expected: item,
    text: "Shirt, blue",
    operation_id: "abc",
  });
});
it("sends the item base revision and maps item_changed", async () => {
  const fetcher = vi
    .fn()
    .mockResolvedValueOnce(new Response('{"id":5,"text":"a","rev":8}'))
    .mockResolvedValueOnce(new Response('{"ok":true}'))
    .mockResolvedValueOnce(
      new Response('{"detail":"item_changed"}', { status: 409 }),
    );
  const api = new ApiClient(new URL("https://x/"), "c", fetcher);
  expect((await api.patchItem(5, { done: true }, undefined, 7)).rev).toBe(8);
  await api.removeItem(5, undefined, 3);
  await expect(api.patchItem(5, { done: true })).rejects.toMatchObject({
    status: 409,
    detail: "item_changed",
  });
  expect(fetcher.mock.calls[0][0].href).toBe("https://x/items/5?base=7");
  expect(fetcher.mock.calls[1][0].href).toBe("https://x/items/5?base=3");
  expect(fetcher.mock.calls[2][0].href).toBe("https://x/items/5");
});
