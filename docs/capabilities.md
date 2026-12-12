# Capabilities

A capability is one self-contained module: a title, an on/off switch, its own settings, the lines it adds to the assistant's instructions, the tools it offers, any REST routes, anything it adds to the chat widget, and an entry in `/.well-known/poppy.json`.

Doorman.ai ships three:

| Id | What it does |
|---|---|
| `woocommerce-orders` | Signed-in order lookup. On by default when WooCommerce is active. This is the lookup that was already there: a personal agent connected to a customer account can read that customer's orders. Turning it off removes `orders:read` and leaves account sign-in on. |
| `lead-capture` | Lead capture and human handoff. On by default. The assistant offers to take a name, an email, and a short summary when it cannot answer, or when the visitor asks for a person, a quote, or a follow-up. It sends the lead only after the visitor confirms. |
| `woocommerce` | Deeper WooCommerce. On by default when WooCommerce is active. Guest order lookup (order number and billing email, both required), live price, sale price, stock, and variations, and a one-click add-to-cart button in the chat. |

Settings for every capability are stored in the `doorman_ai_settings` option, under `capabilities[<id>]`. A missing row means the capability's default. Saving the settings page writes the toggle and the fields.

The same interface is what an add-on uses. Hook `doorman_ai_register_capabilities` and nothing in core has to change for a new capability to show up under **Settings → Doorman.ai → Capabilities**.

Tools whose `channels` include `voice` are offered on both voice providers, xAI and Deepgram. The widget runs them on either call. Lead capture on a call uses the `capture_lead` tool so the assistant does not read a markup tag aloud. Deeper WooCommerce's guest order, product, and add-to-cart tools are included the same way. Public site search (`search_site`) is added to every voice session, separate from these capabilities. Deepgram setup, including `DOORMAN_AI_DEEPGRAM_API_KEY` and the regional Voice Agent sockets, is in [Installing Doorman.ai](install.md).

## Registering a capability from an add-on

Add the hook from the add-on's main file. WordPress loads every active plugin before `plugins_loaded`, and Doorman.ai fires the hook at priority 20 of that action, so the hook is in place in time.

```php
<?php
/**
 * Plugin Name: Hours for Doorman.ai
 */

// The class is created inside the hook. Declaring it here would fatal if this add-on
// loads before Doorman.ai, or while Doorman.ai is inactive.
add_action( 'doorman_ai_register_capabilities', function ( $registry ) {
	$registry->register( new class( \DoormanAi\WordPress\Plugin::instance() ) extends \DoormanAi\WordPress\Capabilities\PluginCapability {

		public function id(): string {
			return 'shop-hours'; // a letter, then letters, digits, or hyphens
		}

		public function title(): string {
			return 'Opening hours';
		}

		public function description(): string {
			return 'Tells the assistant when the shop is open.';
		}

		public function meta(): array {
			return array(
				'source' => 'addon', // bundled, or addon
				'tier'   => 'pro',   // core, pro, or any short label
			);
		}

		public function available(): bool {
			return true; // return false when a dependency, such as another plugin, is missing
		}

		public function requirement(): string {
			return ''; // shown when available() is false
		}

		public function prompt( array $context ): array {
			// Stable for a channel. Nothing from the current question: this text is cached with the instructions.
			if ( 'web' !== ( $context['channel'] ?? 'web' ) ) {
				return array();
			}
			return array( 'The shop is open 9:00 to 17:00 on weekdays. Say so when someone asks about hours.' );
		}

		public function tools( array $context ): array {
			return array(
				array(
					'name'        => 'shop_hours',
					'description' => 'Returns the shop opening hours.',
					'parameters'  => array(
						'type'       => 'object',
						'properties' => (object) array(),
					),
					'channels'    => array( 'web', 'voice', 'agent' ),
					'handle'      => array( $this, 'hours' ),
				),
			);
		}

		public function hours( array $args, array $context ): array {
			return array( 'message' => 'Open 9:00 to 17:00 on weekdays.' );
		}

		public function discovery(): array {
			return array(
				'title'       => 'Opening hours',
				'description' => 'The assistant can say when the shop is open.',
				'source'      => 'addon',
				'tier'        => 'pro',
			);
		}

		public function fields(): array {
			return array(
				array(
					'key'   => 'note',
					'type'  => 'text', // text, email, url, number, or textarea
					'label' => 'Note',
					'help'  => 'Optional. Shown under the capability on the settings page.',
				),
			);
		}

		public function sanitize( array $input, array $old ): array {
			$out         = parent::sanitize( $input, $old ); // keeps the saved on/off toggle
			$out['note'] = sanitize_text_field( (string) ( $input['note'] ?? '' ) );
			return $out;
		}
	} );
} );
```

`register()` returns false when the id is invalid or already taken. The first registration wins, so an add-on cannot replace a bundled capability by reusing its id.

`PluginCapability` reads the saved toggle, so turning the capability off on the settings page actually turns it off. `AbstractCapability` is the same interface with empty defaults, for code that is not running inside WordPress. The interface is `DoormanAi\Core\Capability`. Override only what the capability uses.

