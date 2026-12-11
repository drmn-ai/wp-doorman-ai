<?php
/**
 * Deeper WooCommerce: guest order lookup, live product data, and add to cart.
 *
 * A separate module from signed-in order lookup, so it can move into its own add-on later.
 * Guest lookup needs both the order number and the billing email, and a miss looks the same
 * as a wrong email. Add to cart puts a button in the chat; the item is added when the visitor clicks.
 *
 * Copyright (C) 2026 Arnaud Budkiewicz
 *
 * @package DoormanAi
 */

declare(strict_types=1);

namespace DoormanAi\WordPress\Capabilities;

defined( 'ABSPATH' ) || exit;

use DoormanAi\Core\ShopCatalog;
use DoormanAi\WordPress\Limits;
use DoormanAi\WordPress\Plugin;
use DoormanAi\WordPress\WpAccounts;

final class WooShop extends PluginCapability {

	public function id(): string {
		return 'woocommerce';
	}

	public function title(): string {
		return __( 'Deeper WooCommerce', 'doorman-ai' );
	}

	public function description(): string {
		return __( 'In the chat and on voice, a visitor can check one order by giving its number and billing email, ask for a live price, sale price, stock, and options such as size or color, and add a product with one click. Both the order number and the email have to match. A wrong email gets the same answer as an unknown order.', 'doorman-ai' );
	}

	public function meta(): array {
		return array(
			'source' => 'bundled',
			'tier'   => 'core',
		);
	}

	public function available(): bool {
		return WpAccounts::shop();
	}

	public function requirement(): string {
		return __( 'WooCommerce needs to be active.', 'doorman-ai' );
	}

	public function defaultEnabled(): bool {
		return true;
	}

	public function prompt( array $context ): array {
		return self::instructions( (string) ( $context['channel'] ?? 'web' ) );
	}

	/** @return array<int,string> */
	public static function instructions( string $channel ): array {
		$lines = array(
			'For any question about a product\'s price, sale price, stock, or options such as size or color, call lookup_product before you answer. Quote only the figures it returns. If it finds nothing, say you could not find that product. Never invent a price, a discount, or availability.',
		);
		if ( 'agent' !== $channel ) {
			$lines[] = 'When a visitor who is not signed in asks about an order, ask for the order number and the billing email, then call lookup_guest_order with both. If it reports no match, say the order number and billing email did not match. Do not guess which one was wrong, and do not say whether an order with that number exists.';
		}
		if ( 'web' === $channel || 'voice' === $channel ) {
			$lines[] = 'When they want a product you just looked up and it is purchasable, call prepare_add_to_cart with its product id and, for a variation, the variation id. A button is added to the chat. Say they can add it in one click. Do not say it is already in the cart. You can also end a website reply with [[add-to-cart: {"product_id":0,"variation_id":0,"quantity":1}]] using ids from lookup_product, instead of the tool, but not both.';
		}
		return $lines;
	}

	public function tools( array $context ): array {
		$object = array( 'type' => 'object' );
		return array(
			array(
				'name'        => 'lookup_product',
				'description' => 'Look up a published WooCommerce product by name, id, or SKU. Returns live price, regular price, sale price, currency, stock, and variations such as size and color.',
				'parameters'  => $object + array(
					'properties' => array(
						'query'      => array( 'type' => 'string', 'description' => 'Product name, id, or SKU' ),
						'product_id' => array( 'type' => 'integer', 'description' => 'Product id, when already known' ),
					),
				),
				'channels'    => array( 'web', 'voice', 'agent' ),
				'handle'      => array( $this, 'lookupProduct' ),
			),
			array(
				'name'        => 'lookup_guest_order',
				'description' => 'Look up one order for a visitor who is not signed in. Requires the order number and the billing email. Returns a summary only when both match. A missing order and a wrong email look the same.',
				'parameters'  => $object + array(
					'properties' => array(
						'order_number' => array( 'type' => 'string' ),
						'email'        => array( 'type' => 'string', 'description' => 'Billing email address' ),
					),
					'required'   => array( 'order_number', 'email' ),
				),
				'channels'    => array( 'web', 'voice' ),
				'handle'      => array( $this, 'lookupGuest' ),
			),
			array(
				'name'        => 'prepare_add_to_cart',
				'description' => 'Show a one-click add-to-cart button for a product that lookup_product just returned. Does not add the item; the visitor adds it by clicking.',
				'parameters'  => $object + array(
					'properties' => array(
						'product_id'   => array( 'type' => 'integer' ),
						'variation_id' => array( 'type' => 'integer', 'description' => 'Required for a variable product. 0 for a simple product.' ),
						'quantity'     => array( 'type' => 'integer' ),
					),
					'required'   => array( 'product_id' ),
				),
				'channels'    => array( 'web', 'voice' ),
				'handle'      => array( $this, 'prepareAdd' ),
			),
		);
	}

