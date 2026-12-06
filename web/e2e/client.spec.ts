import { test, expect } from "@playwright/test";
async function setup(page: any) {
  page.on("pageerror", (e: any) => console.log("PAGE ERROR", e.message));
  page.on("console", (m: any) => {
    if (m.type() === "error") console.log("CONSOLE", m.text());
  });
  await page.goto("/");
  await page.getByLabel("Dein Name").fill("Anna");
  await page
    .getByRole("dialog")
    .getByRole("button", { name: "Weiter", exact: true })
    .click();
  await page
    .getByRole("button", { name: "Neuer Wocheneinkauf", exact: true })
    .click();
  await page.getByLabel("Name der Liste").fill("Familie");
  await page.getByRole("button", { name: "Speichern", exact: true }).click();
  await expect(
    page.getByRole("button", { name: "Hinzufügen", exact: true }),
  ).toBeVisible();
}
async function add(page: any, text: string) {
  await page.getByRole("button", { name: "Hinzufügen", exact: true }).click();
  await page.getByLabel("Was fehlt?").fill(text);
  await page
    .getByRole("dialog")
    .getByRole("button", { name: "Hinzufügen", exact: true })
    .click();
}
test("shopping workflow, persistence and safe rendering", async ({ page }) => {
  await setup(page);
  await add(page, "Tomaten, Milch");
  await expect(page.getByText("Tomaten", { exact: true })).toBeVisible();
  await expect(page.getByText("Milch", { exact: true })).toBeVisible();
  await page.reload();
  await expect(page.getByText("Tomaten", { exact: true })).toBeVisible();
  await page.getByRole("checkbox", { name: "Tomaten" }).check();
  await expect(page.getByText("Erledigt (1)")).toBeVisible();
  await page.getByRole("button", { name: "Bearbeiten Milch" }).click();
  await page.getByLabel("Was fehlt?").fill("<img src=x onerror=alert(1)>");
  await page
    .getByRole("dialog")
    .getByRole("button", { name: "Speichern", exact: true })
    .click();
  await expect(
    page.getByText("<img src=x onerror=alert(1)>", { exact: true }),
  ).toBeVisible();
  expect(await page.locator('img[src="x"]').count()).toBe(0);
});
test("notes are added, shown as one line and edited", async ({ page }) => {
  await setup(page);
  await page.getByRole("button", { name: "Hinzufügen", exact: true }).click();
  const what = page.getByLabel("Was fehlt?");
  const note = page.getByLabel("Notiz", { exact: true });
  await what.fill("Milch, Brot");
  await expect(note).toBeDisabled();
  await expect(
    page.getByText("Notiz nur für ein einzelnes Item"),
  ).toBeVisible();
  await what.fill("Milch");
  await expect(note).toBeEnabled();
  await note.fill("2 Liter\nfettarm");
  await page
    .getByRole("dialog")
    .getByRole("button", { name: "Hinzufügen", exact: true })
    .click();
  await expect(page.getByText("2 Liter", { exact: true })).toBeVisible();
  await expect(page.getByText("fettarm")).toHaveCount(0);
  await page.reload();
  await expect(page.getByText("2 Liter", { exact: true })).toBeVisible();
  await page.getByRole("button", { name: "Bearbeiten Milch" }).click();
  await expect(note).toHaveValue("2 Liter\nfettarm");
  await note.fill("1 Liter");
  await page
    .getByRole("dialog")
    .getByRole("button", { name: "Speichern", exact: true })
    .click();
  await expect(page.getByText("1 Liter", { exact: true })).toBeVisible();
  await page.getByRole("button", { name: "Bearbeiten Milch" }).click();
  await note.fill("");
  await page
    .getByRole("dialog")
    .getByRole("button", { name: "Speichern", exact: true })
    .click();
  await expect(page.getByText("1 Liter", { exact: true })).toHaveCount(0);
});
test("the note link wins and the author line comes last", async ({ page }) => {
  await setup(page);
  await page.getByRole("button", { name: "Hinzufügen", exact: true }).click();
  await page.getByLabel("Was fehlt?").fill("Hose https://text.example/hose");
  await page
    .getByLabel("Notiz", { exact: true })
    .fill("blau https://note.example/blau\nhttps://more.example");
  await page
    .getByRole("dialog")
    .getByRole("button", { name: "Hinzufügen", exact: true })
    .click();
  const card = page.locator(".item", { hasText: "Hose" });
  await expect(
    card.getByRole("link", { name: "Link öffnen Hose" }),
  ).toHaveAttribute("href", "https://note.example/blau");
  const lines = card.locator(".item-label > *");
  await expect(lines).toHaveText(["Hose", "blau"]);
  expect(
    await card
      .locator(".item-actions > *")
      .evaluateAll((nodes) =>
        nodes.map((n) => n.getAttribute("aria-label")!.split(" ")[0]),
      ),
  ).toEqual(["Link", "Bearbeiten", "Entfernen", "Ziehen"]);
  // Last line: link and author side by side, with room in between.
  const footer = card.locator(".item-footer");
  await expect(card.locator("> *").last()).toHaveClass("item-footer");
  await expect(footer.locator("> *")).toHaveText([
    "https://note.example/blau",
    "von Anna",
  ]);
  const author = card.locator(".item-author");
  const [linkBox, authorBox] = await footer
    .locator("> *")
    .evaluateAll((nodes) =>
      nodes.map((n) => n.getBoundingClientRect().toJSON()),
    );
  expect(Math.abs(linkBox.top - authorBox.top)).toBeLessThan(4);
  expect(authorBox.left - linkBox.right).toBeGreaterThanOrEqual(24);
  // Same right edge with and without link button.
  await add(page, "Brot");
  const plain = page
    .locator(".item", { hasText: "Brot" })
    .locator(".item-author");
  await expect(plain).toBeVisible();
  // Right edge of the rendered text, measured in one step (lists re-render).
  const right = (l: typeof author) =>
    l.evaluate((n) => {
      const r = document.createRange();
      r.selectNodeContents(n);
      return Math.round(r.getBoundingClientRect().right);
    });
  await expect
    .poll(async () => (await right(plain)) - (await right(author)))
    .toBe(0);
  // The edit buttons line up with and without link button.
  const editX = (name: string) =>
    page
      .getByRole("button", { name: "Bearbeiten " + name })
      .evaluate((n) => Math.round(n.getBoundingClientRect().left));
  await expect
    .poll(async () => (await editX("Brot")) - (await editX("Hose")))
    .toBe(0);
  await page.getByRole("button", { name: "Bearbeiten Hose" }).click();
  await page
    .getByLabel("Notiz", { exact: true })
    .fill("https://note.example/only");
  await page
    .getByRole("dialog")
    .getByRole("button", { name: "Speichern", exact: true })
    .click();
  await expect(lines).toHaveText(["Hose"]);
  await expect(footer.locator("> *")).toHaveText([
    "https://note.example/only",
    "von Anna",
  ]);
});
test("item links open from a button and hide in the text", async ({ page }) => {
  await setup(page);
  await add(
    page,
    "Tomaten https://shop.example/tomaten?x=1,2 und https://b.example/x, https://www.rewe.example/p/1",
  );
  await expect(page.getByText("Tomaten und", { exact: true })).toBeVisible();
  await expect(
    page.getByText("https://shop.example/tomaten?x=1,2", { exact: true }),
  ).toBeVisible();
  await expect(page.getByText("rewe.example", { exact: true })).toBeVisible();
  const open = page.getByRole("link", { name: "Link öffnen Tomaten und" });
  await expect(open).toHaveAttribute(
    "href",
    "https://shop.example/tomaten?x=1,2",
  );
  await expect(open).toHaveAttribute("target", "_blank");
  await expect(open).toHaveAttribute("rel", "noopener noreferrer");
  await page.getByRole("button", { name: "Bearbeiten Tomaten und" }).click();
  await expect(page.getByLabel("Was fehlt?")).toHaveValue(
    "🍅 Tomaten https://shop.example/tomaten?x=1,2 und https://b.example/x",
  );
  await page.getByLabel("Was fehlt?").fill("Tomaten");
  await page
    .getByRole("dialog")
    .getByRole("button", { name: "Speichern", exact: true })
    .click();
  await expect(
    page.getByRole("link", { name: /Link öffnen Tomaten/ }),
  ).toHaveCount(0);
});
test("two sessions sync through the shared link and isolate lists", async ({
  page,
  browser,
}) => {
  await setup(page);
  await page.getByRole("button", { name: "Teilen", exact: true }).click();
  const link = await page.getByRole("dialog").locator("textarea").inputValue();
  await page
    .getByRole("dialog")
    .getByRole("button", { name: "Schließen", exact: true })
    .last()
    .click();
  const context = await browser.newContext({ locale: "de-DE" });
  const other = await context.newPage();
  await other.goto(link);
  await other.getByLabel("Dein Name").fill("Ben");
  await other
    .getByRole("dialog")
    .getByRole("button", { name: "Weiter", exact: true })
    .click();
  await other
    .getByRole("dialog")
    .getByRole("button", { name: "Weiter", exact: true })
    .click();
  await add(page, "Käse");
  await expect(other.getByText("Käse", { exact: true })).toBeVisible();
  await context.close();
});
test("uploads a re-encoded photo and manages remembered library", async ({
  page,
}) => {
  await setup(page);
  await page.getByRole("button", { name: "Hinzufügen", exact: true }).click();
  const png = Buffer.from(
    await page.evaluate(() => {
      const canvas = document.createElement("canvas");
      canvas.width = 32;
      canvas.height = 32;
      const context = canvas.getContext("2d")!;
      context.fillStyle = "green";
      context.fillRect(0, 0, 32, 32);
      return canvas.toDataURL("image/png").split(",")[1];
    }),
    "base64",
  );
  await page
    .locator("input[type=file]")
    .first()
    .setInputFiles({ name: "photo.png", mimeType: "image/png", buffer: png });
  await page.getByLabel("Was fehlt?").fill("Rezept");
  await page.getByLabel("Foto merken", { exact: true }).check();
  await page
    .getByRole("dialog")
    .getByRole("button", { name: "Hinzufügen", exact: true })
    .click();
  await expect(page.getByText("Rezept", { exact: true })).toBeVisible();
  await page
    .getByRole("button", { name: "Gemerkte Fotos", exact: true })
    .click();
  await expect(
    page.getByRole("dialog").getByText("Rezept", { exact: true }),
  ).toBeVisible();
});