| Method | When it is used |
|---|---|
| `prompt()` | Lines added to the assistant's instructions, before the site information, for chat, voice, and personal agents. |
| `tools()` | Functions the model may call. A handler is `function (array $args, array $context): array`. An `action` key on the result becomes a button in the chat widget. |
| `registerRoutes()` | Called on `rest_api_init` while the capability is on. |
| `discovery()` | One object in `poppy.json`'s `capabilities` array. The registry sets `id`. |
| `widget()` | Merged into the configuration the chat widget receives. |
| `boot()` | Hooks that must exist even while the capability is off, such as an admin action that deletes old records. |
| `adminAfter()` | Markup after the settings form, for example a list of saved leads. |

`enabled()` is true only when the site owner left the capability on and `available()` is true. `wantsEnabled()` is the saved toggle on its own, so a missing dependency does not wipe the owner's choice.

## Lead capture

The website chat can end a confirmed reply with:

```text
[[lead: {"name":"Ada","email":"ada@example.com","summary":"A quote for two shirts"}]]
```

Voice uses the `capture_lead` tool instead, so the assistant never reads the brackets aloud. The page URL is taken from the widget, without its query string or fragment, so an order key on a checkout page is not stored. A lead is stored in `{prefix}doormanai_leads`, emailed to the address in the capability settings or to the admin email, and listed under **Recent leads** with delete and CSV export.

Limits: 5 leads per visitor and 50 for the site, each UTC day.

After a lead row is saved, Doorman.ai fires `doorman_ai_lead_captured` with the lead array (`name`, `email`, `summary`, `page`, `channel`, `id`). The action does not fire when the row could not be stored. Return false from `doorman_ai_lead_email` to skip the email.

A webhook, when set, is an `https` URL. The JSON body is filterable with `doorman_ai_lead_webhook_payload`. Private and loopback addresses are refused.

When a form id is set, these actions fire with the lead and the form id. The Contact Form 7 id is a hash such as `4a448d5` (Contact Form 7 5.8 and newer) or a legacy numeric post id. A hash that contains a letter, or a digit-only hash with a leading zero such as `0123456`, is passed to the action as that string. An all-digit id with no leading zero is still passed as an integer, so an existing listener keeps the same type. WPForms, Gravity Forms, and Fluent Forms stay numeric.

| Setting | Action | Optional storage |
|---|---|---|
| Contact Form 7 | `doorman_ai_lead_forward_contact_form_7` | With Flamingo, also stored as an inbound message |
| WPForms | `doorman_ai_lead_forward_wpforms` | `doorman_ai_lead_wpforms_fields` returns the fields to store |
| Gravity Forms | `doorman_ai_lead_forward_gravity_forms` | `doorman_ai_lead_gravity_entry` returns the entry fields, including field ids |
| Fluent Forms | `doorman_ai_lead_forward_fluent_forms` | `doorman_ai_lead_fluent_response` returns the response to store |

Field ids differ per form, so the filters start empty and storage runs only when a filter returns fields. The actions are the stable hook. Webhook and form forwarding run after the response when the server can finish the request first.

```php
add_filter( 'doorman_ai_lead_gravity_entry', function ( $fields, $lead, $form_id ) {
	return array(
		'1' => $lead['name'],
		'2' => $lead['email'],
		'3' => $lead['summary'],
	);
}, 10, 3 );
```

## Deeper WooCommerce

Three tools:

| Tool | Channels | What it returns |
|---|---|---|
| `lookup_product` | chat, voice, personal agents | Live price, regular price, sale price, currency, stock, and variations (size, color, and so on) for a published product. |
| `lookup_guest_order` | chat, voice | Status, date, items, total, shipping, and tracking, only when the order number and the billing email both match. This includes an order placed on an account: it is the same check as WooCommerce's order tracking form. A missing order and a wrong email are the same reply. The billing email, phone, and street address are not included. |
| `prepare_add_to_cart` | chat, voice | A button in the widget. The item is added when the visitor clicks, through `POST /wp-json/doorman-ai/v1/cart/add`, which uses the visitor's WooCommerce cart. If that call cannot run, the button falls back to a `?add-to-cart=` URL. |

Guest order lookup allows 8 checks per visitor every 10 minutes. The chat can also end a reply with `[[add-to-cart: {"product_id":10,"variation_id":11,"quantity":1}]]`. The ids are checked against the live product before a button is shown.

Signed-in agents still cannot see guest orders. That lookup is only the order whose number and billing email the visitor just gave.

## Personal Agent Protocol

Active capabilities are published on `/.well-known/poppy.json` as a `capabilities` array. Each entry has `id`, `title`, `description`, `source`, and `tier`. Signed-in order lookup also lists `scopes: ["orders:read"]`. The `doorman_ai_poppy_json` filter still runs after this and can change the document.

Copyright (C) 2026 Arnaud Budkiewicz.
