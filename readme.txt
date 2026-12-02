=== Open Concierge ===
Contributors: (add your WordPress.org username)
Tags: chatbot, voice, ai, agents, assistant
Requires at least: 6.4
Tested up to: 6.9
Requires PHP: 8.1
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A chat and voice assistant for your visitors, and a Personal Agent Protocol endpoint for their AI agents.

== Description ==

Open Concierge gives your site a concierge desk that is open to people and to their AI agents.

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

== Changelog ==

= 0.1.0 =
* First version.
