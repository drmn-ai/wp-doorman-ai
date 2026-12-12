# Installing Doorman.ai on WordPress

Doorman.ai puts a concierge desk on a WordPress site. Once installed, it gives you:

- **Chat** for your visitors, answered from your own pages, posts, and products.
- **Voice** for your visitors. **Voice provider** is `xai` (the default) or `deepgram`. Chat stays on the provider you set either way.
- **Capabilities** you can turn on or off: signed-in order lookup, lead capture, and, with WooCommerce, guest order lookup, live price and stock, and add to cart. An add-on registers another one with `doorman_ai_register_capabilities`. See [Capabilities](capabilities.md).
- **A Personal Agent Protocol (PAP 1.0) endpoint**, so a person's AI agent can find your site and ask its assistant questions.

This guide covers the basic installation. If your site runs WooCommerce, read [WooCommerce order lookup](woocommerce.md) next.

This guide describes version 0.3.10.

## Before you start

You need:

| | Requirement | Why |
|---|---|---|
| WordPress | 6.4 or later | |
| PHP | 8.1 or later | On older PHP the plugin shows an error notice and does nothing else. |
| HTTPS | Your site address in **Settings → General** starts with `https://` | Voice and personal agents need it. Chat works without it. |
| Permalinks | Any structure other than **Plain** in **Settings → Permalinks** | Personal agents need it. |
| Domain name | The site answers on a real domain, not a bare IP address | Personal agents need it. |
| AI provider key | An API key for an OpenAI-style chat API. An xAI key from [console.x.ai](https://console.x.ai/) also powers xAI voice. | Chat and agent replies are billed to that account. xAI voice is too, when Voice provider is xAI. |
| Deepgram key | Only for Deepgram voice. A key from [console.deepgram.com](https://console.deepgram.com/), or `DOORMAN_AI_DEEPGRAM_API_KEY` in `wp-config.php`. | Voice calls are billed to that Deepgram account. The key stays on the server. |
| Database rights | The WordPress database user can create and change tables | The plugin creates its own tables. See [Database](#database) if it can't. |

## 1. Get the plugin zip

Doorman.ai isn't on WordPress.org. Download the current release:

https://github.com/drmn-ai/wp-doorman-ai/releases/latest/download/doorman-ai.zip

The zip contains a single folder named `doorman-ai`, with `doorman-ai.php` inside it. Don't rename that folder: WordPress uses it to recognize the plugin when you update it later.

## 2. Install and activate

1. In WordPress, go to **Plugins → Add New Plugin** and click **Upload Plugin**.
2. Choose the zip and click **Install Now**.
3. Click **Activate Plugin**.

WordPress then opens **Settings → Doorman.ai**. You can also reach that page from the **Settings** link under Doorman.ai on the Plugins page.

On activation the plugin creates its database tables and schedules a daily cleanup job.

**Updating.** A copy installed before this updater cannot check GitHub Releases, so it will not show an update notice. Upload one zip that includes the updater: **Plugins → Add New Plugin → Upload Plugin**, then **Replace current with uploaded**. After that copy is installed, WordPress checks GitHub Releases for a newer `doorman-ai.zip` on its own. A new version appears on Plugins and on Dashboard → Updates. Update there with one click, or turn on **Enable auto-updates** for Doorman.ai. That uses WordPress's background updates, which run during WP-Cron, including when nobody is in the dashboard. Uploading a newer zip yourself still works, and WordPress keeps your settings, tables, and connected agents. The plugin repairs or updates its tables on its own after an update.

**Coming from Open Concierge.** Doorman.ai is the new name of Open Concierge. The chat, voice, and personal-agent features stay idle while Open Concierge is active. The update check still runs, so a newer Doorman.ai can be offered from GitHub Releases. Deactivate Open Concierge, and Doorman.ai copies its settings and takes over its conversation log. Then check **Settings → Doorman.ai** and delete Open Concierge.

## 3. Add your API key

In **Settings → Doorman.ai**, open the **Chat & Voice** tab. Under **Text Chat**:

1. Leave **Chat provider** on **xAI (Grok)** and paste your xAI key in **API key**.
2. Leave **Chat model** (`grok-4.7`) as it is. **API address** (`https://api.x.ai/v1`) is under **Advanced**.
3. Click **Save Changes**.

**OpenAI.** Choose **OpenAI** as the chat provider. The model becomes `gpt-5.5` and the address becomes `https://api.openai.com/v1`. Pick another documented model, or **Custom…**, if you want one. The key link opens `platform.openai.com`.

**Another chat API.** Choose **Custom OpenAI-compatible**, open **Advanced**, and paste the provider's HTTPS address. Type the model id under **Custom…**. A model or voice that is not in a dropdown is kept.

The key is stored in the site's database. Once saved, the field shows only its last four characters. Tick **Remove the saved key** to delete it.

If you'd rather keep the key out of the database, define it in `wp-config.php` instead. The settings page then says where the key comes from and hides the field.

```php
define( 'DOORMAN_AI_API_KEY', 'your-xai-key' );
```

The older name `OPEN_CONCIERGE_API_KEY` still works for the chat key.

xAI voice needs the address `https://api.x.ai/v1` and this same key. Deepgram voice does not: on the same tab, under **Voice Calls**, choose **Deepgram** and add its own key. Chat keeps using the address and key above.

**Deepgram voice key.** Paste it in **Deepgram API key**, or keep it out of the database:

```php
define( 'DOORMAN_AI_DEEPGRAM_API_KEY', 'your-deepgram-key' );
```

When that constant is defined, the settings page hides the Deepgram key field. The server uses the key only to mint a short-lived token at `https://api.deepgram.com/v1/auth/grant`. The key is not sent to the browser.

## 4. Read the Status checklist

The top of **Settings → Doorman.ai** is a checklist. A green check means that part is ready. A red mark comes with what to do.

![Settings page of a fresh install, before the key is added](screenshots/0.3.3-settings.png)

| Row | What it checks | If it's red |
|---|---|---|
| HTTPS | Your site address uses `https://` | Change the site address in **Settings → General**. |
| Permalinks | Pretty permalinks are on | Pick any structure other than Plain in **Settings → Permalinks**. |
| Discovery file | `https://your-domain/.well-known/poppy.json` returns the plugin's discovery file. Shown only while the Personal Agent Protocol is on. | See [Discovery file](#discovery-file). |
| AI provider | The plugin sends the provider one test question with your key | Check the key, the model name, and your credit with the provider. The result is kept for 10 minutes, and saving the settings runs the test again. |
| Voice | With **xAI**, shown only when voice is on, a chat key is saved, and the API host is not `api.x.ai`. The check compares the host only, so `https://api.x.ai/v2` still leaves this row absent. With **Deepgram**, shown whenever voice is on. The plugin caches the grant result for 10 minutes, and only for the key that was tested, and also checks HTTPS. Each voice session still requests a new token. A custom model address is not part of that check. | For xAI, set the API address to `https://api.x.ai/v1` or switch Voice provider to Deepgram. For Deepgram, paste a key or set `DOORMAN_AI_DEEPGRAM_API_KEY`, and use HTTPS. |
| Database | The plugin's tables exist and are up to date | See [Database](#database). |
| Today | How many replies were used today, out of the daily limit | Nothing to fix; raise **Replies per day** if you need more. |
| Prompt cache | How many prompt tokens the chat provider read from its cache over the last 7 days | Nothing to fix. Counting started with version 0.3.7. |

## 5. Set up the chat and voice widgets

**Assistant & Widget** has the name, greeting, instructions, color, position, and `#doorman-chat` links. **Chat & Voice** has the provider settings below. **Enable chat** and **Enable voice** hide the rest of their sections until you turn them on again. The saved values stay.

| Setting | What it does |
|---|---|
| Chat | Shows the chat assistant to visitors. On by default. |
| Voice | Lets visitors talk to the assistant. On by default. The button appears only over HTTPS, and only when the selected voice provider is ready. |
| Assistant name | Optional. Shown in the widget and to personal agents. Without it, the widget is titled "*Your site name* assistant". |
| Greeting | Optional first message in the widget. Without it: "Hi! Ask me anything about *your site name*." Deepgram also speaks this text at the start of a call. If it is empty, Deepgram says "Hi! How can I help you with *your site name*?" The spoken greeting is capped at 500 characters. |
| Instructions | Optional. Tone, opening hours, what to recommend, what never to say. The assistant already answers from your pages, posts, and products. |
| Color | The widget's color. Also used for the main button on the sign-in pages. |
| Widget position | Where the chat button sits: bottom right (the default), bottom left, bottom center, middle right, or middle left. Use it to move the button clear of another chat bubble, such as WhatsApp or live chat. On a narrow screen the middle positions drop to the bottom of that side. |
| Voice provider | `xAI` (the default) or `Deepgram`. xAI uses the API key and address from Text Chat, and warns when that address is not `https://api.x.ai/v1`. Deepgram uses its own key. Deepgram's fields are hidden while xAI is selected. |
| Voice | xAI voices: `eve` (the default), `ara`, `rex`, `sal`, and `leo`. Custom keeps any other name. |
| Voice model | Default `grok-voice-latest`. `grok-voice-3.0` is also listed. Custom keeps any other id. |
| Deepgram API key | Minted into a short-lived token for each call. Stored as entered; the settings field is masked. Or set with `DOORMAN_AI_DEEPGRAM_API_KEY` in `wp-config.php`, which hides the field. |
| Speech model | `nova-3` (the default), `nova-2`, or `flux-general-en`. A Flux model uses the v2 API. Custom keeps any other id. |
| Think provider / Think model | Who answers during a Deepgram call. The model list follows the provider, and changing the provider selects its documented default (`gpt-4o-mini` for OpenAI). Custom keeps any other model id. |
| Speak voice | Curated Aura-2 and Flux voices. Default `aura-2-thalia-en`. A Flux voice such as `flux-kit-en` uses the v2 API. Custom keeps any other Deepgram voice id. |
| Voice region | Where the Deepgram call is processed. Global, United States, European Union, Australia, or India. The token is still minted at `https://api.deepgram.com/v1/auth/grant`. |
| Custom model address | Optional OpenAI-compatible chat completions URL. Leave it empty to use the managed model. Deepgram calls it without your chat API key. A Deepgram think provider ignores this address. |

**Deepgram regions.** Voice region chooses the Voice Agent WebSocket. Global is the default.

| Region | WebSocket |
|---|---|
| Global | `wss://agent.deepgram.com/v1/agent/converse` |
| United States | `wss://api.us.deepgram.com/v1/agent/converse` |
| European Union | `wss://api.eu.deepgram.com/v1/agent/converse` |
| Australia | `wss://api.au.deepgram.com/v1/agent/converse` |
| India | `wss://api.in.deepgram.com/v1/agent/converse` |

The widget appears on every page of the public site. Its header says it's an AI assistant and that answers may contain mistakes.

**What the assistant knows.** It answers from your site's name, tagline, home page, list of published pages, and a keyword search of your published, public content (pages, posts, products, and other public post types). Password-protected content is left out. It doesn't browse other websites. It is told to say it doesn't know, and point to a relevant page or your contact page, rather than invent prices, policies, or availability.

**Capabilities.** Under **Settings → Doorman.ai → Capabilities**, each extra behavior is its own module with its own switch. The three that ship with the plugin are signed-in order lookup, lead capture and human handoff, and Deeper WooCommerce. An add-on plugin registers another one on `doorman_ai_register_capabilities` without changing Doorman.ai. See [Capabilities](capabilities.md).

**What it still can't do.** It cannot place, change, or cancel an order on its own, and it cannot hand a conversation to a live person. Lead capture can take a confirmed follow-up. With WooCommerce, Deeper WooCommerce can check one order, look up a live price, and show an add-to-cart button the visitor clicks.

**Open the chat from your own button.** Any link to `#doorman-chat`, or any element with the class `doorman-ai-open`, opens the chat. A link from another page, such as `/#doorman-chat`, opens the chat when that page loads.

```html
<a href="#doorman-chat">Ask us anything</a>
<button class="doorman-ai-open">Chat with us</button>
```

**Voice calls.** When a visitor clicks **Talk**, the browser asks for the microphone. Your server asks the voice provider for a short-lived token, and the visitor's browser then sends audio straight to that provider. With xAI, that is a realtime session. With Deepgram, it is one Voice Agent WebSocket: the browser sends 24 kHz audio, and Deepgram runs speech-to-text, the think model, and the voice. The assistant can search your site's public content and use the same tools as chat while it talks. **Mute** stops the microphone. The call ends on its own after **Minutes per voice call**. Chat keeps using the AI provider under **AI provider**, even when voice uses Deepgram.

**Hiding the widget.** A developer can hide it on some pages with the `doorman_ai_show_widget` filter:

```php
add_filter( 'doorman_ai_show_widget', fn() => ! is_page( 'checkout' ) );
```

**Moving the widget on one page.** **Widget position** applies to the whole site. The `doorman_ai_widget_position` filter overrides it for the current page. Return one of `bottom-right`, `bottom-left`, `bottom-center`, `middle-right`, or `middle-left`. Any other value is treated as `bottom-right`.

```php
add_filter( 'doorman_ai_widget_position', function ( $position ) {
	return is_page( 'contact' ) ? 'bottom-left' : $position;
} );
```

## 6. Set up the personal agent endpoint

Under **For personal AI agents**:

| Setting | What it does |
|---|---|
| Personal Agent Protocol | Lets people's AI agents find this site and ask its assistant questions. On by default. |
| Account sign-in | Lets visitors connect their AI agent to their account on your site. On by default. See [WooCommerce order lookup](woocommerce.md). |
| What the assistant can help with | Optional. Personal agents read this to decide whether to ask your site. It is published in `poppy.json`. Without it, the plugin writes a sentence for you. |
| When an agent asks for a person | Optional. There is no live handoff to a person, so the assistant says this instead. Add how to reach you and when. Visitors in the chat can leave a lead instead; see [Capabilities](capabilities.md). |
| Blocked agents | One host per line, such as `agent.example`. Requests from these agents are refused. |

When the endpoint is on and the site meets the requirements (HTTPS, pretty permalinks, a domain name), the plugin publishes:

| Address | What it is |
|---|---|
| `https://your-domain/.well-known/poppy.json` | The discovery file agents look for. It names your site and the conversation endpoint. |
| `https://your-domain/wp-json/doorman-ai/v1/conversations` | The conversation endpoint agents talk to. |
| `https://your-domain/.well-known/oauth-protected-resource` and `/.well-known/oauth-authorization-server` | Sign-in details for agents, when Account sign-in is on. |

The discovery file is served only on the host in your WordPress address. If your site is `https://www.example.com`, a request to `https://example.com/.well-known/poppy.json` is redirected to the `www` address, because the protocol requires the file to come from the domain it names.

Every agent conversation shows up at the bottom of **Settings → Doorman.ai**, under **Recent conversations with personal agents**, with the agent's name, its domain, and the messages.

## 7. Set spending limits

Under **Spending limits**:

| Setting | Default | What it does |
|---|---|---|
| Replies per day | 500 | Chat and agent replies combined. After this, the assistant says it is done for the day. |
| Longest reply (tokens) | 1,500 | Caps what one chat or agent reply can cost. About 750 words per 1,000 tokens. 0 means no cap. With xAI, the assistant also reasons at low effort, since reasoning is billed too. |
| Voice calls per day | 40 | Across all visitors. Daily counts reset at midnight UTC. |
| Minutes per voice call | 5 | Between 1 and 25. The widget ends the call after this long. |

The plugin also slows down any single visitor who sends many messages in a short time: 20 chat messages per 5 minutes, and 4 voice calls per 10 minutes.

## 8. Check that it works

1. **Chat.** Open your site in a private window, open the widget, and ask something your pages answer.
2. **Voice.** Click **Talk**, allow the microphone, and ask a question.
3. **Discovery file.** Open `https://your-domain/.well-known/poppy.json`. You should see JSON with `"protocol_version": "1.0"` and your domain under `organization`.
4. **Protocol validator.** The Personal Agent Protocol ships a validator that acts as a test personal agent and checks your endpoint. It needs Node 22.18 or later:

   ```sh
   git clone https://github.com/personal-agent-protocol/personal-agent-protocol
   cd personal-agent-protocol
   node kit/company/validate/index.ts keygen --base-url https://example.org/poppy-test   # once, to create a test agent
   node kit/company/validate/index.ts check https://your-domain
   ```

   `keygen` creates a test agent identity. Host the two public files it names (`agent.json` and `jwks.json`) at an HTTPS address you control; the private key stays on your machine. Run `check` from the same folder you ran `keygen` in, so the validator finds that identity.

   Run the check on your `www` and bare domain if you have both. Failures need fixing. Skipped checks are features the site doesn't offer, such as MCP or live handoff, and are expected.

   The validator starts real conversations with the text "Validator test message. Please ignore." and closes them at the end. Doorman.ai answers those messages with a fixed line and doesn't call the AI, so a run costs no AI credit and doesn't count toward the daily replies. See [TESTING.md](TESTING.md) for local test setups.

## What leaves your site

- **To your AI provider (xAI by default):** each visitor or agent question, the conversation so far, and matching text from your public pages, so the provider can write a reply. For an xAI voice call, the visitor's browser sends microphone audio straight to xAI.
- **To Deepgram, when Voice provider is Deepgram:** your server sends the Deepgram API key only to `https://api.deepgram.com/v1/auth/grant` to mint a short-lived token. The visitor's browser then sends microphone audio, and the voice instructions, to Deepgram's Voice Agent. The chat API key stays on the server. A custom model address, if set, is sent as a URL only.
- **To personal agents:** the replies, and the public discovery file.
- **From personal agents:** to check each request, the plugin fetches the agent's public identity document and keys from the address the agent gives.
- **For a customer who connected an agent to their account:** see [WooCommerce order lookup](woocommerce.md#what-leaves-your-site).

Nothing about visitors who haven't connected an agent is sent beyond the conversation itself.

## Housekeeping

- Agent conversations idle for a day are closed. Closed conversations are deleted after 90 days.
- **Deactivating** the plugin keeps its settings and data.
- **Deleting** it from the Plugins page removes its tables (`{prefix}doormanai_*`) and settings.

## Troubleshooting

### Database

If the **Database** row is red, the plugin couldn't create or update its tables. Opening the settings page tries the repair again, and the row then shows what the database said.

- **"CREATE command denied"**: the database user isn't allowed to create or change tables. Give it full rights on this database, then reload the settings page. On OVH Web Cloud DB, set the user to **Admin** for this database under **Users & grants**; **Read / Write** isn't enough. On shared hosting, a database over its size quota can also refuse this until space is freed.
- **"Another page load was changing the tables"**: reload the page in two minutes.

### Discovery file

If the **Discovery file** row is red:

- **WordPress is in a subfolder** (for example `https://example.com/blog/`): WordPress can't serve a file at the top of your domain. Add a rewrite on your server from `/.well-known/poppy.json` to WordPress.
- **Your server handles `/.well-known/` itself**: some hosts answer every `/.well-known/` request without passing it to WordPress. Send that address to WordPress.
- Check that the HTTPS and Permalinks rows are green first; the file is served only when they are.

### The assistant doesn't answer

- Check the **AI provider** row. If the test question failed, the row shows the provider's error. A rejected key, a wrong model name, or an account without credit are the usual causes.
- Check the **Today** row. Once **Replies per day** is used up, the assistant says it is done for the day.

### No voice button

The button appears only with HTTPS and **Voice** ticked, plus either an xAI API address and chat key (Voice provider **xAI**) or a Deepgram key (Voice provider **Deepgram**). Once **Voice calls per day** is reached, calls are refused and visitors are pointed to the chat until the count resets at midnight UTC. The Status **Voice** row says which of those is missing. With Deepgram it also tries to mint a token, so a rejected key shows there.

## Not available yet

These aren't built, so don't plan on them yet:

- Handing a conversation to a live person. Lead capture, on by default, takes a confirmed name, email, and summary instead. An agent that asks for a person gets your **When an agent asks for a person** text.
- Placing, changing, or cancelling an order. Add to cart only prepares a button the visitor clicks.
- MCP and server-sent events (SSE) for agents.

Copyright (C) 2026 Arnaud Budkiewicz.
