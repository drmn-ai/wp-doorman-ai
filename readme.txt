=== Doorman.ai ===
Contributors: arnaudbudkiewicz
Tags: chatbot, voice, ai, agents, assistant
Requires at least: 6.4
Tested up to: 6.9
Requires PHP: 8.1
Stable tag: 0.3.11
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A chat and voice assistant for your visitors, and a Personal Agent Protocol endpoint for their AI agents.

== Description ==

Doorman.ai gives your site a concierge desk that is open to people and to their AI agents.

* Chat for visitors, answered from your pages, posts, and products.
* Voice for visitors. Voice provider is xAI (the default) or Deepgram's Voice Agent API. Chat stays on the provider you configure. A Deepgram key is saved on the settings page (masked after save) or set as DOORMAN_AI_DEEPGRAM_API_KEY in wp-config.php. The browser only receives a short-lived token. Voice region is Global, United States, European Union, Australia, or India.
* A choice of where the chat button sits: bottom right (the default), bottom left, bottom center, middle right, or middle left.
* A Personal Agent Protocol endpoint, so a person's AI agent can find your site and ask its assistant questions.
* Account sign-in for AI agents: a customer can connect their agent to their account, and the assistant then answers questions about their own orders (status, items, totals, shipping, and tracking) with WooCommerce. Read-only: agents can't change, cancel, or place orders.
* Capabilities under Settings → Doorman.ai. Turn each module on or off: signed-in order lookup, lead capture and human handoff (a name, an email, and a short summary, sent only after the visitor confirms), and, with WooCommerce, Deeper WooCommerce (guest order check by order number and billing email, live price, stock, and variations, and a one-click add to cart). An add-on registers another capability with the doorman_ai_register_capabilities hook.

Install, activate, paste an API key.

Copyright (C) 2026 Arnaud Budkiewicz.

== External services ==

