// End-to-end test of Personal Agent sign-in and the order lookup, against a throwaway WordPress with
// Doorman.ai and WooCommerce active, tests/e2e/fake-brain.php in mu-plugins, and the data from
// tests/e2e/setup.php. It acts as the test Personal Agent of the PAP validator kit, whose .poppy
// folder must be in the current directory, and as the site's customers in a browser.
//
//   node tests/e2e/signin.ts /path/to/pap/kit/company/validate https://www.example.test '{"orders":["12","13"],"other":"14"}'

import { createHash, randomBytes } from "node:crypto";

const [kitDir, site, fixturesJson] = process.argv.slice(2);
if (!kitDir || !site || !fixturesJson) {
    console.error("Usage: node signin.ts <validate dir> <site URL> <setup.php output>");
    process.exit(2);
}
const fixtures = JSON.parse(fixturesJson) as { orders: string[]; other: string };
const jose = await import(`${kitDir}/jose.ts`);
const { loadIdentity } = await import(`${kitDir}/identity.ts`);
const identity = await loadIdentity();
if ("missing" in identity) throw new Error(identity.missing);

let failures = 0;
let count = 0;
function check(ok: boolean, name: string, detail?: unknown): void {
    count++;
    if (!ok) failures++;
    console.log(`${ok ? "ok  " : "FAIL"} ${name}${!ok && detail !== undefined ? `\n     ${JSON.stringify(detail).slice(0, 600)}` : ""}`);
}

const b64url = (b: Buffer) => b.toString("base64url");
const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms));

async function json(url: string): Promise<any> {
    return (await fetch(url)).json();
}

// ---------------------------------------------------------------- discovery

const poppy = await json(`${site}/.well-known/poppy.json`);
const resource = await json(`${site}/.well-known/oauth-protected-resource`);
const issuer: string = resource.authorization_servers[0];
const meta = await json(`${issuer}/.well-known/oauth-authorization-server`);
const endpoint: string = poppy.agent.protocols[0].endpoint;
check(meta.issuer === issuer && meta.protected_resources.includes(`https://${poppy.organization.domain}`), "the issuer's metadata names the site");
check(JSON.stringify(Object.keys(poppy.auth.scopes).sort()) === '["account:read","orders:read"]', "poppy.json offers account:read and orders:read", poppy.auth);

// ---------------------------------------------------------------- the Personal Agent

async function assertion(): Promise<string> {
    const iat = jose.nowSeconds();
    return jose.signJwt(
        { alg: "ES256", typ: "JWT", kid: identity.rootKey.publicJwk.kid },
        { iss: identity.clientId, sub: identity.clientId, aud: issuer, iat, exp: iat + 60, jti: jose.randomId(16) },
        identity.rootKey.privateKey,
    );
}

async function oauth(url: string, params: Record<string, string>): Promise<{ status: number; body: any }> {
    const form = new URLSearchParams({
        ...params,
        client_id: identity.clientId,
        client_assertion_type: "urn:ietf:params:oauth:client-assertion-type:jwt-bearer",
        client_assertion: await assertion(),
    });
    const res = await fetch(url, { method: "POST", headers: { "Content-Type": "application/x-www-form-urlencoded" }, body: form });
    const text = await res.text();
    let body: any = text;
    try {
        body = JSON.parse(text);
    } catch {}
    return { status: res.status, body };
}

