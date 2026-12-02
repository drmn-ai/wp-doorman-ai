=== DooRMaN.ai ===
Contributors: (add your WordPress.org username)
Tags: chatbot, voice, ai, agents, assistant
Requires at least: 6.4
Tested up to: 6.9
Requires PHP: 8.1
Stable tag: 0.2.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A chat and voice assistant for your visitors, and a Personal Agent Protocol endpoint for their AI agents.

== Description ==

DooRMaN.ai gives your site a concierge desk that is open to people and to their AI agents.

* Chat for visitors, answered from your pages, posts, and products.
* Voice for visitors, using xAI's Grok Voice API.
* A Personal Agent Protocol endpoint, so a person's AI agent can find your site and ask its assistant questions.

Install, activate, paste an API key.

== External services ==

This plugin sends data to the AI provider you configure, by default xAI (https://x.ai).

* When a visitor or a personal agent asks a question, the conversation and matching text from your public pages are sent to the provider's chat API to write a reply.
* When a visitor starts a voice call, your server asks the provider for a short-lived token, and the visitor's browser then sends microphone audio directly to the provider.

See https://x.ai for xAI's terms of service and privacy policy.

When a personal agent contacts your site, the plugin fetches that agent's public identity document and keys from the address the agent gives, to verify its requests.

== Upgrading from Open Concierge ==

DooRMaN.ai is the new name of Open Concierge. WordPress sees it as a new plugin, so:

1. Install and activate DooRMaN.ai. It stays idle while Open Concierge is active.
2. Deactivate Open Concierge. DooRMaN.ai then copies its settings and takes over its conversation log.
3. Check Settings → DooRMaN.ai, then delete Open Concierge.

Personal agents find the new endpoint through /.well-known/poppy.json on their next visit. An OPEN_CONCIERGE_API_KEY constant in wp-config.php keeps working; DOORMAN_AI_API_KEY is the new name.

== Changelog ==

= 0.2.2 =
* Table repair no longer depends on the MySQL GET_LOCK function, which some shared hosts block. A row in the options table now guards it.
* When the database refuses to create a table, the settings page shows what the database said, and explains a missing CREATE right (for example an OVH Web Cloud DB user set to Read / Write instead of Admin).

= 0.2.1 =
* Fixed: switching from Open Concierge could lose database tables when several page loads arrived at the same moment, after which every personal agent was refused with "This Session JWT was already used." The move now runs in one page load at a time.
* DooRMaN.ai now checks its tables on update and repairs them: it creates missing ones, adopts an Open Concierge table left behind, and sets a table in an old layout aside under a new name, so its data is kept, before starting a fresh one.
* A database that refuses a write now gets a server_error answer, a line in the PHP error log, and an immediate repair, rather than being reported to the agent as a replayed Session JWT.
* Settings → DooRMaN.ai shows a Database row with the state of the tables and any recent repair.

= 0.2.0 =
* Renamed from Open Concierge to DooRMaN.ai, with a one-time move of the old settings and data.
* /.well-known/poppy.json is served only on the site's own host, so organization.domain always matches the host that served it. Requests on any other host, such as the bare domain of a www site, redirect there.

= 0.1.0 =
* First version.
