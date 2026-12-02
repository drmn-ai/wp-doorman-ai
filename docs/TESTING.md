# Testing against the Personal Agent Protocol validator

The protocol ships a validator that acts as a test Personal Agent. It needs Node 22.18 or later.

```sh
git clone https://github.com/personal-agent-protocol/personal-agent-protocol
cd personal-agent-protocol

# 1. Create a test agent identity. Host the two public files it names (agent.json, jwks.json)
#    at an HTTPS location you control. The private key stays on your machine.
node kit/company/validate/index.ts keygen --base-url https://example.org/poppy-test

# 2. Run the checks against a site that has DooRMaN.ai active.
node kit/company/validate/index.ts check https://your-site.example
```

Use a staging site if you can. The validator starts real conversations with the text
"Validator test message. Please ignore." and closes them at the end. Each one uses a reply
from your daily allowance.

## What a local run looks like

DooRMaN.ai is developed against a local WordPress served over HTTPS with a test certificate.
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
