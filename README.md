# Doorman.ai

A WordPress plugin: a chat and voice assistant for a site's visitors, and a Personal Agent Protocol endpoint for their AI agents.

The chat button sits at the bottom right. **Settings → Doorman.ai → On your website → Widget position** moves it to the bottom left, bottom center, middle right, or middle left, clear of another chat bubble. A page can override that with the `doorman_ai_widget_position` filter.

To set it up, see [Installing Doorman.ai](docs/install.md) and, for shops, [WooCommerce order lookup](docs/woocommerce.md). See `readme.txt` for what it does, `docs/TESTING.md` for running the protocol validator, and `tests/` for the unit tests (`php tests/run.php`). `php tests/wordpress/run.php /path/to/wordpress` runs the database tests (the move from Open Concierge, with many page loads at once, and the table repair) against a throwaway WordPress with Doorman.ai active.

`tests/e2e/` holds the end-to-end test of agent sign-in and the order lookup: it signs in as two customers, runs Direct and Device Sign-In with the validator's test agent, and checks which orders each conversation can see. `tests/woocommerce/orders.php` covers refunds, long order histories, and shipment tracking plugins, in both order storage modes. See `docs/TESTING.md`.
