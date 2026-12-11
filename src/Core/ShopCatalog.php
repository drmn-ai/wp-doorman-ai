<?php
/**
 * Pure checks for the shop tools: guest order matching, product summaries, and add-to-cart actions.
 *
 * WooCommerce objects are turned into plain arrays by the WordPress layer before they get here,
 * so these rules can be tested without WooCommerce.
 *
 * Copyright (C) 2026 Arnaud Budkiewicz
 *
 * @package DoormanAi
 */

declare(strict_types=1);

namespace DoormanAi\Core;

defined( 'ABSPATH' ) || exit;

final class ShopCatalog {

	/** Shown for a missing order and for an order whose billing email does not match. The two must not differ. */
	public const NOT_FOUND = 'No order matches that order number and billing email.';

	public const GUEST_LIMIT   = 8;
	public const GUEST_WINDOW  = 600;
	public const PRODUCT_LIMIT = 40;
	public const CART_LIMIT    = 20;
	public const LOOKUP_WINDOW = 600;

	public static function guestBucket( string $visitor ): string {
		return 'shop_guest_' . $visitor;
	}

	public static function productBucket( string $visitor ): string {
		return 'shop_product_' . $visitor;
	}

	public static function cartBucket( string $visitor ): string {
		return 'shop_cart_' . $visitor;
	}

	public static function orderNumber( string $raw ): string {
		$raw = trim( $raw );
		if ( 1 !== preg_match( '/^[A-Za-z0-9][A-Za-z0-9_-]{0,31}$/', $raw ) ) {
			return '';
		}
		return $raw;
	}

	public static function emailsMatch( string $given, string $billing ): bool {
		$a = strtolower( trim( $given ) );
		$b = strtolower( trim( $billing ) );
		if ( strlen( $a ) > 320 || strlen( $b ) > 320 ) {
			$a    = '*';
			$b    = 'x';
			$same = false;
		} else {
			if ( '' === $a ) {
				$a = '*';
			}
			// Always compare equal-length strings, so a miss and a mismatch take the same path here.
			$same = strlen( $a ) === strlen( $b );
			if ( ! $same ) {
				$b = str_repeat( 'x', strlen( $a ) );
			}
		}
		return $same && hash_equals( $a, $b );
	}

	/**
	 * A safe summary when the billing email matches, or null for a missing order and a mismatch alike.
	 * The summary never includes the billing email, street address, or phone number.
	 *
	 * @param array<string,mixed>|null $order
	 * @return array<string,mixed>|null
	 */
	public static function guestSummary( ?array $order, string $email ): ?array {
		$billing = is_array( $order ) ? (string) ( $order['billing_email'] ?? '' ) : '';
		$matches = self::emailsMatch( $email, $billing );
		if ( ! is_array( $order ) || ! $matches ) {
			return null;
		}
		$tracking = array();
		foreach ( (array) ( $order['tracking'] ?? array() ) as $line ) {
			if ( is_string( $line ) && '' !== trim( $line ) ) {
				$tracking[] = mb_substr( trim( $line ), 0, 300 );
			}
		}
		return array(
			'order_number' => mb_substr( (string) ( $order['number'] ?? '' ), 0, 32 ),
			'status'       => mb_substr( (string) ( $order['status'] ?? '' ), 0, 80 ),
			'date'         => mb_substr( (string) ( $order['date'] ?? '' ), 0, 40 ),
			'items'        => mb_substr( (string) ( $order['items'] ?? '' ), 0, 1000 ),
			'shipping'     => mb_substr( (string) ( $order['shipping'] ?? '' ), 0, 300 ),
			'tracking'     => array_slice( $tracking, 0, 8 ),
			'total'        => mb_substr( (string) ( $order['total'] ?? '' ), 0, 40 ),
		);
	}

	/**
	 * What the assistant is told. A miss and a mismatch are the same array, so a reply cannot leak which it was.
	 *
	 * @param array<string,mixed>|null $order
	 * @return array<string,mixed>
	 */
	public static function guestResult( ?array $order, string $email ): array {
		$summary = self::guestSummary( $order, $email );
		if ( null === $summary ) {
			return array( 'message' => self::NOT_FOUND );
		}
		return array(
			'message' => 'Order found. Tell the visitor only what is in `order`. Do not add a billing address, phone number, or email.',
			'order'   => $summary,
		);
	}