This plugin sends data to the AI provider you configure, by default xAI (https://x.ai).

* When a visitor or a personal agent asks a question, the conversation and matching text from your public pages are sent to the provider's chat API to write a reply.
* When a visitor starts a voice call with xAI, your server asks xAI for a short-lived token, and the visitor's browser then sends microphone audio directly to xAI.
* When Voice provider is Deepgram (https://deepgram.com), your server asks Deepgram for a short-lived token at https://api.deepgram.com/v1/auth/grant with Authorization: Token. The Deepgram API key stays on the server. The visitor's browser then connects to the Voice Agent WebSocket for the region you chose (global wss://agent.deepgram.com/v1/agent/converse, or the United States, European Union, Australia, or India endpoint) and sends microphone audio there. Chat still uses the AI provider configured above. The chat API key is not included in the voice session. A custom model address, if set, is a URL only.

See https://x.ai for xAI's terms of service and privacy policy, and https://deepgram.com for Deepgram's.

When a personal agent contacts your site, the plugin fetches that agent's public identity document and keys from the address the agent gives, to verify its requests.

To look for a new version of this plugin, the site asks https://api.github.com/repos/drmn-ai/wp-doorman-ai/releases/latest and, when you update, downloads doorman-ai.zip from that GitHub release. The request sends the plugin version and your site address in the User-Agent. It does not send API keys, visitor conversations, or account data. See https://docs.github.com/en/site-policy/privacy-policies/github-general-privacy-statement for GitHub's privacy statement.

When a customer connects their AI agent to their account, the assistant's replies to that agent are written with the customer's name, email address, and recent orders, which are sent to your AI provider with the question. That account context is sent only for a customer who connected an agent. A visitor who has not connected an agent can still check one order in the chat or on a voice call, with Deeper WooCommerce, by giving its number and the billing email. A successful check sends a limited summary (the items, total, shipping summary, and tracking) to the provider that is answering, including Deepgram when that is the voice provider. It does not include the billing email, phone, or street address.

== Connecting an AI agent to an account ==

When an agent needs a customer's account, it sends them to a page on your site (/doorman-ai/authorize, or /doorman-ai/device with a short code). The customer signs in to your site as usual, sees which agent is asking, its domain, and what it will see, and chooses Allow or Don't allow. They get an email after each connection, and can disconnect agents at /doorman-ai/connections, linked from their profile and from WooCommerce's My Account menu.

Offered access:

* account:read: the account's name and email address.
* orders:read (with WooCommerce): the account's own orders, with tracking numbers from WooCommerce Shipment Tracking, Advanced Shipment Tracking, AfterShip, and YITH Order Tracking.

Turn sign-in off under Settings → Doorman.ai → Account sign-in. Agents already connected keep working until the customer disconnects them. Developers can change the scopes with the doorman_ai_scopes filter and the account information with doorman_ai_account_facts.

== Upgrading from Open Concierge ==

Doorman.ai is the new name of Open Concierge. WordPress sees it as a new plugin, so:

1. Install and activate Doorman.ai. It stays idle while Open Concierge is active.
2. Deactivate Open Concierge. Doorman.ai then copies its settings and takes over its conversation log.
3. Check Settings → Doorman.ai, then delete Open Concierge.

Personal agents find the new endpoint through /.well-known/poppy.json on their next visit. An OPEN_CONCIERGE_API_KEY constant in wp-config.php keeps working; DOORMAN_AI_API_KEY is the new name. Deepgram voice uses DOORMAN_AI_DEEPGRAM_API_KEY, which is separate from the chat key.

== Changelog ==

= 0.3.11 =
* Lead capture accepts a Contact Form 7 hash id, such as 4a448d5, as well as an older numeric id. Contact Form 7 5.8 and later use these hashes in their shortcodes. Forwarding passes the id through unchanged, so a hash that starts with 0 keeps its leading zero, and a hash that isn't found is not looked up as another post.
* During a voice call, the message box sits on its own row above End call, Mute and Send, so its placeholder is no longer cut off.

= 0.3.10 =
* WordPress checks GitHub Releases for a newer doorman-ai.zip. A new version shows on Plugins and on Dashboard → Updates, and updates with one click. A copy from before this version cannot run that check: upload this zip once, and later releases update on their own.
* View version details shows the notes for that release.
* Enable auto-updates uses WordPress's own updater. The check also runs during WP-Cron, so an automatic update can install when nobody is in the dashboard.

= 0.3.9 =
* Settings → Doorman.ai is now four tabs in one form: Assistant & Widget, Chat & Voice, Requests & Agents, and Alerts & Limits. Switching tabs and saving keeps every field. The open tab stays in the page address. Without JavaScript, every section stays visible and still saves.
* Chat provider is xAI (Grok), OpenAI, or a custom OpenAI-compatible address. Choosing xAI or OpenAI fills in that provider's address and default model (grok-4.7 at https://api.x.ai/v1, gpt-5.5 at https://api.openai.com/v1), including when JavaScript is off. Custom keeps an address and model you type.
* Model and voice fields are dropdowns of documented choices, each with Custom… for a value that is not in the list. A saved id that is not listed is kept. xAI voice offers eve, ara, rex, sal, and leo. Deepgram lists its speech models, think models, Aura and Flux voices, and region.
* The install zip leaves out Composer and PHPUnit files, vendor/, and the PHPUnit cache.

= 0.3.8 =
* Voice can use Deepgram's Voice Agent API as well as xAI. Choose it under Settings → Doorman.ai → Voice provider. xAI stays the default, so existing voice setups keep working.
* A Deepgram API key can be saved on the settings page, where it is masked after saving, or defined as DOORMAN_AI_DEEPGRAM_API_KEY in wp-config.php. The browser only receives a short-lived token.
* Deepgram settings cover the speech model (default nova-3), the think provider and model, the Aura voice (default aura-2-thalia-en), the voice region, and an optional custom OpenAI-compatible model address. Those fields stay hidden while xAI is selected.
* The Status checklist mints a Deepgram token when Deepgram is the voice provider, so a bad key shows up there.

= 0.3.7 =
* Cheaper replies with the AI provider's prompt cache. The instructions and site information now come first and stay the same on every request, so xAI (and OpenAI) bill them at the lower cached rate after the first message. The pages found for each question go just before the latest message instead of inside the instructions.
* On xAI, each chat and each personal agent conversation now sends its own conversation id (x-grok-conv-id), so all of its requests reach the same cache. Website chats use a random id from the widget, hashed before it leaves your site.
* Long chats are cut from the start in steps of 6 messages (website, up to 16) or 10 (personal agents, up to 30) instead of one at a time, so the start of each request stays the same for several turns.
* Settings: a new Prompt cache row in Status shows the last 7 days of requests, prompt tokens, how many came from the cache, and reply tokens.

= 0.3.6 =
* New: alerts when the AI provider stops answering. When chat, voice, or agent replies fail because the account is out of credit, the key is refused, or the model is unknown, the site's admins get an email right away. Rate limits, provider errors, and timeouts count after 3 failures in a row. At most one email per problem every 6 hours, and one more when the assistant answers again.
* While it lasts, a notice shows on every wp-admin screen for administrators, with what went wrong, what to do, and a Check again button. Each person can dismiss it until the next problem.
* Settings: new Alerts section (on by default; send to the admin email or another address, optionally to every administrator). The last 30 alerts are listed at the bottom of the settings page, with whether the email went out, in case the site can't send email.
* While it's down, the plugin asks the provider again every hour, so a fix is noticed without visitor traffic.
* Visitors and personal agents now get a clear message that the assistant is unavailable, instead of a generic error, and the widget leaves that message out of the conversation it sends back.
* The settings page's AI provider check now says what to do for each kind of failure.

= 0.3.5 =
* Links in the assistant's chat replies are now clickable and open in a new tab.
* New: Requests from visitors (off by default). In the chat, the assistant can take a request such as booking a consultation: it asks for a name, an email or phone, and what you set under "What to ask for", reads the details back, and only after the visitor confirms, emails them to you. It never books or promises anything. Requests are also listed on the settings page, with whether the email went out, and are kept on your site (the last 50) until you delete the plugin.
* At most 3 requests per visitor and 30 per site each day.

= 0.3.4 =
* New setting: Widget position, under Settings → Doorman.ai → On your website. Bottom right is the default. Bottom left, bottom center, middle right, and middle left move the button clear of another chat bubble, such as WhatsApp or live chat. On a narrow screen the middle positions drop to the bottom of that side.
* Developers can override the position on one page with the doorman_ai_widget_position filter. An empty or unknown value is treated as bottom right.
* The voice site-search endpoint now accepts requests only from this site's own pages, the same way chat and voice session requests do.
* A chat link can ask a question for the visitor: end it with #doorman-chat= and the question, or add a data-doorman-ask attribute. The chat opens and sends it.
* New setting, Chat links (on by default): a plain #doorman-chat link sends its own text, such as "Book a style consultation", as the first question. Each question is one chat reply on your AI account.
* The same question isn't sent twice on one page view, and a question in the page address isn't sent again on reload.

= 0.3.3 =
* The plugin's name is now written Doorman.ai, in the plugins list, under Settings, and in its notices. Nothing else changes: same folder, settings, tables, and endpoints, so it updates in place.

= 0.3.2 =
* Any link to #doorman-chat, or any element with the class doorman-ai-open, now opens the chat. Use it to make a page button start a conversation. A link from another page, such as /#doorman-chat, opens the chat when that page loads.

= 0.3.1 =
* New setting: Longest reply (tokens), 1,500 by default. It caps what one chat or agent reply can cost. With xAI, Grok also reasons at low effort, since reasoning is billed too. A provider that refuses these fields is asked again without them.
* The protocol validator's test messages get a fixed answer, with no AI call, so running the validator no longer spends AI credit or the daily reply allowance.

= 0.3.0 =
* AI agents can sign in to a customer's account, with the customer's consent, by Direct Sign-In or Device Sign-In (Personal Agent Protocol 1.0, section 4). The site publishes OAuth metadata at /.well-known/oauth-protected-resource and /.well-known/oauth-authorization-server.
* With WooCommerce, a signed-in agent can ask about the customer's own orders: status, items, totals, shipping, and tracking. Read-only. Tracking numbers from WooCommerce Shipment Tracking, Advanced Shipment Tracking, AfterShip, and YITH Order Tracking are included, and an order older than the 50 most recent is found when the customer gives its number.
* When a question needs the account, the assistant asks the agent to sign in (an authorization event), and a conversation that used an account stays with that account.
* Customers see and disconnect their connected agents at /doorman-ai/connections, and get an email for each new connection.
* New setting: Account sign-in (on by default).

= 0.2.2 =
* Table repair no longer depends on the MySQL GET_LOCK function, which some shared hosts block. A row in the options table now guards it.
* When the database refuses to create a table, the settings page shows what the database said, and explains a missing CREATE right (for example an OVH Web Cloud DB user set to Read / Write instead of Admin).

= 0.2.1 =
* Fixed: switching from Open Concierge could lose database tables when several page loads arrived at the same moment, after which every personal agent was refused with "This Session JWT was already used." The move now runs in one page load at a time.
* Doorman.ai now checks its tables on update and repairs them: it creates missing ones, adopts an Open Concierge table left behind, and sets a table in an old layout aside under a new name, so its data is kept, before starting a fresh one.
* A database that refuses a write now gets a server_error answer, a line in the PHP error log, and an immediate repair, rather than being reported to the agent as a replayed Session JWT.
* Settings → Doorman.ai shows a Database row with the state of the tables and any recent repair.

= 0.2.0 =
* Renamed from Open Concierge to Doorman.ai, with a one-time move of the old settings and data.
* /.well-known/poppy.json is served only on the site's own host, so organization.domain always matches the host that served it. Requests on any other host, such as the bare domain of a www site, redirect there.

= 0.1.0 =
* First version.