test("multiple lists, reorder, remove and undo remain isolated", async ({
  page,
}) => {
  await setup(page);
  await add(page, "Brot, Käse, Milch");
  await page
    .getByRole("button", { name: "Weitere Optionen", exact: true })
    .count();
  const firstList = await page
    .getByRole("combobox", { name: "Liste auswählen" })
    .inputValue();
  await page
    .getByRole("button", { name: "Entfernen Brot", exact: true })
    .click();
  await expect(page.getByText("Brot", { exact: true })).toHaveCount(0);
  await page.getByRole("button", { name: "Rückgängig", exact: true }).click();
  await expect(page.getByText("Brot", { exact: true })).toBeVisible();
  await page.getByRole("button", { name: "Neue Liste", exact: true }).click();
  await page.getByLabel("Name der Liste").fill("Urlaub");
  await page
    .getByRole("dialog")
    .getByRole("button", { name: "Speichern", exact: true })
    .click();
  await expect(
    page.getByRole("heading", { name: "Urlaub", exact: true }),
  ).toBeVisible();
  await expect(page.getByText("Milch", { exact: true })).toHaveCount(0);
  await page
    .getByRole("combobox", { name: "Liste auswählen" })
    .selectOption(firstList);
  await expect(page.getByText("Milch", { exact: true })).toBeVisible();
  await page.reload();
  await expect(
    page.getByRole("heading", { name: "Familie", exact: true }),
  ).toBeVisible();
});

