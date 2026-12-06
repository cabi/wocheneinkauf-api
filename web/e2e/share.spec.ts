import { test, expect } from "@playwright/test";

async function start(page: any, name: string, path = "/") {
  await page.goto(path);
  await page.getByLabel("Dein Name").fill(name);
  await page
    .getByRole("dialog")
    .getByRole("button", { name: "Weiter", exact: true })
    .click();
}
async function newList(page: any, title: string, first: boolean) {
  await page
    .getByRole("button", {
      name: first ? "Neuer Wocheneinkauf" : "Neue Liste",
      exact: true,
    })
    .click();
  await page.getByLabel("Name der Liste").fill(title);
  await page
    .getByRole("dialog")
    .getByRole("button", { name: "Speichern", exact: true })
    .click();
  await expect(page.getByRole("dialog")).toHaveCount(0);
}

test("share dialog builds plain and bundle links, receiver picks lists", async ({
  browser,
}) => {
  const alice = await (await browser.newContext()).newPage();
  await start(alice, "Alice");
  await newList(alice, "Food", true);
  await newList(alice, "Clothes", false);
  await newList(alice, "Garden", false);
  const more = alice.locator(".more-menu > summary");
  await more.click();
  await expect(
    alice.getByRole("button", { name: "Code der Liste", exact: true }),
  ).toBeVisible();
  await expect(
    alice.getByRole("button", { name: "QR-Code", exact: true }),
  ).toHaveCount(0);
  await more.click();
  await alice.getByRole("button", { name: "Teilen", exact: true }).click();
  const dlg = alice.getByRole("dialog", { name: "Teilen" });
  await expect(dlg.getByRole("checkbox")).toHaveCount(3);
  await expect(dlg.getByRole("checkbox").first()).toHaveAccessibleName(
    "Garden",
  );
  await expect(
    dlg.getByRole("button", { name: "Link", exact: true }),
  ).toHaveAttribute("aria-pressed", "true");
  await dlg.getByLabel("Food").uncheck();
  await dlg.getByLabel("Clothes").uncheck();
  await expect(dlg.getByLabel("Link")).toHaveValue(
    /#(?:[0-9a-z]{4}-){6}[0-9a-z]{2}$/,
  );
  await dlg.getByLabel("Garden").uncheck();
  await expect(dlg.getByText("Mindestens eine Liste auswählen")).toBeVisible();
  await expect(
    dlg.getByRole("button", { name: "Kopieren", exact: true }),
  ).toBeDisabled();
  await expect(dlg.getByLabel("Link")).toHaveCount(0);
  await dlg.getByLabel("Garden").check();
  await dlg.getByLabel("Clothes").check();
  await expect(dlg.getByLabel("Link")).toHaveValue(/#b[0-9a-z]{26}$/);
  const link = await dlg.getByLabel("Link").inputValue();
  await dlg.getByRole("button", { name: "QR-Code", exact: true }).click();
  await expect(
    dlg.getByRole("button", { name: "QR-Code", exact: true }),
  ).toHaveAttribute("aria-pressed", "true");
  await expect(dlg.getByLabel("QR-Code")).toBeVisible();
  await dlg.getByRole("button", { name: "Link", exact: true }).click();
  await expect(dlg.getByLabel("Link")).toHaveValue(link);
  await expect(
    dlg.getByRole("link", { name: "In Android-App öffnen" }),
  ).toHaveAttribute("href", /^wocheneinkauf:\/\/join\?api=.*#b[0-9a-z]{26}$/);

  const bob = await (await browser.newContext()).newPage();
  await start(bob, "Bob", link);
  const join = bob.getByRole("dialog", { name: "Listen beitreten" });
  await expect(join.getByRole("checkbox")).toHaveCount(2);
  await join.getByLabel("Garden").uncheck();
  await join.getByLabel("Clothes").uncheck();
  await expect(
    join.getByRole("button", { name: "Beitreten", exact: true }),
  ).toBeDisabled();
  await join.getByLabel("Clothes").check();
  await join.getByRole("button", { name: "Beitreten", exact: true }).click();
  await expect(join).toHaveCount(0);
  await expect(bob.getByRole("heading", { name: "Clothes" })).toBeVisible();
  await expect(bob).not.toHaveURL(/#/);

  // A fresh document handles the same fragment again.
  await bob.goto("about:blank");
  await bob.goto(link);
  const again = bob.getByRole("dialog", { name: "Listen beitreten" });
  await expect(again.getByRole("checkbox")).toHaveCount(1);
  await expect(again.getByLabel("Garden")).toBeVisible();
  await again.getByRole("button", { name: "Beitreten", exact: true }).click();
  await expect(bob.getByRole("heading", { name: "Garden" })).toBeVisible();

  await bob.goto("about:blank");
  await bob.goto(link);
  const known = bob.getByRole("dialog", { name: "Listen beitreten" });
  await expect(
    known.getByText("Du hast bereits alle Listen dieses Links."),
  ).toBeVisible();
  await expect(known.getByRole("checkbox")).toHaveCount(0);
});

test("unknown bundle link reports an expired or invalid link", async ({
  page,
}) => {
  await start(page, "Carol", "/#b" + "0".repeat(26));
  const dlg = page.getByRole("dialog", { name: "Listen beitreten" });
  await expect(
    dlg.getByText("Dieser Link ist abgelaufen oder ungültig."),
  ).toBeVisible();
  await dlg
    .getByRole("button", { name: "Schließen", exact: true })
    .last()
    .click();
  await expect(page.getByRole("dialog")).toHaveCount(0);
  await expect(page).not.toHaveURL(/#/);
});

test("a failed bundle names the missing list and keeps the selection", async ({
  page,
}) => {
  await start(page, "Dana");
  await newList(page, "Food", true);
  await newList(page, "Clothes", false);
  await page.route("**/bundles", (route) =>
    route.request().method() === "POST"
      ? route.fulfill({
          status: 404,
          contentType: "application/json",
          body: JSON.stringify({ detail: "list_not_found" }),
        })
      : route.continue(),
  );
  await page.getByRole("button", { name: "Teilen", exact: true }).click();
  const dlg = page.getByRole("dialog", { name: "Teilen" });
  await expect(
    dlg.getByText("Eine der Listen existiert nicht mehr."),
  ).toBeVisible();
  await expect(dlg.getByLabel("Food")).toBeChecked();
  await expect(dlg.getByLabel("Clothes")).toBeChecked();
  await expect(dlg.getByLabel("Link")).toHaveCount(0);
});

test("copy and share wait for the bundle link", async ({ page }) => {
  await start(page, "Eve");
  await newList(page, "Food", true);
  await newList(page, "Clothes", false);
  let release!: () => void;
  const held = new Promise<void>((resolve) => (release = resolve));
  await page.route("**/bundles", async (route) => {
    if (route.request().method() !== "POST") return route.continue();
    await held;
    await route.continue();
  });
  await page.getByRole("button", { name: "Teilen", exact: true }).click();
  const dlg = page.getByRole("dialog", { name: "Teilen" });
  const copy = dlg.getByRole("button", { name: "Kopieren", exact: true });
  await expect(dlg.locator("progress")).toBeVisible();
  await expect(copy).toBeDisabled();
  release();
  await expect(dlg.getByLabel("Link")).toHaveValue(/#b[0-9a-z]{26}$/);
  await expect(copy).toBeEnabled();
});