	/**
	 * Public product facts: live price, sale price, stock, and variations. Caps the variation list.
	 *
	 * @param array<string,mixed> $product Normalized product from the shop.
	 * @return array<string,mixed>
	 */
	public static function describe( array $product ): array {
		$variations = array();
		$all        = is_array( $product['variations'] ?? null ) ? $product['variations'] : array();
		foreach ( array_slice( $all, 0, 40 ) as $variation ) {
			if ( ! is_array( $variation ) ) {
				continue;
			}
			$attributes = array();
			foreach ( (array) ( $variation['attributes'] ?? array() ) as $key => $value ) {
				if ( is_string( $key ) && is_scalar( $value ) && '' !== (string) $value ) {
					$attributes[ mb_substr( $key, 0, 80 ) ] = mb_substr( (string) $value, 0, 80 );
				}
			}
			$variations[] = array(
				'id'             => (int) ( $variation['id'] ?? 0 ),
				'attributes'     => $attributes,
				'price'          => self::money( $variation['price'] ?? '' ),
				'regular_price'  => self::money( $variation['regular_price'] ?? '' ),
				'sale_price'     => self::money( $variation['sale_price'] ?? '' ),
				'stock_status'   => self::stock( $variation['stock_status'] ?? '' ),
				'stock_quantity' => self::quantity( $variation['stock_quantity'] ?? null ),
				'purchasable'    => ! empty( $variation['purchasable'] ),
			);
		}
		$described = array(
			'id'             => (int) ( $product['id'] ?? 0 ),
			'name'           => mb_substr( (string) ( $product['name'] ?? '' ), 0, 200 ),
			'url'            => Lead::link( (string) ( $product['url'] ?? '' ) ),
			'type'           => (string) ( $product['type'] ?? 'simple' ),
			'price'          => self::money( $product['price'] ?? '' ),
			'regular_price'  => self::money( $product['regular_price'] ?? '' ),
			'sale_price'     => self::money( $product['sale_price'] ?? '' ),
			'currency'       => mb_substr( (string) ( $product['currency'] ?? '' ), 0, 8 ),
			'stock_status'   => self::stock( $product['stock_status'] ?? '' ),
			'stock_quantity' => self::quantity( $product['stock_quantity'] ?? null ),
			'purchasable'    => ! empty( $product['purchasable'] ),
			'variations'     => $variations,
		);
		$count = (int) ( $product['variation_count'] ?? count( $all ) );
		if ( $count > count( $variations ) ) {
			$described['variations_omitted'] = $count - count( $variations );
		}
		return $described;
	}