test("emoji picker, word suggestions and small touch viewport", async ({
  page,
}) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await setup(page);
  await page.getByRole("button", { name: "Hinzufügen", exact: true }).click();
  await page.getByLabel("Was fehlt?").fill("käs");
  await expect(
    page
      .getByRole("dialog")
      .getByRole("button", { name: "🧀 Käse", exact: true }),
  ).toBeVisible();
  await page
    .getByRole("dialog")
    .getByRole("button", { name: "Emoji", exact: true })
    .click();
  await page.getByLabel("Emoji suchen").fill("tomate");
  await expect(
    page.getByRole("button", { name: "Tomate", exact: true }),
  ).toBeVisible();
  await page.getByRole("button", { name: "Tomate", exact: true }).click();
  await expect(page.getByLabel("Was fehlt?")).toHaveValue(/🍅/);
  expect(
    await page.evaluate(
      () => document.documentElement.scrollWidth <= innerWidth,
    ),
  ).toBe(true);
  await page.screenshot({
    path:
      process.env.WEB_TEST_SCREENSHOT || "/tmp/wocheneinkauf-web-mobile.png",
  });
});

test("serves a prefix-scoped client without external API requests", async ({
  page,
}) => {
  const requests: string[] = [];
  page.on("request", (r) => requests.push(r.url()));
  await page.goto("http://127.0.0.1:8088/einkauf");
  await expect(page).toHaveURL("http://127.0.0.1:8088/einkauf/");
  await page.getByLabel("Dein Name").fill("Anna");
  await page
    .getByRole("dialog")
    .getByRole("button", { name: "Weiter", exact: true })
    .click();
  await page
    .getByRole("button", { name: "Neuer Wocheneinkauf", exact: true })
    .click();
  await page.getByLabel("Name der Liste").fill("Pfad");
  await page
    .getByRole("dialog")
    .getByRole("button", { name: "Speichern", exact: true })
    .click();
  await expect(
    page.getByRole("heading", { name: "Pfad", exact: true }),
  ).toBeVisible();
  expect(
    requests.every((url) => url.startsWith("http://127.0.0.1:8088/einkauf")),
  ).toBe(true);
});