// One Session per User ID (spec 5.2).
const sids = new Map<string, string>();
async function poppyRequest(
    method: string,
    url: string,
    sub: string,
    token?: string,
    body?: unknown,
): Promise<{ status: number; body: any; headers: Headers }> {
    const headers: Record<string, string> = {
        Accept: "application/json",
        "Poppy-Version": "1.0",
        "Poppy-Session": await jose.signSessionJwt({
            key: identity.key,
            delegation: identity.delegation,
            iss: identity.clientId,
            aud: issuer,
            sid: sids.get(sub) ?? (sids.set(sub, jose.randomId(16)), sids.get(sub)!),
            sub,
            method,
            url,
            accessToken: token,
        }),
    };
    if (token) headers.Authorization = `Bearer ${token}`;
    if (body !== undefined) headers["Content-Type"] = "application/json";
    const res = await fetch(url, { method, headers, body: body === undefined ? undefined : JSON.stringify(body) });
    const text = await res.text();
    let parsed: any = text;
    try {
        parsed = JSON.parse(text);
    } catch {}
    return { status: res.status, body: parsed, headers: res.headers };
}

function message(text: string) {
    return { id: `req_${jose.randomId(12)}`, message: { id: `msg_${jose.randomId(12)}`, author: { type: "agent" }, text } };
}

async function companyText(convo: string, sub: string, token?: string): Promise<{ text: string; events: any[] }> {
    const res = await poppyRequest("GET", `${endpoint}/${convo}/events?wait=10`, sub, token);
    const events: any[] = res.body.events ?? [];
    const text = events
        .filter((e) => e.type === "message" && e.message?.role === "company")
        .map((e) => e.message.text)
        .join("\n");
    return { text, events };
}

// ---------------------------------------------------------------- the customer's browser

class Browser {
    cookies = new Map<string, string>();
    async go(url: string, init: RequestInit = {}): Promise<Response> {
        const headers = new Headers(init.headers);
        headers.set("Cookie", [...this.cookies].map(([k, v]) => `${k}=${v}`).join("; "));
        const res = await fetch(url, { ...init, headers, redirect: "manual" });
        for (const c of res.headers.getSetCookie()) {
            const [pair] = c.split(";");
            const i = pair.indexOf("=");
            this.cookies.set(pair.slice(0, i), pair.slice(i + 1));
        }
        return res;
    }
    async login(user: string, pass: string): Promise<boolean> {
        this.cookies.set("wordpress_test_cookie", "WP%20Cookie%20check");
        const res = await this.go(`${site}/wp-login.php`, {
            method: "POST",
            headers: { "Content-Type": "application/x-www-form-urlencoded" },
            body: new URLSearchParams({ log: user, pwd: pass, testcookie: "1" }),
        });
        return res.status === 302 && [...this.cookies.keys()].some((k) => k.startsWith("wordpress_logged_in_"));
    }
    async post(url: string, form: Record<string, string | string[]>): Promise<Response> {
        const body = new URLSearchParams();
        for (const [k, v] of Object.entries(form)) for (const one of [v].flat()) body.append(k, one);
        return this.go(url, { method: "POST", headers: { "Content-Type": "application/x-www-form-urlencoded" }, body });
    }
}

function field(html: string, name: string): string {
    const m = new RegExp(`name="${name.replace(/[[\]]/g, "\\$&")}" value="([^"]*)"`).exec(html);
    return m ? m[1] : "";
}

// ---------------------------------------------------------------- Direct Sign-In (spec 4.2)

const ana = new Browser();
check(await ana.login("e2e_ana", "e2e-e2e_ana-pass"), "Ana signs in to the site");

function authorizeUrl(extra: Record<string, string> = {}) {
    const verifier = b64url(randomBytes(32));
    const state = jose.randomId(8);
    const params = new URLSearchParams({
        response_type: "code",
        client_id: identity.clientId,
        redirect_uri: identity.redirectUri,
        scope: "account:read orders:read",
        state,
        code_challenge: b64url(createHash("sha256").update(verifier).digest()),
        code_challenge_method: "S256",
        prompt: "consent",
        ...extra,
    });
    return { url: `${meta.authorization_endpoint}?${params}`, verifier, state };
}

