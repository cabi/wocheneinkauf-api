import { test, expect, type Page } from "@playwright/test";

// API requests only: the shell and assets keep loading (no service worker in tests).
const API = /\/(list|items|events|info|words)(\?|\/|$)/;

async function setup(page: Page) {
  page.on("pageerror", (e) => console.log("PAGE ERROR", e.message));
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

async function add(page: Page, text: string) {
  await page.getByRole("button", { name: "Hinzufügen", exact: true }).click();
  await page.getByLabel("Was fehlt?").fill(text);
  await page
    .getByRole("dialog")
    .getByRole("button", { name: "Hinzufügen", exact: true })
    .click();
}

async function listCode(page: Page): Promise<string> {
  return page.evaluate(() => {
    for (let i = 0; i < localStorage.length; i++) {
      const key = localStorage.key(i)!;
      if (/^wocheneinkauf:v1:[^:]+:\/\/[^:]+(:\d+)?\/$/.test(key))
        return JSON.parse(localStorage.getItem(key)!).activeCode;
    }
    throw Error("no prefs");
  });
}

const card = (page: Page, text: string) =>
  page.locator(".item", { hasText: text });

test("offline changes stay, are marked and sync later", async ({ page }) => {
  await setup(page);
  await add(page, "Milch, Brot");
  await expect(card(page, "Brot")).toBeVisible();
  await page.route(API, (r) => r.abort());
  await page.getByRole("button", { name: "Aktualisieren" }).click();
  await expect(page.getByText(/Offline – letzter Stand von/)).toBeVisible();
  await page.getByRole("checkbox", { name: "Milch" }).check();
  await add(page, "Käse");
  await page.getByRole("button", { name: "Entfernen Brot" }).click();
  await expect(card(page, "Brot")).toHaveCount(0);
  await expect(card(page, "Milch")).toHaveClass(/unsynced/);
  await expect(card(page, "Käse")).toHaveClass(/unsynced/);
  await expect(
    page.getByText("Noch nicht synchronisierte Änderungen: 3"),
  ).toBeVisible();
  await card(page, "Milch")
    .getByRole("button", { name: "Nicht synchronisiert" })
    .click();
  await expect(
    page.getByText(/existiert nur lokal auf diesem Gerät/),
  ).toBeVisible();
  await page
    .getByRole("dialog")
    .getByRole("button", { name: "Schließen" })
    .first()
    .click();
  // A reload while offline keeps the list and the queue.
  await page.reload();
  await expect(card(page, "Käse")).toHaveClass(/unsynced/);
  await expect(card(page, "Brot")).toHaveCount(0);
  await page.unroute(API);
  await page.getByRole("button", { name: "Erneut versuchen" }).click();
  await expect(page.locator(".item.unsynced")).toHaveCount(0);
  await expect(page.getByText(/Offline – letzter Stand/)).toHaveCount(0);
  await expect(card(page, "Käse").locator(".item-emoji")).not.toHaveText("•");
  await page.reload();
  await expect(page.getByText("Erledigt (1)")).toBeVisible();
  await expect(card(page, "Käse")).toBeVisible();
  await expect(card(page, "Brot")).toHaveCount(0);
});

test("server wins: a change made elsewhere discards the offline change", async ({
  page,
  request,
}) => {
  await setup(page);
  await add(page, "Milch");
  await expect(card(page, "Milch")).toBeVisible();
  const code = await listCode(page);
  const headers = { "X-Wocheneinkauf-List": code };
  let items: { id: number }[] = [];
  await expect
    .poll(async () => {
      items = (await (await request.get("/list", { headers })).json()).items;
      return items.length;
    })
    .toBe(1);
  await page.route(API, (r) => r.abort());
  await page.getByRole("button", { name: "Aktualisieren" }).click();
  await page.getByRole("checkbox", { name: "Milch" }).check();
  await expect(card(page, "Milch")).toHaveClass(/unsynced/);
  const renamed = await request.patch("/items/" + items[0].id, {
    headers,
    data: { text: "Hafermilch" },
  });
  expect(renamed.ok()).toBe(true);
  await page.unroute(API);
  await page.getByRole("button", { name: "Erneut versuchen" }).click();
  await expect(page.getByText(/Offline-Änderungen verworfen: 1/)).toBeVisible();
  await expect(card(page, "Hafermilch")).toBeVisible();
  await expect(
    page.getByRole("checkbox", { name: "Hafermilch" }),
  ).not.toBeChecked();
});

test("a proxy 404 for a missing server counts as offline, also without cache", async ({
  page,
}) => {
  await setup(page);
  await add(page, "Milch");
  // Synced: the server assigned the emoji.
  await expect(card(page, "Milch").locator(".item-emoji")).not.toHaveText("•");
  await page.route(API, (r) =>
    r.fulfill({
      status: 404,
      contentType: "text/plain",
      body: "404 page not found",
    }),
  );
  // The browser never loaded this list: its snapshot is gone before the app
  // starts (a request still running before the reload may store it again).
  await page.addInitScript(() => {
    for (const key of Object.keys(localStorage))
      if (key.includes(":list:")) localStorage.removeItem(key);
  });
  await page.reload();
  await expect(
    page.getByText(
      "Offline – diese Liste wurde in diesem Browser noch nicht geladen",
    ),
  ).toBeVisible();
  await add(page, "Käse");
  await expect(card(page, "Käse")).toHaveClass(/unsynced/);
  await page.unroute(API);
  await page.getByRole("button", { name: "Erneut versuchen" }).click();
  await expect(page.locator(".item.unsynced")).toHaveCount(0);
  await expect(card(page, "Milch")).toBeVisible();
  await expect(card(page, "Käse")).toBeVisible();
});
