# WooCommerce order lookup

With WooCommerce, Doorman.ai lets a customer connect their personal AI agent to their account on your shop. The agent can then ask your assistant about that customer's own orders: status, items, totals, shipping, and tracking.

It only looks things up. Agents can't place, change, cancel, refund, or return orders.

This guide describes version 0.3.10. Install the plugin first: see [Installing Doorman.ai](install.md). Signed-in order lookup, guest order lookup, and add to cart are capabilities: see [Capabilities](capabilities.md).

## How it works, in short

1. A customer asks their AI agent something like "Where is my order from last week?"
2. The agent asks your site. Your assistant sees it can't answer without the customer's account, says so, and asks the agent to sign in.
3. The agent sends the customer to a page on your site. The customer signs in to your shop as usual, sees which agent is asking and what it will see, and chooses **Allow** or **Don't allow**.
4. The customer gets an email confirming the connection.
5. The agent asks again, signed in. Your assistant now reads that customer's orders and answers.
6. The customer can disconnect the agent at any time from **My Account → AI agents**.

## Requirements

- Doorman.ai installed, with the Status checklist green: HTTPS, permalinks, discovery file, AI provider, and database. If you use voice, an xAI setup that is ready has no Voice row; a Deepgram setup shows a Voice row that should be green. See [Installing Doorman.ai](install.md).
- WooCommerce active.
- **Account sign-in** ticked under **Settings → Doorman.ai → For personal AI agents**. It is on by default.
- **Signed-in order lookup** on under **Settings → Doorman.ai → Capabilities**. It is on by default when WooCommerce is active. Turning it off removes `orders:read` and leaves account sign-in on.
- Customers with accounts on your shop. Orders placed as a guest are not visible to a signed-in agent, even with the same email address. A visitor in the chat or on a voice call (xAI or Deepgram) can check one order with **Deeper WooCommerce**, by giving its number and billing email. See [Which orders are visible](#which-orders-are-visible).
- Your site can send email. WordPress sends each customer an email when an agent is connected. If your shop's other emails arrive, these will too.

There is nothing else to install. When WooCommerce is active, signed-in order lookup and Deeper WooCommerce turn on by themselves. You can switch either one off under Capabilities.

## What changes on your site

With Account sign-in on and WooCommerce active:

- **Your discovery file** (`/.well-known/poppy.json`) tells agents they can sign in, and offers two kinds of access:
  - **account:read**: the name and email address of the customer's account.
  - **orders:read**: the customer's own orders. Offered only while WooCommerce is active.
- **The default description** agents read becomes: "Questions about *your site name*: its content, products, and services, and, once signed in, the status of your orders. It looks things up only and cannot change or place orders." Your own text in **What the assistant can help with** replaces it.
- **Three new pages**, outside your theme, in your site's color:
  - `/doorman-ai/authorize`: where an agent sends the customer to connect it.
  - `/doorman-ai/device`: where the customer types a short code their agent shows them.
  - `/doorman-ai/connections`: where the customer sees and disconnects their connected agents.
- **An AI agents link** in WooCommerce's **My Account** menu, just before **Log out**, and on each user's WordPress profile page. Both go to `/doorman-ai/connections`.

Without WooCommerce, sign-in still works but only **account:read** is offered: the assistant can answer questions about the account's name and email address, and nothing about orders.

## What the customer sees

### Connecting from the agent (Direct Sign-In)

The agent opens `/doorman-ai/authorize` in the customer's browser.

1. If the customer isn't signed in to your shop, WordPress's usual login page comes first, then brings them back.
2. The consent page shows the agent's name and domain, the account it will connect to, and a checkbox for each kind of access it asked for. The customer can untick any of them.
3. The page says the agent can only look things up and can be disconnected at any time. It also warns: "Only allow this if you started the sign-in yourself, from your own AI agent. If someone sent you this link or code, choose Don't allow."
4. The customer chooses **Allow** or **Don't allow**, and the browser goes back to the agent.

The consent page has a **Not you?** link that signs out, for a shared computer.

### Connecting with a code (Device Sign-In)

For an agent that can't open a browser, such as a voice assistant or a chat app, the agent shows the customer a code like `BCDF-GHJK` and the address `/doorman-ai/device`.

1. The customer opens that page, signs in to your shop if needed, and types the code. An agent can also give a link with the code already filled in.
2. The same consent page appears. They choose **Allow** or **Don't allow**.
3. A confirmation page tells them to go back to their agent.

A code works for 10 minutes. After 10 wrong codes on one account, or 20 from one address, the page asks the customer to wait 15 minutes.

### The confirmation email

After each connection, the customer gets an email titled "An AI agent was connected to your *site name* account". It names the agent and its domain, lists what it can see, says it can't change the account or orders, and links to `/doorman-ai/connections` in case it wasn't them.

### Disconnecting

At `/doorman-ai/connections` (or **My Account → AI agents**), the customer sees each connected agent, when it was connected, when it was last used, and what it can see. **Disconnect** cuts it off: the agent can no longer see the account.

Deleting a WordPress user also disconnects all of their agents.

## What the assistant can see

When a signed-in agent asks a question, the assistant is given, for that customer only:

**With account:read**
- Display name, first and last name, email address, and the date the account was created.

**With orders:read**
- The 50 most recent orders, newest first. Draft orders still in checkout are left out.
- For the 10 most recent, the full details:
  - order number and date placed
  - status
  - total and currency, any amount refunded, and the payment method's name
  - items and quantities (up to 20 items, then a count of the rest)
  - shipping method, city, and country
  - tracking numbers, from WooCommerce Shipment Tracking, Advanced Shipment Tracking, AfterShip, YITH Order Tracking, or the plain `_tracking_number` / `_tracking_provider` fields
  - the date it was completed
  - the three most recent notes you sent the customer about this order
  - the link to the order's page in My Account
- For the other 40, one line each: number, date, status, and total.
- Full details for any order the question names by number, even an older one beyond the 50, as long as it belongs to this customer. Up to five such orders per question. Shops using a sequential order number plugin are covered, through the same lookup WooCommerce's order tracking form uses.

Dates are in your site's time zone. This information goes to your AI provider with the question, so the assistant can answer. It isn't shown to anyone else, and the assistant is told to treat it as private to that customer.

### Which orders are visible

Only orders attached to the customer's account. Guest orders placed with the same email address are left out on purpose: WooCommerce doesn't confirm that an account's email address belongs to the person who holds it, so matching on email could show one person's orders to another.

A conversation that used an account stays with that account. If an agent tries to continue it without signing in, it's asked to sign in again. If it tries with a different account, the site answers as if the conversation didn't exist.

## What the assistant can't do

A signed-in agent can't place, change, cancel, refund, return, or reorder anything, or change the customer's account or addresses. When a customer wants one of those, the assistant points them to the right page, such as the order's page in My Account, or to your contact details.

Those agent actions aren't built. In the website chat and on a voice call, **Deeper WooCommerce** can look up a live price and show an add-to-cart button the visitor clicks. That does not place the order by itself.

## What leaves your site

For a customer who connected an agent, each reply to that agent is written with the customer's name, email address, and orders (as listed above), sent to the chat provider you configured (xAI at `https://api.x.ai/v1` by default) together with the question. That account context is sent only for a customer who connected an agent.

A visitor who is not signed in can still check one order in the chat or on a voice call, with **Deeper WooCommerce**, when they give its number and the billing email. A successful check sends a limited summary to the provider that is answering: the items, total, shipping summary, and tracking. It does not include the billing email, phone, or street address. On a voice call that summary goes to xAI or to Deepgram, whichever Voice provider is selected.

Voice audio is separate from signed-in lookup. With Voice provider **xAI**, the visitor's browser sends microphone audio to xAI. With **Deepgram**, your server mints a short-lived token at `https://api.deepgram.com/v1/auth/grant` and the browser sends audio to the Voice Agent WebSocket for the region you picked. The Deepgram API key stays on the server (`DOORMAN_AI_DEEPGRAM_API_KEY`, or the settings field, which is masked on screen and stored as entered).

Consider mentioning this in your shop's privacy policy, which WordPress manages under **Settings → Privacy**.

## Turning it off

- **Untick Account sign-in** to stop new connections. Agents already connected keep working until the customer disconnects them.
- **Turn off Signed-in order lookup** under **Settings → Doorman.ai → Capabilities**. Account sign-in stays on, and `orders:read` is no longer offered. This is on by default while WooCommerce is active, which is the same behavior as before the capability existed.
- **Block an agent** by adding its host to **Blocked agents**. Its requests are refused.
- **Deactivating WooCommerce** removes order access: connected agents keep only account:read.

Guest orders are still hidden from a signed-in agent. A separate capability, **Deeper WooCommerce**, lets a visitor in the chat or on a voice call (xAI or Deepgram) check one order by giving its number and the billing email. Both have to match. A wrong email looks the same as an unknown order. That check does not use the account connection above. The same capability looks up live price, sale price, stock, and variations, and shows a one-click add-to-cart button. See [Capabilities](capabilities.md).

**Lead capture and human handoff** is a third capability, on by default. It is not a live transfer to a person. When the assistant cannot answer, or a visitor asks for a person, a quote, or a follow-up, it collects a name, an email, and a short summary, and sends them only after the visitor confirms.

## For developers

### Changing what's offered

| Filter | Use it to |
|---|---|
| `doorman_ai_scopes` | Add, remove, or reword the kinds of access offered. Each has a `description` shown to the customer, `changes` (`none`), and `personal_data`. |
| `doorman_ai_account_facts` | Change the account text the assistant receives. Arguments: the text, the user ID, the granted scopes, and the question. The result is cut at 16,000 characters. |
| `doorman_ai_signin_email` | Change or suppress the connection email. Return an empty `message` to send nothing. |
| `doorman_ai_poppy_json` | Change the discovery file. |

For example, to stop offering order access while keeping sign-in:

```php
add_filter( 'doorman_ai_scopes', function ( $scopes ) {
	unset( $scopes['orders:read'] );
	return $scopes;
} );
```

### For personal agent developers

Sign-in follows the Personal Agent Protocol 1.0, section 4. The site publishes its OAuth metadata at `/.well-known/oauth-protected-resource` and `/.well-known/oauth-authorization-server`.

| | |
|---|---|
| Issuer and resource | `https://{organization.domain}` |
| Authorization endpoint | `https://{domain}/doorman-ai/authorize` |
| Device authorization endpoint | `https://{domain}/wp-json/doorman-ai/v1/oauth/device_authorization` |
| Token endpoint | `https://{domain}/wp-json/doorman-ai/v1/oauth/token` |
| Revocation endpoint | `https://{domain}/wp-json/doorman-ai/v1/oauth/revoke` |
| Grants | `authorization_code`, `urn:ietf:params:oauth:grant-type:device_code`, `refresh_token` |
| Client authentication | `private_key_jwt`, signed ES256 or PS384, with the agent's `client_id` as its agent.json URL |
| PKCE | Required, `S256` |
| Pushed authorization requests | Not supported |
| Scopes | `account:read`, and `orders:read` with WooCommerce |

- **Redirect URIs.** For Direct Sign-In, the agent's `agent.json` must list the `redirect_uri` it sends: an HTTPS address on the agent's own domain, or a loopback address for an app on the user's computer. An unlisted return address gets an error page on your site, and the customer is never sent back. Your site keeps an agent's `agent.json` for up to 10 minutes, so a fix to it can take that long to be seen. Device Sign-In needs no redirect URI.
- **Lifetimes.** Access tokens last 15 minutes. Refresh tokens last until the customer disconnects the agent or the agent revokes them. Authorization codes last 5 minutes. Device codes last 10 minutes, polled every 5 seconds at most (`slow_down` adds 5 seconds).
- **Asking for sign-in.** When a question needs the account, the assistant's reply says so and the conversation gets an `authorization` event with `error: insufficient_scope` and the `scope` needed. Continue the conversation with `Authorization: Bearer <access token>`.
- **Rate limits.** The OAuth endpoints allow 600 requests per 5 minutes from one address. The conversation endpoint allows 300 requests per minute per agent.

## Troubleshooting

### "This sign-in link doesn't work"

Shown on `/doorman-ai/authorize` when the agent can't be verified, is on your **Blocked agents** list, or sent a return address its `agent.json` doesn't list. The customer isn't sent back to the agent. The agent's developer needs to fix it; a test agent often lacks `redirect_uris`. After a fix, allow up to 10 minutes for your site to fetch the new `agent.json`.

### "This sign-in has expired"

The consent page was left open more than 10 minutes, or the code expired. The customer starts again from their agent.

### The customer didn't get the email

Check that your site sends other WordPress emails (password resets, WooCommerce order emails). The connection itself works without the email.

### The agent signed in but gets no order details

- Check WooCommerce is active; without it only account:read is offered.
- Check the customer ticked the orders box on the consent page. They can disconnect and connect again.
- Check the orders belong to the customer's account rather than being guest orders.

### Another sign-in plugin on the site

Agents send their access token in an `Authorization: Bearer` header. A plugin that handles that header for its own sign-in, such as a JWT authentication plugin, might get in the way. This hasn't been seen on a live site, but it's the first thing to check if signed-in agents fail while signed-out ones work.

## Testing

The repository has two order tests, both for a throwaway WordPress with WooCommerce:

- `tests/e2e/signin.ts` signs in as two customers with Direct and Device Sign-In, using the validator's test agent, and checks which orders each conversation can see.
- `tests/woocommerce/orders.php` checks refunds, long order histories, tracking from each supported plugin, guest orders and other customers' orders left out, and large orders, in both of WooCommerce's order storage modes.

See [TESTING.md](TESTING.md) for how to run them.

## Not available yet

- Any change to an order by a signed-in agent: cancels, returns, refunds, address changes, reorders, or new orders. Add to cart in the chat or on a voice call only prepares a button the visitor clicks.
- Handing the conversation to a live person. Lead capture takes a confirmed follow-up instead.
- MCP and server-sent events (SSE).

Copyright (C) 2026 Arnaud Budkiewicz.