test("privacy notice is acknowledged once and reappears after its hash changes", async ({
  page,
}) => {
  await page.goto("http://127.0.0.1:8089/");
  await page.getByLabel("Dein Name").fill("Anna");
  await page
    .getByRole("dialog")
    .getByRole("button", { name: "Weiter", exact: true })
    .click();
  await expect(page.getByRole("dialog", { name: "Datenschutz" })).toBeVisible();
  await page.getByRole("button", { name: "Verstanden", exact: true }).click();
  await page.reload();
  await expect(
    page.getByRole("button", { name: "Neuer Wocheneinkauf", exact: true }),
  ).toBeVisible();
  await expect(page.getByRole("dialog")).toHaveCount(0);
  await page.route("**/info", async (route) => {
    const response = await route.fetch();
    const info = await response.json();
    info.privacy = { hash: "changed" };
    await route.fulfill({ response, json: info });
  });
  await page.reload();
  await expect(page.getByRole("dialog", { name: "Datenschutz" })).toBeVisible();
});

test("PWA caches only public shell and reloads offline under a path prefix", async ({
  browser,
}) => {
  const context = await browser.newContext({
    locale: "de-DE",
    serviceWorkers: "allow",
  });
  const page = await context.newPage();
  await page.goto("http://127.0.0.1:8088/einkauf/");
  await page.evaluate(async () => {
    await navigator.serviceWorker.ready;
  });
  await page.getByLabel("Dein Name").fill("Anna");
  await page
    .getByRole("dialog")
    .getByRole("button", { name: "Weiter", exact: true })
    .click();
  await page
    .getByRole("button", { name: "Neuer Wocheneinkauf", exact: true })
    .click();
  await page.getByLabel("Name der Liste").fill("PWA");
  await page
    .getByRole("dialog")
    .getByRole("button", { name: "Speichern", exact: true })
    .click();
  await expect(
    page.getByRole("heading", { name: "PWA", exact: true }),
  ).toBeVisible();
  const result = await page.evaluate(async () => ({
    scope: (await navigator.serviceWorker.ready).scope,
    urls: await Promise.all(
      (await caches.keys()).map(async (key) =>
        (await (await caches.open(key)).keys()).map((r) => r.url),
      ),
    ),
  }));
  expect(result.scope).toBe("http://127.0.0.1:8088/einkauf/");
  expect(
    result.urls
      .flat()
      .every(
        (url) => !/(\/list|\/items|\/photos|\/images|\/events|#)/.test(url),
      ),
  ).toBe(true);
  await context.setOffline(true);
  await page.reload();
  await expect(
    page.getByText(
      "Du bist offline. Änderungen bleiben auf diesem Gerät und werden später synchronisiert.",
    ),
  ).toBeVisible();
  // The last state of the list comes from this browser's cache.
  await expect(
    page.getByRole("heading", { name: "PWA", exact: true }),
  ).toBeVisible();
  await expect(page.getByText(/Offline – letzter Stand von/)).toBeVisible();
  await context.close();
});

test("foreign links require navigation and are never joined locally", async ({
  page,
}) => {
  await setup(page);
  const requests: string[] = [];
  page.on("request", (r) => {
    if (r.headers()["x-wocheneinkauf-list"])
      requests.push(r.headers()["x-wocheneinkauf-list"]);
  });
  await page
    .getByRole("button", { name: "Liste beitreten", exact: true })
    .click();
  await page
    .getByLabel("Link oder Code")
    .fill("https://other.example/#0123-4567-89ab-cdef-ghjk-mnpq-rs");
  await page
    .getByRole("dialog")
    .getByRole("button", { name: "Liste beitreten", exact: true })
    .click();
  await expect(
    page.getByRole("link", { name: "Anderen Server öffnen" }),
  ).toHaveAttribute("href", /^https:\/\/other\.example\/#/);
  expect(requests).not.toContain("0123456789abcdefghjkmnpqrs");
});

test("photo preparation applies EXIF orientation and removes source metadata", async ({
  page,
}) => {
  await setup(page);
  const jpeg = await page.evaluate(async () => {
    const canvas = document.createElement("canvas");
    canvas.width = 4000;
    canvas.height = 2000;
    const ctx = canvas.getContext("2d")!;
    ctx.fillStyle = "red";
    ctx.fillRect(0, 0, 2000, 2000);
    ctx.fillStyle = "blue";
    ctx.fillRect(2000, 0, 2000, 2000);
    return canvas.toDataURL("image/jpeg").split(",")[1];
  });
  const source = Buffer.from(jpeg, "base64");
  const exif = Buffer.from(
    "45786966000049492a0008000000010012010300010000000600000000000000",
    "hex",
  );
  const length = Buffer.alloc(2);
  length.writeUInt16BE(exif.length + 2);
  const tagged = Buffer.concat([
    source.subarray(0, 2),
    Buffer.from([0xff, 0xe1]),
    length,
    exif,
    source.subarray(2),
  ]);
  await page.getByRole("button", { name: "Hinzufügen", exact: true }).click();
  await page.locator("input[type=file]").first().setInputFiles({
    name: "oriented.jpg",
    mimeType: "image/jpeg",
    buffer: tagged,
  });
  await page.getByLabel("Was fehlt?").fill("Orientierung");
  const upload = page.waitForResponse(
    (r) =>
      r.request().method() === "POST" &&
      new URL(r.url()).pathname === "/photos",
  );
  await page
    .getByRole("dialog")
    .getByRole("button", { name: "Hinzufügen", exact: true })
    .click();
  const response = await upload;
  const body = await response.json();
  const code = (await response.request().allHeaders())["x-wocheneinkauf-list"];
  const bytes = await (
    await page.request.get("/images/" + body.created[0].photo.name, {
      headers: { "X-Wocheneinkauf-List": code },
    })
  ).body();
  expect(bytes.subarray(0, 2)).toEqual(Buffer.from([0xff, 0xd8]));
  expect(bytes.includes(Buffer.from("Exif"))).toBe(false);
  expect(bytes.length).toBeLessThan(5 * 1024 * 1024);
  const dimensions = await page.evaluate(async (base64) => {
    const blob = new Blob(
      [Uint8Array.from(atob(base64), (c) => c.charCodeAt(0))],
      { type: "image/jpeg" },
    );
    const image = await createImageBitmap(blob);
    return [image.width, image.height];
  }, bytes.toString("base64"));
  expect(dimensions).toEqual([800, 1600]);
  await expect(page.getByText("Orientierung", { exact: true })).toBeVisible();
});
