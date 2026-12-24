const { test, expect } = require("@playwright/test");
const { login } = require("../login");

/**
 * MCP smoke test. The WordPress MCP Adapter is a development dependency: when it is not active on the test site, the
 * MCP cases are skipped and only the Abilities REST refusals run.
 */

const MCP = "/wp-json/mcp/mcp-adapter-default-server";
const READ_TOOLS = [
  "nf-describe-schema",
  "nf-get-fields",
  "nf-query",
  "nf-count",
];

async function rpc(request, method, params = {}) {
  return request.post(MCP, {
    headers: { "Content-Type": "application/json" },
    data: { jsonrpc: "2.0", id: 1, method, params },
  });
}

test("visitors are refused on every ability route", async ({ request }) => {
  for (const name of [
    "describe-schema",
    "health",
    "get-fields",
    "query",
    "count",
  ]) {
    const response = await request.get(
      `/wp-json/wp-abilities/v1/abilities/nf/${name}/run`,
    );
    expect([401, 403]).toContain(response.status());
  }
  const write = await request.post(
    "/wp-json/wp-abilities/v1/abilities/nf/update-fields/run",
    {
      data: {
        input: { type: "post", id: "1", fields: { title: "x" } },
      },
    },
  );
  expect([401, 403]).toContain(write.status());
});

test("MCP lists the read tools and refuses visitors", async ({
  page,
  request,
}) => {
  const probe = await request.post(MCP, {
    headers: { "Content-Type": "application/json" },
    data: { jsonrpc: "2.0", id: 0, method: "ping" },
  });
  test.skip(probe.status() === 404, "MCP Adapter is not active.");

  // A visitor gets no tool list.
  const anon = await rpc(request, "tools/list");
  expect([401, 403]).toContain(anon.status());

  await login(page);
  const listed = await rpc(page.request, "tools/list");
  expect(listed.ok()).toBeTruthy();
  const names = JSON.stringify(await listed.json());
  for (const tool of READ_TOOLS) {
    expect(names).toContain(tool);
  }
});