	public function discovery(): array {
		return array(
			'title'       => $this->title(),
			'description' => __( 'Visitors can check one order with its number and billing email, ask for live price and stock, and add a product to the cart. Guest orders stay hidden from a signed-in agent.', 'doorman-ai' ),
			'source'      => 'bundled',
			'tier'        => 'core',
		);
	}

	public function widget(): array {
		return array( 'cart' => true );
	}

	public function registerRoutes(): void {
		register_rest_route(
			Plugin::NAMESPACE,
			'/cart/add',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'cartAdd' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * @param array<string,mixed> $args
	 * @param array<string,mixed> $context
	 * @return array<string,mixed>
	 */
	public function lookupProduct( array $args, array $context ): array {
		unset( $context );
		if ( ! WpAccounts::shop() ) {
			return array( 'message' => 'This site has no shop.' );
		}
		if ( ! $this->plugin->limits()->allow( ShopCatalog::productBucket( Limits::visitor() ), ShopCatalog::PRODUCT_LIMIT, ShopCatalog::LOOKUP_WINDOW ) ) {
			return array( 'message' => 'Product lookup is busy. Try again in a few minutes.' );
		}
		$id       = isset( $args['product_id'] ) && is_numeric( $args['product_id'] ) ? (int) $args['product_id'] : 0;
		$query    = trim( (string) ( $args['query'] ?? '' ) );
		$products = $id > 0 ? array_values( array_filter( array( $this->loadPublished( $id ) ) ) ) : $this->search( $query );
		if ( ! $products ) {
			return array(
				'message'  => 'No matching published product was found.',
				'products' => array(),
			);
		}
		$described = array();
		foreach ( array_slice( $products, 0, 5 ) as $product ) {
			$described[] = ShopCatalog::describe( $this->normalize( $product ) );
		}
		return array(
			'message'  => 'Live shop data. Quote only these prices and stock figures.',
			'products' => $described,
		);
	}

	/**
	 * Order number plus billing email, including an order placed on an account.
	 * That is the same check as WooCommerce's order tracking form. A signed-in agent
	 * still cannot see guest orders; this path does not use the account connection.
	 *
	 * @param array<string,mixed> $args
	 * @param array<string,mixed> $context
	 * @return array<string,mixed>
	 */
	public function lookupGuest( array $args, array $context ): array {
		unset( $context );
		if ( ! WpAccounts::shop() ) {
			return array( 'message' => 'This site has no shop.' );
		}
		if ( ! $this->plugin->limits()->allow( ShopCatalog::guestBucket( Limits::visitor() ), ShopCatalog::GUEST_LIMIT, ShopCatalog::GUEST_WINDOW ) ) {
			return array( 'message' => 'Too many order lookups. Ask the visitor to wait a few minutes and try again.' );
		}
		$number = ShopCatalog::orderNumber( (string) ( $args['order_number'] ?? '' ) );
		$email  = trim( (string) ( $args['email'] ?? '' ) );
		if ( '' === $number || ! \DoormanAi\Core\Lead::email( $email ) ) {
			return array( 'message' => 'Ask for the order number and the billing email address used at checkout. Both are required.' );
		}
		$order = $this->findGuestOrder( $number );
		return ShopCatalog::guestResult( $order ? $this->plainOrder( $order ) : null, $email );
	}

	/**
	 * @param array<string,mixed> $args
	 * @param array<string,mixed> $context
	 * @return array<string,mixed>
	 */
	public function prepareAdd( array $args, array $context ): array {
		unset( $context );
		$item = ShopCatalog::cartItem( $args );
		if ( null === $item ) {
			return array( 'message' => 'Say which product to add, using the id from lookup_product. Do not say a button was added.' );
		}
		$action = $this->actionFor( $item );
		if ( null === $action ) {
			return array( 'message' => 'That product or variation is not available to add. Do not offer a button.' );
		}
		return array(
			'message' => 'A button was added to the chat. Tell the visitor they can add it in one click. Do not say it is already in the cart.',
			'action'  => $action,
		);
	}

	/**
	 * Validates a marker or tool request against the live product and returns a widget action.
	 *
	 * @param array{product_id:int,variation_id:int,quantity:int} $item
	 * @return array<string,mixed>|null
	 */
	public function actionFor( array $item ): ?array {
		$product = $this->loadPublished( $item['product_id'] );
		if ( ! $product ) {
			return null;
		}
		return ShopCatalog::addToCartAction( $this->normalize( $product ), $item['variation_id'], $item['quantity'], home_url( '/' ) );
	}

	public function cartAdd( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! $this->browserOrigin( $request ) ) {
			return $this->cartFail( 403, __( 'This endpoint is for this website\'s own widget.', 'doorman-ai' ) );
		}
		if ( ! $this->plugin->limits()->allow( ShopCatalog::cartBucket( Limits::visitor() ), ShopCatalog::CART_LIMIT, ShopCatalog::LOOKUP_WINDOW ) ) {
			return $this->cartFail( 429, __( 'Too many cart updates. Please wait a few minutes.', 'doorman-ai' ) );
		}
		$item = ShopCatalog::cartItem(
			array(
				'product_id'   => $request->get_param( 'product_id' ),
				'variation_id' => $request->get_param( 'variation_id' ),
				'quantity'     => $request->get_param( 'quantity' ),
			)
		);
		if ( null === $item ) {
			return $this->cartFail( 400, __( 'That product cannot be added.', 'doorman-ai' ) );
		}
		$result = $this->addToCart( $item['product_id'], $item['variation_id'], $item['quantity'] );
		$status = ! empty( $result['ok'] ) ? 200 : 400;
		$body   = array(
			'message' => (string) ( $result['message'] ?? '' ),
			'count'   => (int) ( $result['count'] ?? 0 ),
		);
		if ( isset( $result['code'] ) ) {
			$body['code'] = $result['code'];
		}
		if ( isset( $result['url'] ) && 'cart_unavailable' === ( $result['code'] ?? '' ) ) {
			$body['url'] = $result['url'];
		}
		$response = new \WP_REST_Response( $body, $status );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * Adds the product to the visitor's WooCommerce cart during this request (the browser sent the cart cookie).
	 *
	 * @return array{ok:bool,message:string,count?:int,code?:string,url?:string}
	 */
	public function addToCart( int $productId, int $variationId, int $quantity ): array {
		$product = $this->loadPublished( $productId );
		$action  = $product ? ShopCatalog::addToCartAction( $this->normalize( $product ), $variationId, $quantity, home_url( '/' ) ) : null;
		if ( ! $product || null === $action ) {
			return array(
				'ok'      => false,
				'message' => __( 'That product cannot be added.', 'doorman-ai' ),
			);
		}
		if ( ! function_exists( 'wc_load_cart' ) ) {
			return $this->cartUnavailable( (string) $action['url'] );
		}
		wc_load_cart();
		$wc   = function_exists( 'WC' ) ? WC() : null;
		$cart = $wc && $wc->cart ? $wc->cart : null;
		if ( ! $cart ) {
			return $this->cartUnavailable( (string) $action['url'] );
		}
		$attributes = array();
		if ( $variationId > 0 ) {
			$child = wc_get_product( $variationId );
			if ( ! $child instanceof \WC_Product_Variation || $child->get_parent_id() !== $productId ) {
				return array(
					'ok'      => false,
					'message' => __( 'That product cannot be added.', 'doorman-ai' ),
				);
			}
			$attributes = $child->get_variation_attributes();
		}
		// The same filter the storefront add-to-cart handler runs, so a shop rule there still applies.
		$passed = apply_filters( 'woocommerce_add_to_cart_validation', true, $productId, $quantity, $variationId, $attributes );
		if ( ! $passed ) {
			return array(
				'ok'      => false,
				'message' => __( 'That product could not be added to the cart.', 'doorman-ai' ),
			);
		}
		$added = $cart->add_to_cart( $productId, $quantity, $variationId, $attributes );
		if ( ! $added ) {
			return array(
				'ok'      => false,
				'message' => __( 'That product could not be added to the cart.', 'doorman-ai' ),
			);
		}
		return array(
			'ok'      => true,
			'message' => __( 'Added to your cart.', 'doorman-ai' ),
			'count'   => (int) $cart->get_cart_contents_count(),
		);
	}

	/** @return array{ok:bool,message:string,code:string,url:string} */
	private function cartUnavailable( string $url ): array {
		return array(
			'ok'      => false,
			'message' => __( 'The cart is not available right now.', 'doorman-ai' ),
			'code'    => 'cart_unavailable',
			'url'     => $url,
		);
	}

	private function cartFail( int $status, string $message ): \WP_REST_Response {
		$response = new \WP_REST_Response( array( 'message' => $message ), $status );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	private function browserOrigin( \WP_REST_Request $request ): bool {
		$origin = (string) $request->get_header( 'origin' );
		return '' !== $origin && wp_parse_url( $origin, PHP_URL_HOST ) === wp_parse_url( home_url(), PHP_URL_HOST );
	}

	private function findGuestOrder( string $number ): ?\WC_Order {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return null;
		}
		$id    = (int) apply_filters( 'woocommerce_shortcode_order_tracking_order_id', $number );
		$order = $id > 0 ? wc_get_order( $id ) : false;
		if ( ! $order instanceof \WC_Order || 'shop_order' !== $order->get_type() || 'checkout-draft' === $order->get_status() || 'trash' === $order->get_status() ) {
			return null;
		}
		$known = (string) $order->get_order_number();
		if ( 0 !== strcasecmp( $known, $number ) && ltrim( $known, '0' ) !== ltrim( $number, '0' ) ) {
			return null;
		}
		return $order;
	}

	/** @return array<string,mixed> */
	private function plainOrder( \WC_Order $order ): array {
		$created = $order->get_date_created();
		$items   = array();
		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof \WC_Order_Item_Product ) {
				$items[] = $item->get_quantity() . ' x ' . $item->get_name();
			}
		}
		$place    = array_filter( array( $order->get_shipping_city(), $order->get_shipping_country() ) );
		$shipping = trim( $order->get_shipping_method() . ( $place ? ' to ' . implode( ', ', $place ) : '' ) );
		return array(
			'number'        => (string) $order->get_order_number(),
			'billing_email' => (string) $order->get_billing_email(),
			'status'        => function_exists( 'wc_get_order_status_name' ) ? wc_get_order_status_name( $order->get_status() ) : $order->get_status(),
			'date'          => $created ? $created->date_i18n( 'Y-m-d' ) : '',
			'items'         => implode( '; ', array_slice( $items, 0, 20 ) ) . ( count( $items ) > 20 ? '; and ' . ( count( $items ) - 20 ) . ' more' : '' ),
			'shipping'      => $shipping,
			'tracking'      => WpAccounts::tracking( $order ),
			'total'         => $order->get_total() . ' ' . $order->get_currency(),
		);
	}

