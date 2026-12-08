# Installing Doorman.ai on WordPress

Doorman.ai puts a concierge desk on a WordPress site. Once installed, it gives you:

- **Chat** for your visitors, answered from your own pages, posts, and products.
- **Voice** for your visitors, using xAI's Grok Voice API.
- **A Personal Agent Protocol (PAP 1.0) endpoint**, so a person's AI agent can find your site and ask its assistant questions.

This guide covers the basic installation. If your site runs WooCommerce, read [WooCommerce order lookup](woocommerce.md) next.

This guide describes version 0.3.4.

## Before you start

You need:

| | Requirement | Why |
|---|---|---|
| WordPress | 6.4 or later | |
| PHP | 8.1 or later | On older PHP the plugin shows an error notice and does nothing else. |
| HTTPS | Your site address in **Settings → General** starts with `https://` | Voice and personal agents need it. Chat works without it. |
| Permalinks | Any structure other than **Plain** in **Settings → Permalinks** | Personal agents need it. |
| Domain name | The site answers on a real domain, not a bare IP address | Personal agents need it. |
| AI provider key | An xAI API key from [console.x.ai](https://console.x.ai/), with credit on the account | Chat, voice, and agent replies are billed to that account. |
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

**Updating.** Upload the newer zip the same way. WordPress notices the plugin is already installed and offers **Replace current with uploaded**. Your settings, tables, and connected agents are kept, and the plugin repairs or updates its tables on its own after an update.

**Coming from Open Concierge.** Doorman.ai is the new name of Open Concierge. Doorman.ai stays idle while Open Concierge is active. Deactivate Open Concierge, and Doorman.ai copies its settings and takes over its conversation log. Then check **Settings → Doorman.ai** and delete Open Concierge.

## 3. Add your API key

In **Settings → Doorman.ai**, under **AI provider**:

1. Paste your xAI key in **API key**.
2. Leave **Chat model** (`grok-4.7`) and **API address** (`https://api.x.ai/v1`) as they are, unless you know you want another model.
3. Click **Save Changes**.

The key is stored in the site's database. Once saved, the field shows only its last four characters. Tick **Remove the saved key** to delete it.

If you'd rather keep the key out of the database, define it in `wp-config.php` instead. The settings page then says where the key comes from and hides the field.

```php
define( 'DOORMAN_AI_API_KEY', 'your-xai-key' );
```

**Other providers.** Chat and agent replies work with any provider that offers an OpenAI-style chat completions API: change **API address** and **Chat model**. Voice works with xAI only.

## 4. Read the Status checklist

The top of **Settings → Doorman.ai** is a checklist. A green check means that part is ready. A red mark comes with what to do.

![Settings page of a fresh install, before the key is added](screenshots/0.3.3-settings.png)

| Row | What it checks | If it's red |
|---|---|---|
| HTTPS | Your site address uses `https://` | Change the site address in **Settings → General**. |
| Permalinks | Pretty permalinks are on | Pick any structure other than Plain in **Settings → Permalinks**. |
| Discovery file | `https://your-domain/.well-known/poppy.json` returns the plugin's discovery file. Shown only while the Personal Agent Protocol is on. | See [Discovery file](#discovery-file). |
| AI provider | The plugin sends the provider one test question with your key | Check the key, the model name, and your credit with the provider. The result is kept for 10 minutes, and saving the settings runs the test again. |
| Voice | Only shown when voice is on but the API address isn't xAI | Set the API address to `https://api.x.ai/v1`, or turn voice off. |
| Database | The plugin's tables exist and are up to date | See [Database](#database). |
| Today | How many replies were used today, out of the daily limit | Nothing to fix; raise **Replies per day** if you need more. |

## 5. Set up the chat and voice widgets

Under **On your website**:

| Setting | What it does |
|---|---|
| Chat | Shows the chat assistant to visitors. On by default. |
| Voice | Lets visitors talk to the assistant. On by default. Voice appears only when the site is served over HTTPS and the API address is xAI's. |
| Assistant name | Optional. Shown in the widget and to personal agents. Without it, the widget is titled "*Your site name* assistant". |
| Greeting | Optional first message in the widget. Without it: "Hi! Ask me anything about *your site name*." |
| Instructions | Optional. Tone, opening hours, what to recommend, what never to say. The assistant already answers from your pages, posts, and products. |
| Color | The widget's color. Also used for the main button on the sign-in pages. |
| Widget position | Where the chat button sits: bottom right (the default), bottom left, bottom center, middle right, or middle left. Use it to move the button clear of another chat bubble, such as WhatsApp or live chat. On a narrow screen the middle positions drop to the bottom of that side. |
| Voice | The voice's name. Default `eve`. |
| Voice model | Default `grok-voice-latest`. |

The widget appears on every page of the public site. Its header says it's an AI assistant and that answers may contain mistakes.

**What the assistant knows.** It answers from your site's name, tagline, home page, list of published pages, and a keyword search of your published, public content (pages, posts, products, and other public post types). Password-protected content is left out. It doesn't browse other websites. It is told to say it doesn't know, and point to a relevant page or your contact page, rather than invent prices, policies, or availability.

**What it can't do.** It only gives information. It can't place orders, change accounts, or take any action.

**Open the chat from your own button.** Any link to `#doorman-chat`, or any element with the class `doorman-ai-open`, opens the chat. A link from another page, such as `/#doorman-chat`, opens the chat when that page loads.

```html
<a href="#doorman-chat">Ask us anything</a>
<button class="doorman-ai-open">Chat with us</button>
```

**Voice calls.** When a visitor clicks **Talk**, the browser asks for the microphone. Your server asks xAI for a short-lived token, and the visitor's browser then sends audio straight to xAI. The voice assistant can search your site's public content while it talks. The call ends on its own after **Minutes per voice call**.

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
| When an agent asks for a person | Optional. There is no live handoff to a person yet, so the assistant says this instead. Add how to reach you and when. |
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

- **To your AI provider (xAI by default):** each visitor or agent question, the conversation so far, and matching text from your public pages, so the provider can write a reply. For a voice call, the visitor's browser sends microphone audio straight to the provider.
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

The button appears only with HTTPS, the xAI API address, a saved key, and **Voice** ticked. Once **Voice calls per day** is reached, calls are refused and visitors are pointed to the chat until the count resets at midnight UTC.

## Not available yet

These aren't built, so don't plan on them yet:

- Handing a conversation to a live person. An agent that asks for one gets your **When an agent asks for a person** text.
- Taking any action for a visitor or agent, such as placing, changing, or cancelling orders.
- MCP and server-sent events (SSE) for agents.
