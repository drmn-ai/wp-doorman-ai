<?php
/**
 * The site's accounts as signed-in Personal Agents see them: the scopes offered, and what the
 * Company Agent may read for each. Everything here is read-only.
 *
 * @package DoormanAi
 */

declare(strict_types=1);

namespace DoormanAi\WordPress;

defined( 'ABSPATH' ) || exit;

use DoormanAi\Core\Accounts;

final class WpAccounts implements Accounts {

	private const RECENT     = 10;
	private const LOOK_BACK  = 50;
	private const MAX_LENGTH = 16000;

	public function scopes(): array {
		$scopes = array(
			'account:read' => array(
				'description'   => __( 'See the name and email address of your account on this site. Needed for questions about your account', 'doorman-ai' ),
				'changes'       => 'none',
				'personal_data' => true,
			),
		);
		if ( self::shop() ) {
			$scopes['orders:read'] = array(
				'description'   => __( 'See your orders: what you bought, when, their status, totals, shipping, and tracking. Needed to check on an order. Nothing can be changed or cancelled with it', 'doorman-ai' ),
				'changes'       => 'none',
				'personal_data' => true,
			);
		}
		return (array) apply_filters( 'doorman_ai_scopes', $scopes );
	}

	public function active( int $account ): bool {
		if ( $account <= 0 || ! get_userdata( $account ) ) {
			return false;
		}
		return ! is_multisite() || is_user_member_of_blog( $account );
	}

	public function facts( int $account, array $scopes, string $question ): string {
		$user = get_userdata( $account );
		if ( ! $user ) {
			return '';
		}
		$lines = array();
		if ( in_array( 'account:read', $scopes, true ) ) {
			$full     = trim( $user->first_name . ' ' . $user->last_name );
			$lines[] = 'Account: ' . $user->display_name
				. ( '' !== $full && $full !== $user->display_name ? ' (' . $full . ')' : '' )
				. ', email ' . $user->user_email
				. ', registered ' . mysql2date( 'Y-m-d', $user->user_registered ) . '.';
		}
		if ( in_array( 'orders:read', $scopes, true ) && self::shop() ) {
			$lines[] = $this->orders( $account, $question );
		}
		$facts = (string) apply_filters( 'doorman_ai_account_facts', implode( "\n\n", $lines ), $account, $scopes, $question );
		return mb_strlen( $facts ) > self::MAX_LENGTH ? mb_substr( $facts, 0, self::MAX_LENGTH ) . '…' : $facts;
	}

	/** True when WooCommerce is active. */
	public static function shop(): bool {
		return class_exists( 'WooCommerce' ) && function_exists( 'wc_get_orders' );
	}

	/**
	 * The account's own orders: the latest in full, any whose number the question names, and a line
	 * for each of the others. Guest orders placed with the same email address are left out, since
	 * WooCommerce doesn't confirm that an account's email address belongs to its holder.
	 */
	private function orders( int $account, string $question ): string {
		$statuses = array_diff( array_keys( wc_get_order_statuses() ), array( 'wc-checkout-draft' ) );
		$orders   = wc_get_orders(
			array(
				'customer_id' => $account,
				'type'        => 'shop_order',
				'status'      => $statuses,
				'limit'       => self::LOOK_BACK,
				'orderby'     => array(
					'date' => 'DESC',
					'ID'   => 'DESC',
				),
			)
		);
		if ( ! $orders ) {
			return 'Orders: this account has no orders.';
		}
		preg_match_all( '/[0-9][0-9-]{1,19}/', $question, $m );
		$named = array_values( array_unique( array_filter( array_map( static fn( $n ) => ltrim( $n, '0' ), $m[0] ) ) ) );
		$lines = array( 'Orders (newest first, ' . count( $orders ) . ( count( $orders ) >= self::LOOK_BACK ? ' most recent' : '' ) . '; dates in the site\'s time zone, ' . wp_timezone_string() . '):' );
		$seen  = array();
		foreach ( $orders as $i => $order ) {
			if ( ! $order instanceof \WC_Order ) {
				continue;
			}
			$number  = ltrim( (string) $order->get_order_number(), '0' );
			$seen[]  = $number;
			$full    = $i < self::RECENT || in_array( $number, $named, true );
			$lines[] = $full ? $this->order( $order ) : $this->summary( $order );
		}
		$older = array();
		foreach ( array_slice( array_diff( $named, $seen ), 0, 5 ) as $number ) {
			$order = $this->named( $account, $number );
			if ( $order ) {
				$older[] = $this->order( $order );
			}
		}
		if ( $older ) {
			$lines[] = 'Older orders the question names:';
			array_push( $lines, ...$older );
		}
		return implode( "\n", $lines );
	}