	private function loadPublished( int $id ): ?\WC_Product {
		if ( $id <= 0 || ! function_exists( 'wc_get_product' ) ) {
			return null;
		}
		$product = wc_get_product( $id );
		if ( ! $product instanceof \WC_Product || 'publish' !== $product->get_status() ) {
			return null;
		}
		if ( $product->is_type( 'variation' ) ) {
			return null;
		}
		if ( method_exists( $product, 'get_catalog_visibility' ) && 'hidden' === $product->get_catalog_visibility() ) {
			return null;
		}
		return $product;
	}

	/** @return array<int,\WC_Product> */
	private function search( string $query ): array {
		$query = mb_substr( trim( $query ), 0, 120 );
		if ( '' === $query ) {
			return array();
		}
		$found = array();
		if ( ctype_digit( $query ) ) {
			$product = $this->loadPublished( (int) $query );
			if ( $product ) {
				$found[ $product->get_id() ] = $product;
			}
		}
		if ( function_exists( 'wc_get_product_id_by_sku' ) ) {
			$product = $this->loadPublished( (int) wc_get_product_id_by_sku( $query ) );
			if ( $product ) {
				$found[ $product->get_id() ] = $product;
			}
		}
		if ( function_exists( 'wc_get_products' ) ) {
			$more = wc_get_products(
				array(
					'status'     => 'publish',
					'limit'      => 5,
					's'          => $query,
					'visibility' => 'visible',
				)
			);
			foreach ( $more as $product ) {
				if ( $product instanceof \WC_Product ) {
					$loaded = $this->loadPublished( $product->get_id() );
					if ( $loaded ) {
						$found[ $loaded->get_id() ] = $loaded;
					}
				}
			}
		}
		return array_values( array_slice( $found, 0, 5, true ) );
	}