{
    const res = await new Browser().go(authorizeUrl().url);
    const next = res.headers.get("location") ?? "";
    const login = await new Browser().go(next);
    check(res.status === 302 && login.status === 302 && (login.headers.get("location") ?? "").includes("wp-login.php"), "a signed-out visitor is sent to the login page first");
}
{
    const res = await ana.go(authorizeUrl({ redirect_uri: "https://evil.example/cb" }).url);
    check(res.status === 400 && !res.headers.get("location"), "an unregistered redirect_uri gets an error page, not a redirect");
}
{
    const { url } = authorizeUrl({ code_challenge_method: "plain" });
    const res = await ana.go(url);
    const loc = new URL(res.headers.get("location") ?? "https://x/");
    check(loc.searchParams.get("error") === "invalid_request" && loc.searchParams.get("iss") === issuer, "a request without S256 PKCE is sent back with invalid_request and iss");
}
{
    const { url } = authorizeUrl({ scope: "orders:write" });
    const loc = new URL((await ana.go(url)).headers.get("location") ?? "https://x/");
    check(loc.searchParams.get("error") === "invalid_scope", "an unknown scope is sent back with invalid_scope");
}

async function consentPage(browser: Browser, url: string): Promise<{ action: string; html: string }> {
    const first = await browser.go(url);
    const next = first.headers.get("location") ?? url;
    const page = await browser.go(next);
    return { action: next.split("?")[0], html: await page.text() };
}

// Declining.
{
    const { url, state } = authorizeUrl();
    const { action, html } = await consentPage(ana, url);
    check(html.includes("Poppy validator (test)") && html.includes("agent.test") && html.includes("ana@example.test"), "the consent page names the agent, its domain, and the account");
    const res = await ana.post(action, { _wpnonce: field(html, "_wpnonce"), request: field(html, "request"), decision: "deny" });
    const loc = new URL(res.headers.get("location") ?? "https://x/");
    check(loc.searchParams.get("error") === "access_denied" && loc.searchParams.get("state") === state && loc.searchParams.get("iss") === issuer, "Don't allow sends access_denied with state and iss");
}

// Approving.
let anaTokens: any;
{
    const { url, state, verifier } = authorizeUrl();
    const { action, html } = await consentPage(ana, url);
    const res = await ana.post(action, {
        _wpnonce: field(html, "_wpnonce"),
        request: field(html, "request"),
        decision: "allow",
        "scopes[]": ["account:read", "orders:read"],
    });
    const loc = new URL(res.headers.get("location") ?? "https://x/");
    const code = loc.searchParams.get("code") ?? "";
    check(loc.origin + loc.pathname === identity.redirectUri && code !== "" && loc.searchParams.get("state") === state && loc.searchParams.get("iss") === issuer, "Allow sends a code back with state and iss", loc.href);

    const again = await ana.post(action, { _wpnonce: field(html, "_wpnonce"), request: field(html, "request"), decision: "allow", "scopes[]": "orders:read" });
    check(again.status === 400, "the same consent form can't be sent twice");

    const bad = await oauth(meta.token_endpoint, { grant_type: "authorization_code", code, redirect_uri: identity.redirectUri, code_verifier: b64url(randomBytes(32)) });
    check(bad.status === 400 && bad.body.error === "invalid_grant", "a wrong code_verifier gets invalid_grant", bad);

    const tok = await oauth(meta.token_endpoint, { grant_type: "authorization_code", code, redirect_uri: identity.redirectUri, code_verifier: verifier });
    anaTokens = tok.body;
    check(tok.status === 200 && tok.body.token_type === "Bearer" && tok.body.refresh_token && tok.body.scope === "account:read orders:read", "the code gets an access token, a refresh token, and both scopes", tok);
}

// ---------------------------------------------------------------- signed-in conversation (spec 8.2)

