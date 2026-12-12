# Doorman.ai for WordPress

This plugin connects a WordPress site to a [Doorman.ai server](https://github.com/drmn-ai/doorman-server). Visitors get a chat and voice assistant. Voice uses xAI by default, or Deepgram's Voice Agent API when **Voice provider** is `deepgram`. Their personal AI agents get a Personal Agent Protocol endpoint on the same site, at `/.well-known/poppy.json`. With WooCommerce, a customer can connect their own agent to their account so it can look up that customer's orders. Lookup is read-only. Extra behavior (lead capture, signed-in orders, guest orders, live price, add to cart) is a capability an add-on can extend with `doorman_ai_register_capabilities`.

The assistant runs inside WordPress. It does not ship with a customer hostname, an API key, or a private server URL. Every key and every provider address comes from **Settings → Doorman.ai**, or from a constant in `wp-config.php`. The default provider address is xAI's public API (`https://api.x.ai/v1`), which you can change.

[doorman-server](https://github.com/drmn-ai/doorman-server) is the Doorman.ai server for a site that does not run this plugin. It answers on its own host. This plugin does not call that process; it is the WordPress way to run the assistant, including WordPress accounts and WooCommerce. Install guides for both are at [https://drmn.ai/docs](https://drmn.ai/docs).

## Requirements

| | |
|---|---|
| WordPress | 6.4 or later |
| PHP | 8.1 or later |
| HTTPS | Required for voice and for personal agents. Chat works without it. |
| Permalinks | Any structure other than Plain, for personal agents |
| Domain name | A real hostname, not a bare IP address, for personal agents |
| AI provider | An API key for an OpenAI-style chat completions API. Voice uses xAI, or Deepgram when that voice provider is selected. |
| Database | The WordPress database user must be allowed to create and alter tables |
| WooCommerce | Optional. Turns on read-only order lookup for a signed-in agent, and the deeper shop capability (guest order check, live price and stock, add to cart) |

## Install

Doorman.ai is distributed as a GitHub Release, not from WordPress.org.

1. Download [doorman-ai.zip](https://github.com/drmn-ai/wp-doorman-ai/releases/latest/download/doorman-ai.zip).
2. In WordPress, go to **Plugins → Add New → Upload Plugin**.
3. Choose the zip, click **Install Now**, then **Activate**.

The zip contains a single folder, `doorman-ai/`. Do not rename it: WordPress uses that folder name to recognize the plugin on later updates.

A copy from before this updater cannot see those releases. Upload one zip that includes the updater and choose **Replace current with uploaded**. After that, WordPress checks [GitHub Releases](https://github.com/drmn-ai/wp-doorman-ai/releases) for a newer `doorman-ai.zip`. A new version shows the usual notice on the Plugins screen and on Dashboard → Updates, and updates with one click. **Enable auto-updates** on the Plugins screen uses WordPress's own updater. That check also runs during WP-Cron, so an automatic update can install when nobody is in wp-admin. Uploading a newer zip yourself still works. Settings and data are kept.

WordPress then opens **Settings → Doorman.ai**. The **Settings** link on the Plugins screen goes to the same page.

## Configuration

Everything is stored in the `doorman_ai_settings` option, except the API key when you set it in `wp-config.php`. Saving the page is one WordPress settings form: it checks the settings nonce and the `manage_options` capability, and each field is sanitized. The form is four tabs — Assistant & Widget, Chat & Voice, Requests & Agents, and Alerts & Limits — and saving keeps the fields on every tab. The status checklist stays above the tabs. Recent requests, leads, alerts, and personal-agent conversations stay below the form.

To keep the key out of the database, define one of these in `wp-config.php`. The settings page then hides the key field. The older name still works after the rename from Open Concierge.

```php
define( 'DOORMAN_AI_API_KEY', 'your-key' );
// define( 'OPEN_CONCIERGE_API_KEY', 'your-key' );
```

The Deepgram voice key has its own constant. When it is defined, the Deepgram key field is hidden. Chat still uses the constant above.

```php
define( 'DOORMAN_AI_DEEPGRAM_API_KEY', 'your-deepgram-key' );
```

### AI provider

These fields are on the **Chat & Voice** tab, under **Text Chat**. Turn off **Enable chat** to hide the rest of this section. The values stay saved.

| Setting | Default | What it does |
|---|---|---|
| Chat provider | xAI when the address is `https://api.x.ai/v1` | `xAI (Grok)`, `OpenAI`, or `Custom OpenAI-compatible`. Choosing xAI or OpenAI fills the chat model and the API address with that provider's documented default. Custom opens **Advanced** so you can paste another address. A saved address that is not one of those two presets opens as Custom. |
| API key | empty | The chat provider key. Stored in the database, or read from `DOORMAN_AI_API_KEY`. The field shows only the last four characters after it is saved. The link next to it opens the selected provider's console. With Voice provider set to xAI, this key also powers voice. |
| Chat model | `grok-4.7` | A documented model for the selected provider, or **Custom…** for any other id. xAI's default is `grok-4.7`. OpenAI's default is `gpt-5.5`. A saved id that is not in the list is shown as Custom and is not rewritten. |
| API address | `https://api.x.ai/v1` | Under **Advanced**. Filled in for xAI and OpenAI. Any other HTTPS address is an OpenAI-style `POST {address}/chat/completions` endpoint. xAI voice needs `https://api.x.ai/v1`. An empty address is saved as the xAI default. |

### Assistant & Widget

Assistant name, greeting, instructions, color, widget position, and `#doorman-chat` links are on this tab.

### On your website

| Setting | Default | What it does |
|---|---|---|
| Chat | on | Shows the chat assistant to visitors. |
| Voice | on | Lets visitors talk to the assistant. Shown only over HTTPS, when the selected voice provider is ready. |
| Assistant name | empty | Shown in the widget and to personal agents. Without it, the widget is titled "*site name* assistant". |
| Greeting | empty | First message in the widget. Without it: "Hi! Ask me anything about *site name*." Deepgram also speaks it at the start of a call, or "Hi! How can I help you with *site name*?" when it is empty. Capped at 500 characters. |
| Instructions | empty | Tone, hours, what to recommend, what never to say. The assistant already answers from public pages, posts, and products. |
| Color | `#1f2937` | Widget color, and the main button on the sign-in pages. |
| Widget position | Bottom right | Bottom right, bottom left, bottom center, middle right, or middle left. On a narrow screen the middle positions drop to the bottom of that side. |
| Voice provider | `xai` | `xai` or `deepgram`. xAI is the default. Existing installs stay on xAI with no migration. Deepgram fields are hidden while xAI is selected. |
| Voice | `eve` | xAI voice. The list is `eve`, `ara`, `rex`, `sal`, and `leo`, with a short tone for each. Custom keeps any other name. |
| Voice model | `grok-voice-latest` | xAI voice model. `grok-voice-latest` is the default. `grok-voice-3.0` is also listed. Custom keeps any other id. |
| Deepgram API key | empty | Used only to mint a short-lived voice token. Stored unchanged in the database, and masked in the settings field. Or read from `DOORMAN_AI_DEEPGRAM_API_KEY`. Never sent to the browser. |
| Speech model | `nova-3` | Deepgram speech-to-text. The list is `nova-3` (the default), `nova-2`, and `flux-general-en`. A Flux model uses the v2 API. Custom keeps any other id. |
| Think provider | `open_ai` | Who answers during a Deepgram call. `open_ai`, `anthropic`, `google`, `groq`, and `nvidia` are Deepgram-managed. `deepgram` uses a Deepgram model. |
| Think model | `gpt-4o-mini` | Documented models for the think provider. Changing the provider selects its default: `gpt-4o-mini` for OpenAI, `claude-haiku-4-5` for Anthropic, `gemini-3.5-flash` for Google, `openai/gpt-oss-20b` for Groq, `nvidia/nemotron-3.5-lightning-30b-a3b` for NVIDIA, and `think-fast` for Deepgram. Custom keeps any other id. |
| Speak voice | `aura-2-thalia-en` | A curated list of Aura-2 and Flux voices, including `aura-2-andromeda-en`, `aura-2-apollo-en`, `aura-2-orion-en`, `aura-2-arcas-en`, `aura-2-luna-en`, `aura-2-asteria-en`, and `flux-kit-en`. A Flux voice uses the v2 API. Custom keeps any other Deepgram voice id. |
| Voice region | Global | Which Deepgram Voice Agent socket the browser opens. The token is still minted at `https://api.deepgram.com/v1/auth/grant`. |
| Custom model address | empty | Under **Advanced** on Voice Calls. Optional OpenAI-compatible chat completions URL. Leave empty to use the managed model. Deepgram calls the address without your chat API key, so use a managed model when the address needs that key. A Deepgram think provider ignores this address. The section opens on its own when an address is already saved. |

**Deepgram regions.** The browser opens one of these Voice Agent sockets. The token is still minted at `https://api.deepgram.com/v1/auth/grant`.

| Region | WebSocket |
|---|---|
| Global | `wss://agent.deepgram.com/v1/agent/converse` |
| United States | `wss://api.us.deepgram.com/v1/agent/converse` |
| European Union | `wss://api.eu.deepgram.com/v1/agent/converse` |
| Australia | `wss://api.au.deepgram.com/v1/agent/converse` |
| India | `wss://api.in.deepgram.com/v1/agent/converse` |

A page can override the position with the `doorman_ai_widget_position` filter. Any link to `#doorman-chat`, or any element with the class `doorman-ai-open`, opens the chat.

### For personal AI agents

| Setting | Default | What it does |
|---|---|---|
| Personal Agent Protocol | on | Publishes `/.well-known/poppy.json` and the conversation endpoint so agents can find the site and ask questions. |
| Account sign-in | on | Lets a visitor connect their agent to their WordPress account. With WooCommerce, that agent can read the account's own orders. Agents cannot change, cancel, or place orders. |
| What the assistant can help with | empty | Published in `poppy.json` so agents can decide whether to ask. |
| When an agent asks for a person | empty | There is no live handoff. The assistant says this instead. Visitors in the chat can leave a lead through the lead capture capability. |
| Blocked agents | empty | One host per line. Requests from those agents are refused. |

### Spending limits

| Setting | Default | What it does |
|---|---|---|
| Replies per day | 500 | Chat and agent replies combined. After this, the assistant says it is done for the day. |
| Longest reply (tokens) | 1500 | Cap on one chat or agent reply. 0 means no cap. With xAI, Grok also reasons at low effort. |
| Voice calls per day | 40 | Across all visitors. Counts reset at midnight UTC. |
| Minutes per voice call | 5 | Between 1 and 25. The widget ends the call after this long. |

The Status checklist at the top of the settings page reports HTTPS, permalinks, the discovery file, a test question to the chat provider (kept for 10 minutes), voice, the database tables, how many replies were used today, and the prompt cache for the last 7 days. With xAI, a Voice row appears only when voice is on, a chat key is saved, and the API host is not `api.x.ai`. The check compares the host only, so a saved key with voice on and `https://api.x.ai/v2` still leaves the Voice row absent. When xAI voice is ready, that row is absent. With Deepgram, a Voice row appears whenever voice is on. It caches the grant result for 10 minutes, and only for the key that was tested. Saving the settings runs the grant again. Each voice session still requests a new token. The row stays red until the key is accepted and the site uses HTTPS. A custom model address is not part of that check.

A Deepgram call uses one WebSocket. The server mints a JWT at `POST https://api.deepgram.com/v1/auth/grant` (`Authorization: Token`, 30 second TTL, usage::write for the core voice APIs). The browser connects to the regional socket with the `bearer` subprotocol and that token. The session then outlives the 30 second token. It sends a Settings message: 24 kHz linear16 audio in both directions (the same PCM the widget records and plays), the speech model, the think provider with the voice system prompt and the same tools as an xAI call, the speak voice, and a greeting. The widget plays binary audio frames, stops playback when the visitor barges in, shows transcripts, sends `KeepAlive` while muted, and answers `FunctionCallRequest` with `FunctionCallResponse`. Mute, the call-length cap, and tool calls work for both providers. Text chat is unchanged.

### Capabilities

Each extra behavior is a capability: its own module, with its own on/off switch, under **Settings → Doorman.ai → Capabilities**. An add-on plugin registers another one on `doorman_ai_register_capabilities` with the same interface. See [Capabilities](docs/capabilities.md).

| Capability | Default | What it does |
|---|---|---|
| Signed-in order lookup | On when WooCommerce is active | The existing read-only order lookup for a personal agent connected to a customer account. Turning it off removes `orders:read` and leaves account sign-in on. |
| Lead capture and human handoff | On | When the assistant cannot answer, or a visitor asks for a person, a quote, or a follow-up, it collects a name, an email, and a short summary, and only sends them after the visitor confirms. Leads are stored, emailed (to the address you set, or the admin email), and can be forwarded to a webhook or to Contact Form 7, WPForms, Gravity Forms, or Fluent Forms. |
| Deeper WooCommerce | On when WooCommerce is active | In chat and voice: check one order by order number and billing email (both must match; a wrong email looks the same as an unknown order), look up live price, sale price, stock, and variations, and show a one-click add-to-cart button. |

Lead capture allows 5 leads per visitor and 50 for the whole site each day. Guest order lookup allows 8 checks per visitor every 10 minutes.

Longer guides: [Installing Doorman.ai](docs/install.md), [WooCommerce order lookup](docs/woocommerce.md), and [Capabilities](docs/capabilities.md).

## How this relates to doorman-server

[doorman-server](https://github.com/drmn-ai/doorman-server) is the Doorman.ai server for a site that does not run this plugin. One deployment can answer for several sites, each on its own subdomain, with pages read from the site's sitemap. It does not sign visitors in and it does not read orders.

This plugin is the same assistant inside WordPress. It reads the site's own public content, serves the discovery file on the site's own host, and can use WordPress accounts and WooCommerce. It calls the AI provider you configure. It does not call doorman-server, and doorman-server does not call this plugin.

Both are documented at [https://drmn.ai/docs](https://drmn.ai/docs).

## Development

```sh
php -l doorman-ai.php          # and the other PHP files
php tests/run.php              # core unit tests, no WordPress
composer install && vendor/bin/phpunit   # settings tabs, provider catalog, Admin sanitizing, and GitHub release updates
node tests/widget-links.test.mjs  # how the chat widget cuts links out of replies
node tests/widget-cart.test.mjs   # the add-to-cart payload the widget posts
node tests/widget-window.test.mjs # how the widget trims a long chat
node tests/widget-voice.test.mjs  # xAI and Deepgram voice protocol helpers
node tests/widget-composer.test.mjs # composer layout while a voice call is up
```

`php tests/wordpress/run.php /path/to/wordpress` runs the database tests against a throwaway WordPress with Doorman.ai active. `tests/e2e/` and `tests/woocommerce/orders.php` need that kind of site too. See [docs/TESTING.md](docs/TESTING.md).

`scripts/build-zip.sh` writes `doorman-ai.zip` in the repository root. It checks that the plugin header, `DOORMAN_AI_VERSION`, and the readme.txt Stable tag are the same version, and that the zip has a single top-level `doorman-ai/` folder. The zip leaves out `.git`, `.github`, `tests`, `docs`, `scripts`, and `node_modules`.

## Releasing

1. Set the same version in three places: the `Version` header in `doorman-ai.php`, the `DOORMAN_AI_VERSION` constant, and `Stable tag` in `readme.txt`.
2. Tag that version and push the tag. The tag must be `v` plus the version, for example `v0.3.11`.

```sh
git tag v0.3.11
git push origin v0.3.11
```

The [Release workflow](.github/workflows/release.yml) runs on every tag that starts with `v`. It refuses the tag when it does not match those three version strings, builds `doorman-ai.zip`, and attaches the zip to a GitHub Release.

The stable download URL is:

https://github.com/drmn-ai/wp-doorman-ai/releases/latest/download/doorman-ai.zip

## Security

Report a vulnerability through [GitHub private security advisories](https://github.com/drmn-ai/wp-doorman-ai/security/advisories/new). Please do not open a public issue for a security problem.

The chat API key and the Deepgram API key are administrator settings. They are not included in the voice session. The session returns a short-lived Deepgram token. Deepgram's grant API issues that token with `usage::write` for its core voice APIs and does not offer a Voice Agent-only credential. It lasts 30 seconds and is checked against the site's limits when it is minted. A custom model address is a URL only. Admin saves require `manage_options` and the settings nonce. The sign-in and disconnect forms require a logged-in user and a nonce, and a person can disconnect only their own grants. Direct requests for a plugin PHP file stop at the `ABSPATH` guard. `Update URI` points at this repository so WordPress does not offer an update from WordPress.org for this slug. Installed sites ask GitHub Releases for `doorman-ai.zip` and update through WordPress, including auto-updates during WP-Cron. The request sends the plugin version and the site address in the User-Agent, and not the API keys or visitor conversations.

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md). Outside contributors sign the [Contributor License Agreement](CLA.md) once, by commenting on their first pull request, so their changes can also be ported to the Apache-licensed doorman-server.

## License

Copyright (C) 2026 Arnaud Budkiewicz.

The plugin is free software, licensed under [GPL-2.0-or-later](https://www.gnu.org/licenses/gpl-2.0.html). See [LICENSE](LICENSE).

Bundled libraries keep their own licenses: phpseclib and paragonie/constant_time_encoding are MIT. Their license files are in `lib/`.