	/** @return array<string,mixed> */
	private function normalize( \WC_Product $product ): array {
		$variations = array();
		$children   = $product->is_type( 'variable' ) ? $product->get_children() : array();
		foreach ( array_slice( $children, 0, 40 ) as $childId ) {
			$child = function_exists( 'wc_get_product' ) ? wc_get_product( $childId ) : null;
			if ( ! $child instanceof \WC_Product || 'publish' !== $child->get_status() ) {
				continue;
			}
			$attributes = array();
			if ( $child instanceof \WC_Product_Variation ) {
				foreach ( $child->get_variation_attributes() as $key => $value ) {
					if ( is_scalar( $value ) && '' !== (string) $value ) {
						$attributes[ (string) $key ] = (string) $value;
					}
				}
			}
			$variations[] = $this->prices( $child ) + array(
				'id'             => $child->get_id(),
				'attributes'     => $attributes,
				'stock_status'   => $child->get_stock_status(),
				'stock_quantity' => $child->managing_stock() ? $child->get_stock_quantity() : null,
				'purchasable'    => $child->is_purchasable() && $child->is_in_stock(),
			);
		}
		return $this->prices( $product ) + array(
			'id'              => $product->get_id(),
			'name'            => $product->get_name(),
			'url'             => (string) get_permalink( $product->get_id() ),
			'type'            => $product->get_type(),
			'currency'        => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
			'stock_status'    => $product->get_stock_status(),
			'stock_quantity'  => $product->managing_stock() ? $product->get_stock_quantity() : null,
			'purchasable'     => $product->is_purchasable() && $product->is_in_stock(),
			'variations'      => $variations,
			'variation_count' => count( $children ),
		);
	}

