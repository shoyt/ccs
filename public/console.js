import {parse, format, object} from "./json.js";

const el = id => document.getElementById(id);
const value = id => el(id).value;
const show = (id, visible) => { el(id).hidden = !visible; };
const tell = message => { el("notice").textContent = message; };
let session, template, graph, version, selected, cursor, pending, registration;
let busy = false;
function action(id, handler, event = "click") {
  el(id).addEventListener(event, async e => {
    e.preventDefault();
    if (busy) return;
    busy = true;
    try { tell(""); await handler(); }
    catch (error) { tell(error.message); }
    finally { busy = false; }
  });
}
async function request(path, body, token) {
  if (new URL(value("server")).origin !== location.origin)
    throw new Error("Connect to the selected server before sending a request.");
  const headers = {Accept: "application/json"};
  if (token) headers.Authorization = "Bearer " + token;
  if (body !== undefined) headers["Content-Type"] = "application/json";
  const response = await fetch(path, {method: body === undefined ? "GET" : "POST",
    headers, body: body === undefined ? undefined : format(body), credentials: "omit",
    redirect: "error", cache: "no-store", signal: AbortSignal.timeout(20000)});
  const data = await response.text();
  if (!response.ok) {
    let reason = response.statusText;
    try { reason = parse(data).errors[0].message; } catch {}
    throw Object.assign(new Error(response.status + " · " + reason), {status: response.status});
  }
  return path === "/metrics" ? data : parse(data);
}
const api = (route, body) => request("/api/v1/" + route, body, session?.token);
function readEditor(id, empty = false) {
  const text = value(id).trim();
  const result = !text && empty ? null : parse(text);
  el(id).value = format(result);
  return result;
}
for (const id of ["initial","editor","overlay"]) {
  el(id).addEventListener("blur", () => {
    if (value(id).trim()) { try { readEditor(id); } catch (error) { tell(error.message); } }
  });
}
function receipt(data) {
  el("receipt").textContent += (el("receipt").textContent ? "\n\n" : "") + format(data);
  show("secrets", true);
}
action("dismiss", () => { el("receipt").textContent = ""; show("secrets", false); });
el("server").value = location.hostname === "localhost" && !location.port ? "https://localhost:443" : location.origin;
action("connect", () => {
  const url = new URL(value("server"));
  if (url.protocol !== "https:" || url.username || url.password || url.search || url.hash || url.pathname !== "/")
    throw new Error("Enter an HTTPS origin with an optional port.");
  if (url.origin !== location.origin && !confirm("Open " + url.origin + " and sign in there?")) return;
  location.assign(url.origin + "/console");
});
action("logout", () => location.replace("/console"));
function tab(health) {
  show("health", health); show("config", !health);
  el("configTab").setAttribute("aria-pressed", String(!health));
  el("healthTab").setAttribute("aria-pressed", String(health));
}
action("configTab", () => tab(false));
action("healthTab", async () => { tab(true); await health(); });

