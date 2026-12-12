# Testing

Doorman.ai's own repositories are under [https://github.com/drmn-ai/](https://github.com/drmn-ai/). This plugin is [wp-doorman-ai](https://github.com/drmn-ai/wp-doorman-ai). The server for a site that does not run the plugin is [doorman-server](https://github.com/drmn-ai/doorman-server).

## Unit tests

No WordPress is required for the core checks, including Deepgram settings, the `DOORMAN_AI_DEEPGRAM_API_KEY` override, token grant errors, GitHub release updates, and the widget's xAI and Deepgram voice protocol:

```sh
php -l doorman-ai.php
php tests/run.php
composer install
vendor/bin/phpunit
node tests/widget-links.test.mjs
node tests/widget-cart.test.mjs
node tests/widget-window.test.mjs
node tests/widget-voice.test.mjs
node tests/widget-composer.test.mjs
scripts/build-zip.sh
```

`php tests/wordpress/run.php /path/to/wordpress` runs the database tests against a throwaway WordPress with Doorman.ai active.

## The Personal Agent Protocol validator

The protocol ships a validator that acts as a test Personal Agent. It needs Node 22.18 or later. The validator lives in the protocol repository, which is not a Doorman.ai repository:

```sh
git clone https://github.com/personal-agent-protocol/personal-agent-protocol
cd personal-agent-protocol

# 1. Create a test agent identity. Host the two public files it names (agent.json, jwks.json)
#    at an HTTPS location you control. The private key stays on your machine.
node kit/company/validate/index.ts keygen --base-url https://example.org/poppy-test

# 2. Run the checks against a site that has Doorman.ai active.
node kit/company/validate/index.ts check https://your-site.example
```

Use a staging site if you can. The validator starts real conversations with the text
"Validator test message. Please ignore." and closes them at the end. Since 0.3.1 the site answers
those test messages with a fixed line and doesn't call the AI, so a run costs no AI credit and
doesn't count toward the daily reply allowance.

## What a local run looks like

Doorman.ai is developed against a local WordPress served over HTTPS with a test certificate.
WordPress refuses to fetch from private addresses and unusual ports, which is what you want in
production, so a local run needs a must-use plugin that relaxes that for the test host only:

```php
add_filter( 'http_request_host_is_external', '__return_true' );
add_filter( 'http_allowed_safe_ports', fn( $ports ) => array_merge( $ports, array( 8443 ) ) );
```

Then pass `--allow-private-addresses` to the validator. Never ship those filters.

## Sign-in and orders, end to end

The validator checks the sign-in metadata, client assertions, and token errors, but doesn't sign
in. `tests/e2e/signin.ts` does, on a throwaway WordPress with WooCommerce active:

```sh
cp tests/e2e/fake-brain.php /path/to/wordpress/wp-content/mu-plugins/
FIXTURES=$(php tests/e2e/setup.php /path/to/wordpress)   # two customers and their orders
cd /folder/with/the/validator/.poppy
node /path/to/doorman-ai/tests/e2e/signin.ts /path/to/personal-agent-protocol/kit/company/validate https://your-test-site.example "$FIXTURES"
```

The test agent's agent.json must list a redirect URI on its own domain (keygen adds one). The fake
brain replaces the AI with a script, so the test needs no API key. Never install it on a real site.

## Order lookup cases

`tests/woocommerce/orders.php` checks what a signed-in agent is told about orders: partial and full
refunds, a history of 60 orders (the 50 most recent listed, an older one found when the question
names its number), tracking from WooCommerce Shipment Tracking, Advanced Shipment Tracking,
AfterShip, YITH Order Tracking and plain tracking fields, guest orders and other customers' orders
left out, and large orders. Run it in both of WooCommerce's order storage modes, on a throwaway
site, since it switches storage:

```sh
php tests/woocommerce/orders.php /path/to/wordpress hpos
php tests/woocommerce/orders.php /path/to/wordpress posts
```

Those checks cover signed-in order lookup. Guest order lookup, live price and stock, and add to cart are the Deeper WooCommerce capability. Lead capture is its own capability. All three are capabilities. An add-on registers another one with `doorman_ai_register_capabilities`.

Copyright (C) 2026 Arnaud Budkiewicz.
