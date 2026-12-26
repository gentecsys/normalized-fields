const { test, expect } = require("@playwright/test");
const AxeBuilder = require("@axe-core/playwright").default;
const { login } = require("../login");

/**
 * Tools: export, import and move to code for post types, taxonomies and options pages. The routes are answered here;
 * the PHP tests run them against real registries.
 */

const TOOLS = "/wp-admin/admin.php?page=nf&tab=tools";
const WCAG = ["wcag2a", "wcag2aa", "wcag21a", "wcag21aa"];

const BUNDLE = {
  nf_schema_version: 1,
  collections: [],
  post_types: [{ key: "car", singular: "Car", plural: "Cars" }],
  taxonomies: [{ key: "car_type", singular: "Type", plural: "Types" }],
};

/**
 * Answer the definitions routes.
 *
 * @param {import('@playwright/test').Page} page  Page.
 * @param {Object}                          state Records what the page sent.
 */
async function answer(page, state) {
  await page.route(
    (url) => decodeURIComponent(url.href).includes("/nf/v1/admin/definitions/"),
    (route) => {
      const url = decodeURIComponent(route.request().url());
      const body = route.request().postDataJSON?.() ?? {};
      if (url.includes("/definitions/export/php")) {
        return route.fulfill({
          json: {
            code: "<?php\n// car code\n",
            filename: "nf-registrations.php",
            target: "inc/nf-registrations.php",
            text_domain: "my-theme",
          },
        });
      }
      if (url.includes("/definitions/export")) {
        return route.fulfill({ json: BUNDLE });
      }
      if (url.includes("/definitions/move-to-code")) {
        state.moved = body;
        return route.fulfill({
          json: { code: "<?php\n// moved\n", moved: ["post_types:car"] },
        });
      }
      if (url.includes("/definitions/code")) {
        return route.fulfill({
          json: {
            items: state.moved
              ? [
                  {
                    kind: "post_types",
                    key: "car",
                    status: "missing",
                    changed: [],
                  },
                ]
              : [],
          },
        });
      }
      if (url.includes("/definitions/import/preview")) {
        state.previewed = body;
        return route.fulfill({
          json: {
            valid: true,
            items: [
              {
                kind: "post_types",
                key: "car",
                status: "changed",
                changes: ["labels"],
                errors: [],
              },
              {
                kind: "taxonomies",
                key: "car_type",
                status: "new",
                changes: [],
                errors: [],
              },
            ],
          },
        });
      }
      if (url.includes("/definitions/import")) {
        state.imported = body;
        return route.fulfill({
          json: { saved: ["post_types:car2"], skipped: [], errors: {} },
        });
      }
      return route.fulfill({ json: { items: [] } });
    },
  );
}

test("export as PHP, move to code, import with a new key", async ({ page }) => {
  test.setTimeout(60000);
  const state = {};
  await answer(page, state);
  await login(page);
  await page.goto(TOOLS);
  const panel = page.locator("#nf-tools-definitions");
  await expect(
    panel.getByRole("heading", {
      name: "Post types, taxonomies and options pages",
    }),
  ).toBeVisible();

  // Nothing is ticked, so nothing can be exported yet.
  await expect(
    panel.getByRole("button", { name: "Show PHP code" }),
  ).toBeDisabled();
  await panel.getByRole("checkbox", { name: "Cars (car)" }).check();
  await panel.getByRole("button", { name: "Show PHP code" }).click();
  await expect(panel.getByLabel("PHP code")).toHaveValue(/car code/);

  // Move to code asks first, then marks the item.
  await panel.getByRole("button", { name: "Move to code" }).click();
  await panel.getByRole("button", { name: "Move and show PHP code" }).click();
  await expect(panel.getByLabel("PHP code")).toHaveValue(/moved/);
  expect(state.moved.selection).toEqual({ post_types: ["car"] });
  await expect(
    panel.getByText("Code not found, NF registers it"),
  ).toBeVisible();

  // Import: preview, give the changed type a new key, write.
  await panel.locator('input[type="file"]').setInputFiles({
    name: "defs.json",
    mimeType: "application/json",
    buffer: Buffer.from(JSON.stringify(BUNDLE)),
  });
  await panel.getByRole("button", { name: "Preview" }).click();
  await expect(panel.getByRole("table")).toBeVisible();
  const apply = panel.getByRole("button", { name: "Import", exact: true });
  await panel
    .getByLabel("Action for car", { exact: true })
    .selectOption("new_key");
  await expect(apply).toBeDisabled();
  await panel.getByLabel("New key for car").fill("car2");
  await expect(apply).toBeEnabled();
  await apply.click();
  await expect
    .poll(() => state.imported?.choices)
    .toEqual({
      "post_types:car": { action: "new_key", key: "car2" },
    });

  const results = await new AxeBuilder({ page })
    .withTags(WCAG)
    .exclude("#adminmenumain")
    .exclude("#wpadminbar")
    .exclude(".update-nag")
    .analyze();
  expect(results.violations.map((v) => v.id)).toEqual([]);
});