async function load() {
  const owner = session.role === "owner";
  const current = await api("get", {appId: session.appId, mode: owner ? "template" : "resolved"});
  let nextGraph = null;
  if (owner) nextGraph = (await api("get", {appId: session.appId, version: current.version, mode: "inheritance"})).configuration;
  template = current.configuration;
  graph = nextGraph ?? {layers: {}, assignments: {}};
  version = current.version;
  el("editor").value = format(template);
  el("heading").textContent = owner ? "Application configuration" : "My configuration";
  el("editorLabel").textContent = owner ? "Application template JSON" : "Resolved configuration JSON";
  el("revision").textContent = session.appId + " · Version " + version;
  el("parent").replaceChildren(new Option("Application master", ""));
  if (owner) for (const name of Object.keys(template?.clientIds ?? {}).sort()) el("parent").add(new Option(name, name));
  show("login", false); show("workspace", true); show("owner", owner); show("clear", !owner); show("logout", true);
  clientForm();
}
action("loginForm", async () => {
  const role = value("role"), appId = value("appId").trim();
  const body = {appId, [role + "Id"]: value("subject"), credential: value("secret")};
  const result = await request("/api/v1/auth/token", body);
  session = {appId, role, subject: body[role + "Id"], token: result.accessToken};
  await load(); el("secret").value = "";
}, "submit");
action("register", async () => {
  const configuration = readEditor("initial");
  if (!object(configuration) || Object.hasOwn(configuration, "clientIds"))
    throw new Error("Save a master JSON object first. Create environments after signing in.");
  const signature = format(configuration);
  if (!registration || registration.signature !== signature) {
    const bytes = crypto.getRandomValues(new Uint8Array(32));
    const hex = array => Array.from(array, b => b.toString(16).padStart(2, "0")).join("");
    registration = {signature, key: crypto.randomUUID(), proof: hex(bytes),
      commitment: hex(new Uint8Array(await crypto.subtle.digest("SHA-256", bytes)))};
  }
  const result = await api("put", {configuration, idempotencyKey: registration.key, recoveryCommitment: registration.commitment});
  if (!result.ownerCredential) {
    if (registration.received) throw new Error("Master already submitted. Sign in using the issued credential.");
    const path = "operations/" + result.operationId + "/recovery/";
    const binding = {appId: result.appId, ownerId: result.ownerId, recoveryProof: registration.proof};
    const {generation} = await api(path + "status", binding);
    result.ownerCredential = (await api(path + "replace", {...binding, expectedGeneration: generation, requestId: crypto.randomUUID()})).ownerCredential;
  }
  registration.received = true;
  receipt({appId: result.appId, ownerId: result.ownerId, ownerCredential: result.ownerCredential, operationId: result.operationId});
  el("appId").value = result.appId; el("subject").value = result.ownerId; el("role").value = "owner";
  el("secret").value = result.ownerCredential;
  tell("Master submitted. Save the issued credentials, then sign in when the write completes.");
});
action("redeem", async () => {
  const result = await request("/api/v1/auth/recovery/redeem", {appId: value("appId").trim(), ownerId: value("subject"), recoveryCode: value("code")});
  el("code").value = ""; receipt({ownerCredential: result.ownerCredential, replacementRecoveryCode: result.replacementRecoveryCode});
});
action("enroll", async () => {
  if (!confirm("Replace this owner's saved recovery codes?")) return;
  const credential = value("enrollSecret"); el("enrollSecret").value = "";
  const result = await request("/api/v1/auth/recovery/enroll", {appId: session.appId, ownerId: session.subject, credential});
  receipt({recoveryCodes: result.recoveryCodes});
});

