# Testing against the Personal Agent Protocol validator

The protocol ships a validator that acts as a test Personal Agent. It needs Node 22.18 or later.

```sh
git clone https://github.com/personal-agent-protocol/personal-agent-protocol
cd personal-agent-protocol

# 1. Create a test agent identity. Host the two public files it names (agent.json, jwks.json)
#    at an HTTPS location you control. The private key stays on your machine.
node kit/company/validate/index.ts keygen --base-url https://example.org/poppy-test

# 2. Run the checks against a site that has Open Concierge active.
node kit/company/validate/index.ts check https://your-site.example
```

Use a staging site if you can. The validator starts real conversations with the text
"Validator test message. Please ignore." and closes them at the end. Each one uses a reply
from your daily allowance.

## What a local run looks like

Open Concierge is developed against a local WordPress served over HTTPS with a test certificate.
WordPress refuses to fetch from private addresses and unusual ports, which is what you want in
production, so a local run needs a must-use plugin that relaxes that for the test host only:

```php
add_filter( 'http_request_host_is_external', '__return_true' );
add_filter( 'http_allowed_safe_ports', fn( $ports ) => array_merge( $ports, array( 8443 ) ) );
```

Then pass `--allow-private-addresses` to the validator. Never ship those filters.
