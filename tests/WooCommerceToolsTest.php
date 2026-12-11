<?php
/**
 * Deeper WooCommerce tools, without WooCommerce: guest order matching, live product
 * summaries, and the add-to-cart action.
 */

declare(strict_types=1);

use DoormanAi\Core\Cache;
use DoormanAi\Core\ShopCatalog;
use DoormanAi\WordPress\Capabilities\WooShop;
use DoormanAi\WordPress\Limits;

require_once dirname( __DIR__ ) . '/src/WordPress/Adapters.php';

final class ShopMemory implements Cache {

	/** @var array<string,mixed> */
	public array $data = array();

	public function get( string $key ) {
		return $this->data[ $key ] ?? null;
	}

	public function set( string $key, $value, int $ttl ): void {
		$this->data[ $key ] = $value;
	}
}

$order = array(
	'number'        => '1001',
	'billing_email' => 'Ada@Example.com',
	'status'        => 'Processing',
	'date'          => '2026-04-02',
	'items'         => '2 x Blue Shirt; 1 x Hat',
	'shipping'      => 'Flat rate to Austin, US',
	'tracking'      => array( 'UPS 1Z999' ),
	'total'         => '48.00 USD',
	'phone'         => '555-0100',
	'address'       => '1 Secret Street',
);

$match = ShopCatalog::guestResult( $order, '  ada@example.com ' );
check( 'Processing' === ( $match['order']['status'] ?? '' ) && '2026-04-02' === ( $match['order']['date'] ?? '' ), 'a matching email, ignoring case and surrounding spaces, returns the order' );
check( '2 x Blue Shirt; 1 x Hat' === ( $match['order']['items'] ?? '' ) && 'UPS 1Z999' === ( $match['order']['tracking'][0] ?? '' ), 'items and tracking are included' );
check( ! isset( $match['order']['billing_email'] ) && ! isset( $match['order']['phone'] ) && ! isset( $match['order']['address'] ), 'the summary leaves out the email, phone, and street address' );

$missing  = ShopCatalog::guestResult( null, 'ada@example.com' );
$mismatch = ShopCatalog::guestResult( $order, 'other@example.com' );
check( $missing === $mismatch, 'a missing order and a wrong email produce the same result' );
check( ShopCatalog::NOT_FOUND === $missing['message'] && ! isset( $missing['order'] ), 'that result is only the not-found line' );
check( ! str_contains( (string) json_encode( $mismatch ), 'Processing' ) && ! str_contains( (string) json_encode( $mismatch ), 'Ada@Example.com' ), 'a mismatch does not include anything from the order' );
check( null === ShopCatalog::guestSummary( array( 'billing_email' => 'a@b.co' ), 'ada@example.com' ), 'emails of different lengths do not match and do not throw' );
check( ! ShopCatalog::emailsMatch( '', 'ada@example.com' ) && ! ShopCatalog::emailsMatch( 'ada@example.com', '' ), 'an empty email never matches' );

check( '1001' === ShopCatalog::orderNumber( ' 1001 ' ) && '' === ShopCatalog::orderNumber( '1001; DROP' ) && '' === ShopCatalog::orderNumber( '' ), 'an order number is a short token, nothing else' );

$shirt = array(
	'id'              => 10,
	'name'            => 'Blue Shirt',
	'url'             => 'https://shop.example/blue-shirt',
	'type'            => 'variable',
	'price'           => '20.00',
	'regular_price'   => '28.00',
	'sale_price'      => '20.00',
	'currency'        => 'USD',
	'stock_status'    => 'instock',
	'stock_quantity'  => null,
	'purchasable'     => true,
	'variation_count' => 2,
	'variations'      => array(
		array(
			'id'             => 11,
			'attributes'     => array( 'attribute_pa_size' => 'Large', 'attribute_pa_color' => 'Blue' ),
			'price'          => '20.00',
			'regular_price'  => '28.00',
			'sale_price'     => '20.00',
			'stock_status'   => 'instock',
			'stock_quantity' => 3,
			'purchasable'    => true,
		),
		array(
			'id'             => 12,
			'attributes'     => array( 'attribute_pa_size' => 'Small' ),
			'price'          => '20.00',
			'regular_price'  => '28.00',
			'sale_price'     => '',
			'stock_status'   => 'outofstock',
			'stock_quantity' => 0,
			'purchasable'    => false,
		),
	),
);
$described = ShopCatalog::describe( $shirt );
check( '20.00' === $described['price'] && '28.00' === $described['regular_price'] && '20.00' === $described['sale_price'] && 'USD' === $described['currency'], 'live price, regular price, sale price, and currency are kept' );
check( 'https://shop.example/?product=blue-shirt' === ShopCatalog::describe( array( 'url' => 'https://shop.example/?product=blue-shirt', 'price' => '1.00' ) )['url'], 'a plain product permalink keeps its query' );
check( 'https://shop.example/' === \DoormanAi\Core\Lead::page( 'https://shop.example/?product=blue-shirt' ), 'a lead page still drops that query' );
check( 'instock' === $described['stock_status'] && null === $described['stock_quantity'], 'stock status is kept, and an unmanaged quantity stays empty' );
check( 'Large' === ( $described['variations'][0]['attributes']['attribute_pa_size'] ?? '' ) && 0 === ( $described['variations'][1]['stock_quantity'] ?? -1 ), 'variation attributes and a zero stock count are kept' );
check( '' === ShopCatalog::describe( array( 'price' => 'free', 'sale_price' => '<b>1</b>' ) )['price'], 'a price that is not a number is dropped' );

