import {browser} from "k6/browser";
import {check, sleep} from "k6";
import http from "k6/http";

export const options = {
  scenarios: {console: {executor: "shared-iterations", iterations: 1, vus: 1, options: {browser: {type: "chromium"}}}},
  thresholds: {checks: ["rate==1"]},
};

export default async function () {
  const page = await browser.newPage();
  let complete = false;
  try {
    const origin = __ENV.CCS_BROWSER_ORIGIN || "http://localhost:8080";
    await page.goto(origin + "/console");
    const at = id => page.locator("#" + id);
    const fill = (id, text) => at(id).fill(text);
    const click = id => at(id).click();
    const until = async (description, predicate) => {
      const deadline = Date.now() + 30000;
      do {
        if (await predicate()) return;
        sleep(0.25);
      } while (Date.now() < deadline);
      throw new Error("Timed out waiting for " + description + ". Console status: " + await at("notice").textContent());
    };
    const saved = version => until("saved version " + version, async () =>
      (await at("revision").textContent()).endsWith("Version " + version));
    const signIn = async (role, app, id, secret) => {
      await at("role").selectOption(role);
      await fill("appId", app); await fill("subject", id); await fill("secret", secret);
      await page.locator("#loginForm button").click();
      await at("workspace").waitFor({state: "visible"});
    };
    await page.locator("summary").first().click();
    await fill("initial", '{"z":1,"a":2}');
    await click("register"); await at("secrets").waitFor({state: "visible"});
    const owner = JSON.parse(await at("receipt").textContent());
    await click("dismiss");
    // Wait for the real worker before exchanging the freshly issued credential.
    await until("registration commit", () => {
      const response = http.post(origin + "/api/v1/operations/" + owner.operationId + "/lookup",
        JSON.stringify({appId: owner.appId, ownerId: owner.ownerId, credential: owner.ownerCredential}),
        {headers: {"Content-Type": "application/json"}, redirects: 0});
      if (response.status !== 200) throw new Error("Registration lookup returned HTTP " + response.status);
      return response.json("status") === "completed";
    });
    await signIn("owner", owner.appId, owner.ownerId, owner.ownerCredential);
    await fill("overlay", '{"region":"west"}'); await click("add"); await saved(2); await click("dismiss");
    await at("kind").selectOption("client"); await fill("clientName","alice"); await at("parent").selectOption("dev");
    await fill("overlay",""); await click("add"); await saved(3);
    const child = JSON.parse(await at("receipt").textContent());
    await page.locator("#searchForm button").click(); await page.locator("#results button").first().click();
    await at("preview").waitFor({state: "visible"});
    await click("logout");
    await signIn("client", child.appId, child.clientId, child.credential);
    const initial = await page.evaluate(() => document.querySelector("#editor").value);
    if (initial !== '{\n  "a": 2,\n  "region": "west",\n  "z": 1\n}' || await at("owner").isVisible())
      throw new Error("Unexpected inherited view or owner controls");
    await fill("editor",'{"z":1,"a":2,"region":"east"}'); await click("save"); await saved(4);
    await click("healthTab"); await at("checked").waitFor({state:"visible"});
    await until("health check", async () => (await at("checked").textContent()).startsWith("Checked "));
    await click("logout"); await signIn("owner", owner.appId, owner.ownerId, owner.ownerCredential);
    const stored = JSON.parse(await page.evaluate(() => document.querySelector("#editor").value));
    if (stored.clientIds.dev.region !== "west" || JSON.stringify(stored.clientIds.alice) !== '{"region":"east"}')
      throw new Error("Unexpected persisted overlays");
    complete = true;
  } finally {
    check(complete, {"registration, inheritance, client edit, history and health": passed => passed});
    await page.close();
  }
}