	/**
	 * A one-click add-to-cart action, or null when this product cannot be added as asked.
	 * The button is shown in the widget; nothing is added until the visitor clicks it.
	 *
	 * @param array<string,mixed> $product Normalized product.
	 * @return array<string,mixed>|null
	 */
	public static function addToCartAction( array $product, int $variationId, int $quantity, string $home ): ?array {
		if ( $quantity < 1 || $quantity > 10 ) {
			return null;
		}
		$id   = (int) ( $product['id'] ?? 0 );
		$type = (string) ( $product['type'] ?? 'simple' );
		if ( $id <= 0 || empty( $product['purchasable'] ) || 'outofstock' === ( $product['stock_status'] ?? '' ) ) {
			return null;
		}
		$home = Lead::page( $home );
		if ( '' === $home ) {
			return null;
		}
		$attributes = array();
		if ( 'variable' === $type || 'variation' === $type ) {
			$match = null;
			foreach ( (array) ( $product['variations'] ?? array() ) as $variation ) {
				if ( is_array( $variation ) && (int) ( $variation['id'] ?? 0 ) === $variationId ) {
					$match = $variation;
					break;
				}
			}
			if ( ! is_array( $match ) || $variationId <= 0 || empty( $match['purchasable'] ) || 'outofstock' === ( $match['stock_status'] ?? '' ) ) {
				return null;
			}
			foreach ( (array) ( $match['attributes'] ?? array() ) as $key => $value ) {
				$key = strtolower( (string) preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $key ) );
				if ( '' !== $key && is_scalar( $value ) && '' !== (string) $value ) {
					$attributes[ $key ] = (string) $value;
				}
			}
		} elseif ( 0 !== $variationId ) {
			return null;
		}
		$name = trim( (string) ( $product['name'] ?? '' ) );
		if ( '' === $name ) {
			$name = 'this product';
		}
		return array(
			'type'         => 'add_to_cart',
			'label'        => 'Add ' . mb_substr( $name, 0, 80 ) . ' to cart',
			'product_id'   => $id,
			'variation_id' => 'variable' === $type || 'variation' === $type ? $variationId : 0,
			'quantity'     => $quantity,
			'url'          => self::addToCartUrl( $home, $id, 'variable' === $type || 'variation' === $type ? $variationId : 0, $attributes, $quantity ),
		);
	}

	/**
	 * @param array<string,string> $attributes
	 */
	public static function addToCartUrl( string $home, int $productId, int $variationId, array $attributes, int $quantity = 1 ): string {
		$query = array( 'add-to-cart' => $productId );
		if ( $quantity > 1 ) {
			$query['quantity'] = $quantity;
		}
		if ( $variationId > 0 ) {
			$query['variation_id'] = $variationId;
			foreach ( $attributes as $key => $value ) {
				$query[ $key ] = $value;
			}
		}
		$base = (string) preg_replace( '/[?#].*$/', '', rtrim( $home, '/' ) );
		return $base . '/?' . http_build_query( $query );
	}

	/**
	 * Pulls add-to-cart markers out of a reply. Invalid JSON is still removed so the visitor never sees it.
	 *
	 * @return array{text:string,items:array<int,array{product_id:int,variation_id:int,quantity:int}>}
	 */
	public static function extractCart( string $reply ): array {
		$items = array();
		$text  = preg_replace_callback(
			'/\[\[\s*add-to-cart\s*:(.*?)\]\]/is',
			static function ( array $m ) use ( &$items ): string {
				$parsed = json_decode( trim( $m[1] ), true );
				$item   = self::cartItem( $parsed );
				if ( null !== $item ) {
					$items[] = $item;
				}
				return '';
			},
			$reply
		);
		$text = (string) preg_replace( '/\[\[\s*add-to-cart\s*:.*$/is', '', (string) $text );
		return array(
			'text'  => trim( $text ),
			'items' => $items,
		);
	}

	/**
	 * @param mixed $data
	 * @return array{product_id:int,variation_id:int,quantity:int}|null
	 */
	public static function cartItem( $data ): ?array {
		if ( ! is_array( $data ) ) {
			return null;
		}
		$product = isset( $data['product_id'] ) && is_numeric( $data['product_id'] ) ? (int) $data['product_id'] : 0;
		if ( $product <= 0 ) {
			return null;
		}
		$variation = isset( $data['variation_id'] ) && is_numeric( $data['variation_id'] ) ? (int) $data['variation_id'] : 0;
		$quantity  = isset( $data['quantity'] ) && is_numeric( $data['quantity'] ) ? (int) $data['quantity'] : 1;
		if ( $variation < 0 || $quantity < 1 || $quantity > 10 ) {
			return null;
		}
		return array(
			'product_id'   => $product,
			'variation_id' => $variation,
			'quantity'     => $quantity,
		);
	}

	/** @param mixed $value */
	private static function money( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$value = trim( (string) $value );
		return 1 === preg_match( '/^\d{1,9}(\.\d{1,6})?$/', $value ) ? $value : '';
	}

	/** @param mixed $value */
	private static function stock( $value ): string {
		$value = is_scalar( $value ) ? (string) $value : '';
		return in_array( $value, array( 'instock', 'outofstock', 'onbackorder' ), true ) ? $value : 'outofstock';
	}

	/** @param mixed $value */
	private static function quantity( $value ): ?int {
		if ( null === $value || '' === $value || ! is_numeric( $value ) ) {
			return null;
		}
		return max( 0, (int) $value );
	}
}