async function finishWrite() {
  let result;
  try { result = await api(pending.route, pending.body); }
  catch (error) {
    if (error.status >= 400 && error.status < 500) pending = null;
    throw error;
  }
  for (let i = 0; i < 30; i++) {
    const status = await api("operations/" + result.operationId);
    if (status.status === "completed") {
      pending = null;
      for (const item of status.credentialResults ?? []) {
        const secret = await api("credential-results/" + item.resultId);
        receipt({appId: session.appId, clientId: item.clientId, credential: secret.credential});
      }
      await load(); tell("Saved version " + status.version + "."); return;
    }
    if (["failed","conflict"].includes(status.status)) {
      pending = null; throw new Error(status.errors[0]?.message ?? status.status);
    }
    await new Promise(resolve => setTimeout(resolve, 600));
  }
  throw new Error("Write " + result.operationId + " is pending. Use Reload to check again.");
}
async function write(fields) {
  if (pending) { await finishWrite(); return; }
  pending = {route: session.role === "client" ? "client-overlay" : "put",
    body: {appId: session.appId, expectedVersion: version, idempotencyKey: crypto.randomUUID(), ...fields}};
  await finishWrite();
}
action("reload", () => pending ? finishWrite() : load());
action("save", () => {
  const configuration = readEditor("editor", session.role === "client");
  return write(session.role === "owner" ? {configuration, inheritance: object(configuration) ? graph : null} : {configuration});
});
action("clear", () => { if (confirm("Clear your local overrides and inherit from your parent?")) return write({configuration: null}); });
action("revoke", () => { if (confirm("Revoke client access to this configuration?")) return write({action: "revoke"}); });
action("reinstate", () => write({action: "reinstate"}));
function clientForm() {
  const environment = value("kind") === "environment";
  show("envLabel", environment); show("clientLabel", !environment);
  el("add").textContent = environment ? "Create Environment" : "Create client";
  let validOverlay = !environment && !value("overlay").trim();
  if (value("overlay").trim()) {
    try { const supplied = parse(value("overlay")); validOverlay = object(supplied) || supplied === null; }
    catch { validOverlay = false; }
  }
  const identity = environment ? value("environment") : value("clientName");
  el("add").disabled = !object(template) || !identity || Object.hasOwn(template.clientIds ?? {}, identity) || !validOverlay;
}
for (const id of ["kind","overlay","clientName","environment"]) el(id).addEventListener("input", clientForm);
clientForm();
action("add", async () => {
  if (!object(template)) throw new Error("Save an object master template before adding clients.");
  const environment = value("kind") === "environment";
  const name = environment ? value("environment") : value("clientName");
  if (!name || Object.hasOwn(template.clientIds ?? {}, name)) throw new Error("Choose a new client ID.");
  const overlay = readEditor("overlay", !environment);
  if (overlay !== null && !object(overlay)) throw new Error("Enter a JSON object or null.");
  const parents = {...graph.clientParents};
  if (value("parent")) Object.defineProperty(parents, name, {value: value("parent"), enumerable: true});
  await write({writeMode: "partial", configuration: {clientIds: {[name]: overlay ?? {}}},
    inheritance: {...graph, clientParents: parents}});
});
async function search(append) {
  const result = await api("history", {query: value("query"), ...(append ? {beforeVersion: cursor} : {})});
  if (!append) { el("results").replaceChildren(); show("preview", false); show("previewLabel", false); show("restore", false); }
  for (const row of result.versions) {
    const item = document.createElement("li"), button = document.createElement("button");
    button.textContent = "Version " + row.version + " · " + row.committed_at;
    button.onclick = async () => {
      try {
        const data = await api("get", {appId: session.appId, mode: "template", version: row.version});
        selected = data.version; el("preview").textContent = format(data.configuration);
        el("previewLabel").textContent = "Saved version " + selected;
        show("preview", true); show("previewLabel", true); show("restore", true);
      } catch (error) { tell(error.message); }
    };
    item.append(button); el("results").append(item); cursor = row.version;
  }
  show("more", result.versions.length === 50);
  if (!result.versions.length) tell("No matching versions.");
}
action("searchForm", () => search(false), "submit"); action("more", () => search(true));
action("restore", () => { if (confirm("Create a new version from version " + selected + "?")) return write({revertToVersion: selected}); });
async function health() {
  const list = el("signals"); list.replaceChildren();
  const signal = (label, state) => {
    const term = document.createElement("dt"), description = document.createElement("dd");
    term.textContent = label; description.textContent = state; list.append(term, description);
  };
  for (const [name,path] of [["API","live"],["Database and runtime","ready"]]) {
    try { signal(name, (await request("/health/" + path)).status); } catch (error) { signal(name, error.message); }
  }
  let metrics = "";
  if (value("metricsToken")) {
    try { metrics = await request("/metrics", undefined, value("metricsToken")); }
    catch (error) { signal("Monitoring", error.message); }
  }
  const lines = new Map(metrics.trim().split("\n").map(line => line.split(" ")));
  const ready = {};
  for (const role of ["dispatch","consume","notify","maintain"]) {
    const stamp = Number(lines.get('ccs_worker_last_ready_unixtime{role="' + role + '"}'));
    const age = Date.now() / 1000 - stamp;
    ready[role] = stamp > 0 && age >= -10 && age <= 90;
    signal(role, stamp > 0 ? (ready[role] ? "Recent heartbeat · " : "Check heartbeat · ") +
      new Date(stamp * 1000).toISOString() : "No heartbeat available");
  }
  signal("RabbitMQ", ready.dispatch && ready.consume ? "Recently connected through dispatch and consume workers" :
    "Unconfirmed · check broker and worker connectivity");
  for (const job of ["backup","verify"]) {
    const stamp = Number(lines.get('ccs_backup_last_success_unixtime{job="' + job + '"}'));
    const failed = Number(lines.get('ccs_backup_last_failure_unixtime{job="' + job + '"}'));
    signal(job, failed > (stamp || 0) ? "Last attempt failed" : stamp > 0 ? "Last success " + new Date(stamp * 1000).toISOString() : "No successful run reported");
  }
  el("checked").textContent = "Checked " + new Date().toISOString();
}
action("refresh", health);