const anaSub = `usr_${jose.randomId(16)}`;
const bobSub = `usr_${jose.randomId(16)}`;
let anaConvo = "";
{
    const res = await poppyRequest("POST", endpoint, anaSub, anaTokens.access_token, message(`Where is my order ${fixtures.orders[0]}?`));
    anaConvo = res.body.conversation_id ?? "";
    check(res.status === 201 || res.status === 202 || res.status === 200, "a signed-in conversation starts", res.body);
    const { text } = await companyText(anaConvo, anaSub, anaTokens.access_token);
    check(text.includes(`Order #${fixtures.orders[0]}`) && text.includes(`Order #${fixtures.orders[1]}`), "the assistant sees Ana's orders", text);
    check(text.includes("6A12345678901") && text.includes("colissimo"), "with the tracking number", text);
    check(text.includes("Your parcel left our warehouse."), "and the note sent to her", text);
    check(!text.includes(`Order #${fixtures.other}`), "and never another customer's order", text);
    check(text.includes("ana@example.test"), "and her account details", text);
}
{
    const res = await poppyRequest("GET", `${endpoint}/${anaConvo}/events`, anaSub);
    check(
        res.status === 401 && res.body.error === "insufficient_scope" && /scope="/.test(res.headers.get("www-authenticate") ?? ""),
        "the same conversation, signed out, gets a sign-in challenge",
        { status: res.status, body: res.body },
    );
}
{
    const res = await poppyRequest("GET", `${endpoint}/${anaConvo}/events`, anaSub, "dat_invented");
    check(res.status === 401 && /invalid_token/.test(res.headers.get("www-authenticate") ?? ""), "an invented token gets invalid_token", res.body);
}
{
    const res = await poppyRequest("GET", `${endpoint}/${anaConvo}/events`, anaSub, anaTokens.access_token, undefined);
    check(res.status === 200, "the token works again on the next request");
}

// ---------------------------------------------------------------- sign-in during a conversation (8.11)

{
    const res = await poppyRequest("POST", endpoint, bobSub, undefined, message("What's the status of my order?"));
    const { text, events } = await companyText(res.body.conversation_id, bobSub);
    const auth = events.find((e) => e.type === "authorization");
    check(!text.includes("[[") && text.includes("I need to see your orders"), "a signed-out question about an order gets a plain answer", text);
    check(auth?.error === "insufficient_scope" && auth?.scope === "orders:read", "and an authorization event asking for orders:read", auth);
}

// ---------------------------------------------------------------- Device Sign-In (spec 4.3)

