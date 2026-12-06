import { test, expect } from "@playwright/test";

async function lists(page: any) {
  await page.goto("/");
  await page.getByLabel("Dein Name").fill("Alex");
  await page
    .getByRole("dialog")
    .getByRole("button", { name: "Weiter", exact: true })
    .click();
  await page
    .getByRole("button", { name: "Neuer Wocheneinkauf", exact: true })
    .click();
  await page.getByLabel("Name der Liste").fill("Food");
  await page
    .getByRole("dialog")
    .getByRole("button", { name: "Speichern", exact: true })
    .click();
  await expect(page.getByRole("dialog")).toHaveCount(0);
  const source = await page.getByLabel("Liste auswählen").inputValue();
  await page.getByRole("button", { name: "Neue Liste", exact: true }).click();
  await page.getByLabel("Name der Liste").fill("Clothes");
  await page
    .getByRole("dialog")
    .getByRole("button", { name: "Speichern", exact: true })
    .click();
  await expect(page.getByRole("dialog")).toHaveCount(0);
  const target = await page.getByLabel("Liste auswählen").inputValue();
  await page.getByLabel("Liste auswählen").selectOption(source);
  await page.getByRole("button", { name: "Hinzufügen", exact: true }).click();
  await page.getByLabel("Was fehlt?").fill("Milk");
  await page
    .getByRole("dialog")
    .getByRole("button", { name: "Hinzufügen", exact: true })
    .click();
  await expect(
    page.getByRole("button", { name: "Bearbeiten Milk" }),
  ).toBeVisible();
  return { source, target };
}

test("edit dropdown moves with text changes and undo restores the original item", async ({
  page,
  request,
}) => {
  const { source, target } = await lists(page);
  await page.getByRole("button", { name: "Bearbeiten Milk" }).click();
  await page
    .getByRole("dialog")
    .getByLabel("Liste", { exact: true })
    .selectOption(target);
  await page.getByLabel("Was fehlt?").fill("Shirt");
  await page
    .getByRole("dialog")
    .getByRole("button", { name: "Verschieben", exact: true })
    .click();
  await expect(page.getByRole("dialog")).toHaveCount(0);
  await expect(page.getByRole("status")).toContainText("Clothes");
  expect(await page.getByLabel("Liste auswählen").inputValue()).toBe(source);
  const targetData = await (
    await request.get("/list", { headers: { "X-Wocheneinkauf-List": target } })
  ).json();
  expect(targetData.items).toHaveLength(1);
  expect(targetData.items[0].text).toBe("Shirt");
  await page.getByRole("button", { name: "Rückgängig", exact: true }).click();
  await expect(
    page.getByRole("button", { name: "Bearbeiten Milk" }),
  ).toBeVisible();
  const after = await (
    await request.get("/list", { headers: { "X-Wocheneinkauf-List": target } })
  ).json();
  expect(after.items).toEqual([]);
});

test("a destination duplicate keeps the editor and source item", async ({
  page,
  request,
}) => {
  const { source, target } = await lists(page);
  await request.post("/items", {
    headers: { "X-Wocheneinkauf-List": target },
    data: { text: "Shirt" },
  });
  await page.getByRole("button", { name: "Bearbeiten Milk" }).click();
  await page
    .getByRole("dialog")
    .getByLabel("Liste", { exact: true })
    .selectOption(target);
  await page.getByLabel("Was fehlt?").fill("Shirt");
  await page
    .getByRole("dialog")
    .getByRole("button", { name: "Verschieben", exact: true })
    .click();
  await expect(page.getByRole("dialog").getByRole("alert")).toContainText(
    "bereits",
  );
  await expect(page.getByLabel("Was fehlt?")).toHaveValue("Shirt");
  const original = await (
    await request.get("/list", { headers: { "X-Wocheneinkauf-List": source } })
  ).json();
  expect(original.items[0].text).toBe("Milk");
});