$many = $shirt;
unset( $many['variation_count'] );
$many['variations'] = array();
for ( $i = 0; $i < 41; $i++ ) {
	$many['variations'][] = array( 'id' => 100 + $i, 'price' => '1.00', 'stock_status' => 'instock', 'purchasable' => true, 'attributes' => array() );
}
$capped = ShopCatalog::describe( $many );
check( 40 === count( $capped['variations'] ) && 1 === ( $capped['variations_omitted'] ?? 0 ), 'variation lists are capped and the rest are counted' );

$simple = array(
	'id'           => 10,
	'name'         => 'Blue Shirt',
	'type'         => 'simple',
	'purchasable'  => true,
	'stock_status' => 'instock',
);
$added = ShopCatalog::addToCartAction( $simple, 0, 1, 'https://shop.example/' );
check( is_array( $added ) && 'add_to_cart' === $added['type'] && 10 === $added['product_id'] && 0 === $added['variation_id'], 'a simple in-stock product gets an add-to-cart action' );
check( 'https://shop.example/?add-to-cart=10' === ( $added['url'] ?? '' ), 'the action url is the safe add-to-cart url' );
check( null === ShopCatalog::addToCartAction( $simple, 11, 1, 'https://shop.example/' ), 'a simple product with a variation id is refused' );
check( null === ShopCatalog::addToCartAction( $simple, 0, 11, 'https://shop.example/' ), 'a quantity above 10 is refused' );
check( null === ShopCatalog::addToCartAction( array( 'id' => 10, 'type' => 'simple', 'purchasable' => true, 'stock_status' => 'outofstock' ), 0, 1, 'https://shop.example/' ), 'an out-of-stock product is refused' );
check( null === ShopCatalog::addToCartAction( $simple, 0, 1, 'javascript:alert(1)' ), 'a non-http shop address is refused' );

$variable = ShopCatalog::addToCartAction( $shirt, 11, 2, 'https://shop.example' );
check( is_array( $variable ) && 11 === $variable['variation_id'] && 2 === $variable['quantity'], 'an in-stock variation gets an action' );
check( str_contains( (string) $variable['url'], 'add-to-cart=10' ) && str_contains( (string) $variable['url'], 'variation_id=11' ) && str_contains( (string) $variable['url'], 'attribute_pa_size=Large' ) && str_contains( (string) $variable['url'], 'quantity=2' ), 'the url names the parent, the variation, its attributes, and the quantity' );
check( null === ShopCatalog::addToCartAction( $shirt, 12, 1, 'https://shop.example' ), 'an out-of-stock variation is refused' );
check( null === ShopCatalog::addToCartAction( $shirt, 99, 1, 'https://shop.example' ), 'a variation that is not on the product is refused' );
check( null === ShopCatalog::addToCartAction( $shirt, 0, 1, 'https://shop.example' ), 'a variable product without a variation is refused' );

$split = ShopCatalog::extractCart( 'Here you go. [[add-to-cart: {"product_id":10,"variation_id":11,"quantity":2}]]' );
check( 'Here you go.' === $split['text'] && 10 === ( $split['items'][0]['product_id'] ?? 0 ) && 2 === ( $split['items'][0]['quantity'] ?? 0 ), 'an add-to-cart marker is read and removed' );
$split = ShopCatalog::extractCart( 'Nope. [[add-to-cart: {broken]]' );
check( 'Nope.' === $split['text'] && array() === $split['items'], 'a broken add-to-cart marker is removed' );
$split = ShopCatalog::extractCart( 'Cut. [[add-to-cart: {"product_id":10' );
check( 'Cut.' === $split['text'] && array() === $split['items'], 'an add-to-cart marker cut off by the length cap is removed' );

$lines = implode( "\n", WooShop::instructions( 'web' ) );
check( str_contains( $lines, 'lookup_product' ) && str_contains( $lines, 'lookup_guest_order' ) && str_contains( $lines, 'prepare_add_to_cart' ), 'the website chat is told about the three shop tools' );
check( str_contains( $lines, 'did not match' ), 'the assistant is told not to reveal which of the order number or email was wrong' );
$agent = implode( "\n", WooShop::instructions( 'agent' ) );
check( str_contains( $agent, 'lookup_product' ) && ! str_contains( $agent, 'lookup_guest_order' ), 'a personal agent can look up products, not guest orders' );

$limits = new Limits( new ShopMemory() );
$allowed = 0;
for ( $i = 0; $i < ShopCatalog::GUEST_LIMIT + 2; $i++ ) {
	if ( $limits->allow( ShopCatalog::guestBucket( 'visitor' ), ShopCatalog::GUEST_LIMIT, ShopCatalog::GUEST_WINDOW ) ) {
		++$allowed;
	}
}
check( ShopCatalog::GUEST_LIMIT === $allowed, 'guest order lookup stops after its limit for one visitor' );