const bob = new Browser();
check(await bob.login("e2e_bob", "e2e-e2e_bob-pass"), "Bob signs in to the site");
let bobTokens: any;
{
    const start = await oauth(meta.device_authorization_endpoint, { scope: "orders:read" });
    const d = start.body;
    check(start.status === 200 && /^[A-Z]{4}-[A-Z]{4}$/.test(d.user_code) && new URL(d.verification_uri).host === poppy.organization.domain, "device authorization gives a code and a link on the site", d);

    const page = await bob.go(d.verification_uri_complete);
    const html = await page.text();
    check(page.status === 200 && field(html, "user_code") === d.user_code, "the link prefills the code");
    const pending = await oauth(meta.token_endpoint, { grant_type: "urn:ietf:params:oauth:grant-type:device_code", device_code: d.device_code });
    check(pending.body.error === "authorization_pending", "opening the link doesn't approve anything", pending.body);
    const fast = await oauth(meta.token_endpoint, { grant_type: "urn:ietf:params:oauth:grant-type:device_code", device_code: d.device_code });
    check(fast.body.error === "slow_down", "polling too fast gets slow_down", fast.body);

    const wrong = await bob.post(d.verification_uri, { _wpnonce: field(html, "_wpnonce"), step: "code", user_code: "BBBB-BBBB" });
    check((await wrong.text()).includes("isn"), "a wrong code is refused");

    const consent = await bob.post(d.verification_uri, { _wpnonce: field(html, "_wpnonce"), step: "code", user_code: d.user_code.toLowerCase().replace("-", "") });
    const chtml = await consent.text();
    check(chtml.includes("Poppy validator (test)") && chtml.includes("bob@example.test"), "the code shows the consent page, any case, with or without the dash");
    const done = await bob.post(d.verification_uri, { _wpnonce: field(chtml, "_wpnonce"), request: field(chtml, "request"), decision: "allow", "scopes[]": "orders:read" });
    check((await done.text()).includes("Connected"), "Allow connects the agent");

    await sleep(10_500);
    const tok = await oauth(meta.token_endpoint, { grant_type: "urn:ietf:params:oauth:grant-type:device_code", device_code: d.device_code });
    bobTokens = tok.body;
    check(tok.status === 200 && tok.body.scope === "orders:read", "the next poll gets the tokens", tok.body);
    const reuse = await oauth(meta.token_endpoint, { grant_type: "urn:ietf:params:oauth:grant-type:device_code", device_code: d.device_code });
    check(reuse.body.error === "invalid_grant", "the device code works once", reuse.body);
}
{
    const res = await poppyRequest("GET", `${endpoint}/${anaConvo}/events`, bobSub, bobTokens.access_token);
    check(res.status === 404 && res.body.error === "conversation_not_found", "Bob's token can't read Ana's conversation", res.body);
}
{
    const res = await poppyRequest("POST", endpoint, bobSub, bobTokens.access_token, message("Where is my order?"));
    const { text } = await companyText(res.body.conversation_id, bobSub, bobTokens.access_token);
    check(text.includes(`Order #${fixtures.other}`) && !text.includes(`Order #${fixtures.orders[0]}`) && !text.includes("bob@example.test"), "Bob sees only his order, and not his email without account:read", text);
}

// ---------------------------------------------------------------- refresh, revoke, disconnect

{
    const r = await oauth(meta.token_endpoint, { grant_type: "refresh_token", refresh_token: anaTokens.refresh_token, scope: "orders:read" });
    check(r.status === 200 && r.body.scope === "orders:read", "a refresh can ask for fewer scopes", r.body);
    const wider = await oauth(meta.token_endpoint, { grant_type: "refresh_token", refresh_token: bobTokens.refresh_token, scope: "account:read" });
    check(wider.body.error === "invalid_scope", "but not more", wider.body);
    const target = await oauth(meta.token_endpoint, { grant_type: "refresh_token", refresh_token: anaTokens.refresh_token, resource: "https://other.example" });
    check(target.body.error === "invalid_target", "a resource the site doesn't serve gets invalid_target", target.body);
}
{
    const rev = await oauth(meta.revocation_endpoint, { token: bobTokens.refresh_token, token_type_hint: "refresh_token" });
    check(rev.status === 200, "revoking a refresh token succeeds");
    const after = await oauth(meta.token_endpoint, { grant_type: "refresh_token", refresh_token: bobTokens.refresh_token });
    check(after.body.error === "invalid_grant", "and it no longer refreshes", after.body);
    const res = await poppyRequest("GET", endpoint.replace(/\/conversations$/, "/conversations/cnv_x/events"), bobSub, bobTokens.access_token);
    check(res.status === 401, "and its access tokens stop working", res.body);
}
{
    const page = await ana.go(`${site}/doorman-ai/connections`);
    const html = await page.text();
    check(html.includes("Poppy validator (test)"), "Ana's connections page lists the agent");
    const grant = field(html, "grant");
    const res = await ana.post(`${site}/doorman-ai/connections`, { _wpnonce: field(html, "_wpnonce"), grant });
    check((await res.text()).includes("Disconnected"), "and she can disconnect it");
    const after = await oauth(meta.token_endpoint, { grant_type: "refresh_token", refresh_token: anaTokens.refresh_token });
    check(after.body.error === "invalid_grant", "after which its refresh token stops working", after.body);
}

console.log(`${count} checks, ${failures} failed`);
process.exit(failures ? 1 : 0);