	/**
	 * Prices as the shop displays them, including tax when the store is set to show it.
	 * A variable parent has no sale price of its own: `price` is its lowest variation price,
	 * and `sale_price` stays empty unless this product itself has one.
	 *
	 * @return array{price:string,regular_price:string,sale_price:string}
	 */
	private function prices( \WC_Product $product ): array {
		// A variable parent's own price uses the parent's tax class. The storefront price is the
		// cheapest variation, taxed as that variation. get_variation_prices( true ) is that figure.
		if ( $product->is_type( 'variable' ) && method_exists( $product, 'get_variation_prices' ) ) {
			$shown = $product->get_variation_prices( true );
			$from  = $this->lowestVariation( is_array( $shown ) ? $shown : array() );
			if ( null !== $from ) {
				return $from;
			}
		}
		$sale = (string) $product->get_sale_price();
		if ( ! $product->is_on_sale() || '' === $sale ) {
			$sale = '';
		}
		return array(
			'price'         => $this->displayPrice( $product, (string) $product->get_price() ),
			'regular_price' => $this->displayPrice( $product, (string) $product->get_regular_price() ),
			'sale_price'    => '' === $sale ? '' : $this->displayPrice( $product, $sale ),
		);
	}

	/**
	 * The cheapest display price among variations, with that variation's regular and sale prices.
	 *
	 * @param array<string,mixed> $shown
	 * @return array{price:string,regular_price:string,sale_price:string}|null
	 */
	private function lowestVariation( array $shown ): ?array {
		$prices   = is_array( $shown['price'] ?? null ) ? $shown['price'] : array();
		$regulars = is_array( $shown['regular_price'] ?? null ) ? $shown['regular_price'] : array();
		$sales    = is_array( $shown['sale_price'] ?? null ) ? $shown['sale_price'] : array();
		$chosen   = null;
		$lowest   = null;
		foreach ( $prices as $id => $amount ) {
			if ( ! is_numeric( $amount ) ) {
				continue;
			}
			if ( null === $lowest || (float) $amount < $lowest ) {
				$lowest = (float) $amount;
				$chosen = $id;
			}
		}
		if ( null === $chosen || null === $lowest ) {
			return null;
		}
		$regular = isset( $regulars[ $chosen ] ) && is_numeric( $regulars[ $chosen ] ) ? $this->decimal( (float) $regulars[ $chosen ] ) : '';
		$sale    = isset( $sales[ $chosen ] ) && is_numeric( $sales[ $chosen ] ) ? (float) $sales[ $chosen ] : null;
		$on_sale = null !== $sale && '' !== $regular && (float) $regular > $sale;
		return array(
			'price'         => $this->decimal( $lowest ),
			'regular_price' => $regular,
			'sale_price'    => $on_sale ? $this->decimal( $sale ) : '',
		);
	}

	private function decimal( float $amount ): string {
		return function_exists( 'wc_format_decimal' ) ? (string) wc_format_decimal( $amount, wc_get_price_decimals() ) : (string) $amount;
	}

	private function displayPrice( \WC_Product $product, string $raw ): string {
		if ( '' === $raw || ! function_exists( 'wc_get_price_to_display' ) ) {
			return $raw;
		}
		$shown = wc_get_price_to_display( $product, array( 'price' => $raw ) );
		if ( ! is_numeric( $shown ) ) {
			return $raw;
		}
		return function_exists( 'wc_format_decimal' ) ? (string) wc_format_decimal( $shown, wc_get_price_decimals() ) : (string) $shown;
	}
}
