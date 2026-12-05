# Discovery on hosted site builders (draft, not published)

Status: private draft for DooRMaN.ai. Not sent to the Personal Agent Protocol project.

## The problem

A Personal Agent finds a Company's agent at `https://{domain}/.well-known/poppy.json`. Hosted site
builders such as Wix, Squarespace and Webflow serve every path on the site's domain themselves, so
a site's owner can't put a file at that path, and a provider like DooRMaN.ai can't answer it.

## What works today

PAP 1.0 lets discovery follow redirects to another host, provided the final URL is still
`/.well-known/poppy.json` and the document's `organization.domain` equals the final host. So:

1. The provider serves the agent on a subdomain the owner points to it, for example
   `agent.lenas-matches.com` (a CNAME).
2. The site builder redirects `https://www.lenas-matches.com/.well-known/poppy.json` with a 301 to
   `https://agent.lenas-matches.com/.well-known/poppy.json`.

This needs nothing new from the protocol. Two gaps remain:

- **Builders may not allow the redirect.** Wix's URL Redirect Manager is meant for page paths, and
  may refuse a source path that starts with `/.well-known/`. This has to be tested per builder.
- **The brand becomes the subdomain.** `organization.domain` is `agent.lenas-matches.com`, so a
  Personal Agent shows and remembers the subdomain, not `lenas-matches.com`. Nothing in the
  document proves the subdomain speaks for the site the person typed, beyond the redirect itself.

## Options for a protocol change

### A. Allow the domain to be a parent of the final host

Let `organization.domain` be the final host or a registrable parent of it, when the redirect came
from that parent. `agent.lenas-matches.com` could then name `lenas-matches.com`. Small change, but
weaker: anyone who controls any subdomain could claim the parent, and builders that host many
customers on one parent domain (`*.wixsite.com`) would need a public-suffix check.

### B. A delegation record in DNS

The owner adds a TXT record that names the host holding the document:

```
_poppy.lenas-matches.com.  TXT  "v=poppy1; host=agent.lenas-matches.com"
```

A Personal Agent that gets no document at the usual path (or gets an HTML page, as Wix returns)
looks up `_poppy.{domain}` and fetches `https://{host}/.well-known/poppy.json`. The document may
then name `lenas-matches.com` as its domain, because DNS control proves the owner delegated it.
Works on every builder, since owners can always edit DNS, even when the builder holds it. Costs one
DNS lookup per discovery miss, and Personal Agents running in browsers can't query TXT records
directly.

### C. A link in the home page

The home page declares the document's location in its head:

```html
<link rel="poppy" href="https://agent.lenas-matches.com/.well-known/poppy.json">
```

Every builder lets owners add head code, so this is the easiest for them. But it means fetching
and parsing HTML on a discovery miss, and a page's head can be changed by anything that can inject
scripts or by a compromised theme, so it proves less than DNS.

## Recommendation

Keep the redirect as the way that works now. Propose B as the delegation mechanism, with C as an
optional hint a Personal Agent may follow only when B also confirms it. Both let the document name
the brand's own domain.

Related open items for the same proposal: opening hours and live-person availability, and choosing
channels (chat, voice, handoff) the way SDP negotiates media.
