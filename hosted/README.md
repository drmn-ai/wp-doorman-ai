# Doorman.ai hosted

Doorman.ai for sites that can't run a WordPress plugin, such as Wix. It runs the same assistant as
the plugin (chat widget, Grok Voice widget and the Personal Agent Protocol endpoint) as one service
on Vercel, and the site loads the widget with one line of script.

The first site is Lena's Matches (www.lenas-matches.com), served at `agent.lenas-matches.com`.

![The widget answering on a page](docs/screenshots/3-chat-reply.png)

## How it fits together

- **The site** keeps its own domain and pages. One script tag in Wix's Custom Code adds the widget.
- **This service** answers on a subdomain the site's owner points here (`agent.lenas-matches.com`).
  It reads the site's pages from its sitemap, answers visitors and Personal Agents from them, and
  serves `/.well-known/poppy.json` for that subdomain.
- **Discovery.** Personal Agents look for `https://www.lenas-matches.com/.well-known/poppy.json`. Wix
  can't serve that file, so a Wix 301 redirect sends it to the subdomain. The protocol allows a
  redirect to another host, as long as the final URL keeps the exact path, and the document names
  the final host as its domain. See [docs/wix-discovery.md](docs/wix-discovery.md).

Same behavior as plugin 0.3.1: replies are capped in length, Grok runs at low reasoning effort,
and the protocol validator's test messages get a fixed answer with no AI call. Account sign-in and
order lookup are not part of this version.

One service can answer for several sites. Each gets an entry in `src/sites.ts` and its own
subdomain, and its data is kept apart by site id.

## Set up

Each step below changes an account or a live site, so it's the owner's to do.

1. **Vercel project.** In team R-No, import the `arnaudbud/wp-doorman-ai` repository as a new
   project with **Root Directory** `hosted`. Leave the framework as Other; `vercel.json` sets the
   rest.
2. **Database.** Add a Neon Postgres database from the Vercel Marketplace and connect it to the
   project. It sets `DATABASE_URL`. The service creates its tables on the first request.
3. **Environment variables** (Production):
   - `XAI_API_KEY`: the xAI key that pays for replies and voice calls.
   - `VISITOR_SALT`: any long random string. Rate limits use it so visitors' IP addresses are
     never stored.
   - `DOORMAN_ALIASES` (optional): JSON that maps extra hosts to a site, to try a deployment on its
     `.vercel.app` address, for example `{"doorman-hosted.vercel.app":"lenas-matches"}`.
4. **Domain.** Add `agent.lenas-matches.com` to the Vercel project, then add the CNAME record that
   Vercel shows at the DNS provider for lenas-matches.com (Wix's DNS settings if Wix holds the
   domain).
5. **Redirect for Personal Agents.** In Wix, Settings > SEO > URL Redirect Manager, add a 301 from
   `/.well-known/poppy.json` to `https://agent.lenas-matches.com/.well-known/poppy.json`. Check it
   with `curl -sI https://www.lenas-matches.com/.well-known/poppy.json`: it should answer 301 with
   that `Location`. Wix may refuse a path that starts with a dot. If so, the widget still works and
   only discovery waits; see [docs/wix-discovery.md](docs/wix-discovery.md).
6. **Widget.** In Wix, Settings > Custom Code > Add Custom Code, paste the snippet below, apply it
   to all pages, place it at the end of the body, and publish.
7. **Pages.** The service reads the site's pages on its first request, and again every day at
   10:17 UTC. To read them now from a computer: `DATABASE_URL=... npm run crawl`.

### Wix snippet

```html
<script src="https://agent.lenas-matches.com/embed.js" defer></script>
```

The widget only answers pages listed in the site's `origins` (`https://www.lenas-matches.com` and
`https://lenas-matches.com`), so it can't be embedded elsewhere.

## Limits that protect the AI bill

Set per site in `src/sites.ts`:

- 500 replies a day across chat and Personal Agents, then a polite "try tomorrow".
- 40 voice calls a day, 5 minutes each.
- Per visitor: 20 chat messages per 5 minutes, 4 voice calls per 10 minutes, 40 searches per
  10 minutes.
- Per Personal Agent: 300 requests a minute.

## Run it locally

Needs Node 22.18 or later and a Postgres database.

```sh
npm ci
npm test                      # TEST_DATABASE_URL, default postgres://doorman:doorman@localhost:5432/doorman_test
npm run typecheck
DATABASE_URL=... DOORMAN_DOMAIN=localhost:8443 TLS_CERT=... TLS_KEY=... npm run dev
```

`DOORMAN_AI_BASE_URL` points the service at a stand-in AI provider for testing. After changing the
widget in `../assets`, run `npm run sync-assets` to copy it into `public/assets`.

### Protocol validator

The validator from `~/Github/pap` checks the endpoint the same way as for the plugin:

```sh
cd ~/Github/poppy-run && node ~/Github/pap/kit/company/validate/index.ts check https://www.lenas-matches.com
```

Run locally against this service, it passed with no failures: Foundation 38 passed, Interfaces 39
passed, Extensions 1 passed. The skipped checks are features not built yet (sign-in, APIs and MCP,
tasks, streaming).

## Demo

![Opening the widget and asking about prices](docs/screenshots/demo.gif)

Recorded against a local copy of the service with a stand-in AI, on a test page that holds only the
snippet above. The reply comes from the site's services page.