	/**
	 * One of the account's own orders by the number the customer knows it by, for an order older than
	 * those listed. Sequential order number plugins map numbers to orders through the same filter
	 * WooCommerce's order tracking form uses.
	 */
	private function named( int $account, string $number ): ?\WC_Order {
		$id    = (int) apply_filters( 'woocommerce_shortcode_order_tracking_order_id', $number );
		$order = $id > 0 ? wc_get_order( $id ) : false;
		if ( ! $order instanceof \WC_Order || 'shop_order' !== $order->get_type() || $order->get_customer_id() !== $account
			|| 'checkout-draft' === $order->get_status() || ltrim( (string) $order->get_order_number(), '0' ) !== $number ) {
			return null;
		}
		return $order;
	}

	private function summary( \WC_Order $order ): string {
		$created = $order->get_date_created();
		return '- Order #' . $order->get_order_number()
			. ( $created ? ', placed ' . $created->date_i18n( 'Y-m-d' ) : '' )
			. ': ' . wc_get_order_status_name( $order->get_status() )
			. ', total ' . $order->get_total() . ' ' . $order->get_currency() . '.';
	}

	private function order( \WC_Order $order ): string {
		$created = $order->get_date_created();
		$parts   = array(
			'- Order #' . $order->get_order_number() . ( $created ? ', placed ' . $created->date_i18n( 'Y-m-d H:i' ) : '' ),
			'  Status: ' . wc_get_order_status_name( $order->get_status() ),
			'  Total: ' . $order->get_total() . ' ' . $order->get_currency()
				. ( (float) $order->get_total_refunded() > 0 ? ' (refunded ' . wc_format_decimal( $order->get_total_refunded(), wc_get_price_decimals() ) . ')' : '' )
				. ( '' !== $order->get_payment_method_title() ? ', paid by ' . $order->get_payment_method_title() : '' ),
		);
		$items = array();
		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof \WC_Order_Item_Product ) {
				$items[] = $item->get_quantity() . ' x ' . $item->get_name();
			}
		}
		if ( $items ) {
			$parts[] = '  Items: ' . implode( '; ', array_slice( $items, 0, 20 ) ) . ( count( $items ) > 20 ? '; and ' . ( count( $items ) - 20 ) . ' more' : '' );
		}
		if ( $order->get_shipping_method() ) {
			$place   = array_filter( array( $order->get_shipping_city(), $order->get_shipping_country() ) );
			$parts[] = '  Shipping: ' . $order->get_shipping_method() . ( $place ? ' to ' . implode( ', ', $place ) : '' );
		}
		foreach ( self::tracking( $order ) as $tracking ) {
			$parts[] = '  Tracking: ' . $tracking;
		}
		$completed = $order->get_date_completed();
		if ( $completed ) {
			$parts[] = '  Completed: ' . $completed->date_i18n( 'Y-m-d' );
		}
		// Notes to the customer often carry shipping news; the customer already got them by email.
		foreach ( array_slice( wc_get_order_notes( array( 'order_id' => $order->get_id(), 'type' => 'customer' ) ), 0, 3 ) as $note ) {
			$parts[] = '  Note to customer (' . ( $note->date_created ? $note->date_created->date_i18n( 'Y-m-d' ) : '' ) . '): ' . mb_substr( wp_strip_all_tags( (string) $note->content ), 0, 400 );
		}
		$parts[] = '  Details page: ' . $order->get_view_order_url();
		return implode( "\n", $parts );
	}

	/**
	 * Tracking numbers that common shipment tracking plugins store on the order.
	 *
	 * @return array<int,string>
	 */
	private static function tracking( \WC_Order $order ): array {
		$found = array();
		// WooCommerce Shipment Tracking, and Advanced Shipment Tracking, which uses the same field.
		foreach ( (array) $order->get_meta( '_wc_shipment_tracking_items' ) as $item ) {
			if ( is_array( $item ) && ! empty( $item['tracking_number'] ) ) {
				$carrier = (string) ( $item['custom_tracking_provider'] ?? '' ) ?: (string) ( $item['tracking_provider'] ?? '' );
				$link    = (string) ( $item['custom_tracking_link'] ?? '' );
				$found[] = trim( $carrier . ' ' . $item['tracking_number'] ) . ( '' !== $link ? ' (' . $link . ')' : '' );
			}
		}
		$pairs = array(
			array( '_aftership_tracking_provider_name', '_aftership_tracking_number' ),
			array( 'ywot_carrier_name', 'ywot_tracking_code' ),
			array( '_tracking_provider', '_tracking_number' ),
		);
		foreach ( $pairs as list( $carrier, $number ) ) {
			$value = (string) $order->get_meta( $number );
			if ( '' !== $value ) {
				$found[] = trim( (string) $order->get_meta( $carrier ) . ' ' . $value );
			}
		}
		return array_values( array_unique( array_map( static fn( $t ) => mb_substr( wp_strip_all_tags( $t ), 0, 300 ), $found ) ) );
	}
}
