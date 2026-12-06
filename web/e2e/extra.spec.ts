import { test, expect } from "@playwright/test";
test("privacy then shared-link confirmation does not silently save membership", async ({
  page,
  request,
}) => {
  const created = await request.post("http://127.0.0.1:8089/lists", {
    data: { name: "Einladung" },
  });
  const { code } = await created.json();
  await page.goto("http://127.0.0.1:8089/#" + code);
  await page.getByLabel("Dein Name").fill("Anna");
  await page
    .getByRole("dialog")
    .getByRole("button", { name: "Weiter", exact: true })
    .click();
  await page.getByRole("button", { name: "Verstanden", exact: true }).click();
  await expect(
    page.getByRole("dialog", { name: "Dieser Liste beitreten?" }),
  ).toBeVisible();
  await page.getByRole("button", { name: "Abbrechen", exact: true }).click();
  await expect(
    page.getByRole("button", { name: "Neuer Wocheneinkauf", exact: true }),
  ).toBeVisible();
  expect(
    await page.evaluate(
      () =>
        JSON.parse(
          localStorage.getItem(
            Object.keys(localStorage).find((k) =>
              k.endsWith(":http://127.0.0.1:8089/"),
            )!,
          )!,
        ).memberships,
    ),
  ).toEqual([]);
});
test("reorders using only the drag handle", async ({
  page,
  request,
}) => {
  const created = await request.post("/lists", {
    data: { name: "Reihenfolge" },
  });
  const { code } = await created.json();
  const headers = { "X-Wocheneinkauf-List": code };
  await request.post("/items", {
    headers,
    data: { text: "Brot, Milch, Käse", author: "Anna" },
  });
  await page.goto("/#" + code);
  await page.getByLabel("Dein Name").fill("Anna");
  await page
    .getByRole("dialog")
    .getByRole("button", { name: "Weiter", exact: true })
    .click();
  await page
    .getByRole("dialog")
    .getByRole("button", { name: "Weiter", exact: true })
    .click();
  const rows = page.locator(".list-content > .items > .item");
  await expect(rows).toHaveCount(3);
  await expect(rows.locator(".move-actions")).toHaveCount(0);
  const handle = rows.last().locator(".drag-handle");
  await expect(handle).toBeVisible();
  await expect(handle).toBeEnabled();
  // Locator actions retry if onboarding redraws the list before pointerdown.
  await handle.dragTo(rows.first(), { targetPosition: { x: 10, y: 3 } });
  await expect(rows.first().locator(".item-text")).toHaveText("Käse");
});

test("an invitation offers the Android action before entering a browser name", async ({
  page,
  request,
}) => {
  const response = await request.post("/lists", { data: { name: "Android" } });
  const { code } = await response.json();
  await page.goto("/#" + code);
  await expect(
    page
      .getByRole("dialog")
      .getByRole("link", { name: "In Android-App öffnen" }),
  ).toHaveAttribute("href", /^wocheneinkauf:\/\/join\?api=/);
  expect(
    await page.evaluate(() =>
      Object.values(localStorage).some((v) => v.includes("Android")),
    ),
  ).toBe(false);
});
test("a newer photo selection wins even when the older decode finishes later", async ({
  page,
  request,
}) => {
  const response = await request.post("/lists", {
    data: { name: "Fotoauswahl" },
  });
  const { code } = await response.json();
  await page.goto("/#" + code);
  await page.getByLabel("Dein Name").fill("Anna");
  await page
    .getByRole("dialog")
    .getByRole("button", { name: "Weiter", exact: true })
    .click();
  await page
    .getByRole("dialog")
    .getByRole("button", { name: "Weiter", exact: true })
    .click();
  await page.getByRole("button", { name: "Hinzufügen", exact: true }).click();
  const make = async (color: string) =>
    Buffer.from(
      await page.evaluate((color) => {
        const canvas = document.createElement("canvas");
        canvas.width = 32;
        canvas.height = 32;
        const ctx = canvas.getContext("2d")!;
        ctx.fillStyle = color;
        ctx.fillRect(0, 0, 32, 32);
        return canvas.toDataURL().split(",")[1];
      }, color),
      "base64",
    );
  const red = await make("red"),
    blue = await make("blue");
  await page.evaluate(() => {
    const decode = HTMLImageElement.prototype.decode;
    let count = 0;
    (window as any).releasePhoto = null;
    HTMLImageElement.prototype.decode = async function () {
      await decode.call(this);
      if (count++ === 0)
        await new Promise<void>(
          (resolve) => ((window as any).releasePhoto = resolve),
        );
    };
  });
  const file = page.locator("input[type=file]").first();
  await file.setInputFiles({
    name: "red.png",
    mimeType: "image/png",
    buffer: red,
  });
  await expect
    .poll(() => page.evaluate(() => typeof (window as any).releasePhoto))
    .toBe("function");
  await file.setInputFiles({
    name: "blue.png",
    mimeType: "image/png",
    buffer: blue,
  });
  await expect(page.locator(".upload-preview")).toBeVisible();
  const latest = await page.locator(".upload-preview").getAttribute("src");
  await page.evaluate(() => (window as any).releasePhoto());
  await page.waitForTimeout(150);
  await expect(page.locator(".upload-preview")).toHaveAttribute("src", latest!);
});
test("an item draft survives disconnecting and reconnecting", async ({
  page,
  request,
  context,
}) => {
  const response = await request.post("/lists", {
    data: { name: "Reconnect" },
  });
  const { code } = await response.json();
  await page.goto("/#" + code);
  await page.getByLabel("Dein Name").fill("Anna");
  await page
    .getByRole("dialog")
    .getByRole("button", { name: "Weiter", exact: true })
    .click();
  await page
    .getByRole("dialog")
    .getByRole("button", { name: "Weiter", exact: true })
    .click();
  await page.getByRole("button", { name: "Hinzufügen", exact: true }).click();
  await page.getByLabel("Was fehlt?").fill("Ungespeicherter Entwurf");
  await context.setOffline(true);
  await context.setOffline(false);
  await expect(page.getByLabel("Was fehlt?")).toHaveValue(
    "Ungespeicherter Entwurf",
  );
});
