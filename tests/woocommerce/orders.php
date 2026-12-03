<?php
/**
 * Order lookup tests against a real WordPress and WooCommerce: what a signed-in agent is told about
 * an account's orders, in both of WooCommerce's order storage modes.
 *
 *   php tests/woocommerce/orders.php /path/to/wordpress           (the site's current storage)
 *   php tests/woocommerce/orders.php /path/to/wordpress posts     (switches the site to posts storage)
 *   php tests/woocommerce/orders.php /path/to/wordpress hpos      (switches it to the orders tables)
 *
 * Use a throwaway site with DooRMaN.ai and WooCommerce active: it adds customers, products and
 * orders, and switches storage the way WooCommerce's settings do.
 */

declare(strict_types=1);

use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;
use Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer;
use Automattic\WooCommerce\Utilities\OrderUtil;
use DoormanAi\WordPress\WpAccounts;

$wp_dir = $argv[1] ?? '';
$mode   = $argv[2] ?? '';
if ( ! is_file( $wp_dir . '/wp-load.php' ) || ! in_array( $mode, array( '', 'posts', 'hpos' ), true ) ) {
	fwrite( STDERR, "Usage: php tests/woocommerce/orders.php /path/to/wordpress [posts|hpos]\n" );
	exit( 2 );
}
$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost';
require $wp_dir . '/wp-load.php';
if ( ! class_exists( WpAccounts::class ) || ! WpAccounts::shop() ) {
	fwrite( STDERR, "Activate DooRMaN.ai and WooCommerce in that WordPress first.\n" );
	exit( 2 );
}

// The order data store is chosen when WordPress loads, so a switch takes a fresh process.
if ( '' !== $mode && ( 'hpos' === $mode ) !== OrderUtil::custom_orders_table_usage_is_enabled() ) {
	$sync = wc_get_container()->get( DataSynchronizer::class );
	if ( ! $sync->check_orders_table_exists() ) {
		$sync->create_database_tables();
	}
	// WooCommerce switches only once both stores hold the same orders, so copy them across first.
	update_option( DataSynchronizer::ORDERS_DATA_SYNC_ENABLED_OPTION, 'yes' );
	for ( $ids = $sync->get_next_batch_to_process( 200 ); $ids; $ids = $sync->get_next_batch_to_process( 200 ) ) {
		$sync->process_batch( $ids );
	}
	update_option( CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION, 'hpos' === $mode ? 'yes' : 'no' );
	update_option( DataSynchronizer::ORDERS_DATA_SYNC_ENABLED_OPTION, 'no' );
	passthru( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' ' . escapeshellarg( $wp_dir ), $code );
	exit( $code );
}

$failures = 0;
$count    = 0;
function check( bool $ok, string $name, string $detail = '' ): void {
	global $failures, $count;
	++$count;
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $name . "\n";
	if ( ! $ok ) {
		++$failures;
		if ( '' !== $detail ) {
			echo '     ' . str_replace( "\n", "\n     ", mb_substr( $detail, 0, 1500 ) ) . "\n";
		}
	}
}

function customer( string $login, string $first ): int {
	$user = get_user_by( 'login', $login );
	$id   = $user ? (int) $user->ID : (int) wp_insert_user(
		array(
			'user_login' => $login,
			'user_email' => $login . '@example.test',
			'user_pass'  => wp_generate_password( 24 ),
			'first_name' => $first,
			'last_name'  => 'Tester',
			'role'       => 'customer',
		)
	);
	foreach ( wc_get_orders( array( 'customer_id' => $id, 'limit' => -1, 'type' => 'shop_order', 'status' => array_keys( wc_get_order_statuses() ) ) ) as $old ) {
		$old->delete( true );
	}
	return $id;
}

function product( string $sku, string $name, string $price ): WC_Product {
	$id = wc_get_product_id_by_sku( $sku );
	if ( ! $id ) {
		$p = new WC_Product_Simple();
		$p->set_name( $name );
		$p->set_sku( $sku );
		$p->set_regular_price( $price );
		$id = $p->save();
	}
	return wc_get_product( $id );
}

/** @param array<int,array{0:WC_Product,1:int}> $lines */
function order( int $customer, array $lines, string $status, int $days_ago = 0, array $meta = array() ): WC_Order {
	$order = wc_create_order( array( 'customer_id' => $customer ) );
	foreach ( $lines as list( $product, $quantity ) ) {
		$order->add_product( $product, $quantity );
	}
	$order->set_date_created( time() - $days_ago * DAY_IN_SECONDS );
	$order->calculate_totals();
	foreach ( $meta as $key => $value ) {
		$order->update_meta_data( $key, $value );
	}
	$order->set_status( $status );
	$order->save();
	return $order;
}

function facts( int $customer, string $question, array $scopes = array( 'account:read', 'orders:read' ) ): string {
	return ( new WpAccounts() )->facts( $customer, $scopes, $question );
}

/** The full block for one order in the facts, or '' when the order has only a summary line or none. */
function block( string $facts, WC_Order $order ): string {
	$head = '- Order #' . $order->get_order_number() . ',';
	foreach ( explode( "\n- ", "\n" . $facts ) as $chunk ) {
		$chunk = '- ' . ltrim( $chunk, "- \n" );
		if ( str_starts_with( $chunk, $head ) && str_contains( $chunk, "\n  Status:" ) ) {
			return $chunk;
		}
	}
	return '';
}

function mentions( string $facts, WC_Order $order ): bool {
	return (bool) preg_match( '/^- Order #' . preg_quote( (string) $order->get_order_number(), '/' ) . ',/m', $facts );
}

echo 'Storage: ' . ( OrderUtil::custom_orders_table_usage_is_enabled() ? 'orders tables (HPOS)' : 'posts' ) . ', WooCommerce ' . WC()->version . "\n";

$candle = product( 'E2E-CANDLE', 'Lavender candle', '24.00' );
$soap   = product( 'E2E-SOAP', 'Rose soap', '8.50' );
$cara   = customer( 'e2e_cara', 'Cara' );
$dan    = customer( 'e2e_dan', 'Dan' );
$eve    = customer( 'e2e_eve', 'Eve' );

// Refunds.
$partial = order( $cara, array( array( $candle, 3 ) ), 'completed', 2 );
wc_create_refund( array( 'order_id' => $partial->get_id(), 'amount' => '24.00', 'reason' => 'One candle arrived broken' ) );
$full = order( $cara, array( array( $soap, 2 ) ), 'processing', 1 );
wc_create_refund( array( 'order_id' => $full->get_id(), 'amount' => $full->get_total(), 'reason' => 'Out of stock' ) );
$full = wc_get_order( $full->get_id() );

$facts = facts( $cara, 'Where is my refund?' );
$b     = block( $facts, $partial );
check( str_contains( $b, 'Total: 72.00 ' ) && str_contains( $b, '(refunded 24.00)' ), 'a partial refund shows the order total and the amount refunded', $b );
check( str_contains( $b, 'Status: Completed' ), 'a partly refunded order keeps its status', $b );
$b = block( $facts, $full );
check( 'refunded' === $full->get_status() && str_contains( $b, 'Status: Refunded' ), 'a fully refunded order shows as Refunded', $b );
check( str_contains( $b, '(refunded 17.00)' ), 'a full refund shows the amount refunded', $b );
check( 2 === substr_count( $facts, "\n- Order #" ), 'refunds are not listed as orders of their own', $facts );

// Tracking from shipment tracking plugins.
$tracked = array(
	'WooCommerce Shipment Tracking' => array(
		array( '_wc_shipment_tracking_items' => array( array( 'tracking_provider' => 'usps', 'tracking_number' => '9400111899223', 'custom_tracking_link' => '' ) ) ),
		array( 'usps 9400111899223' ),
	),
	'Advanced Shipment Tracking, custom carrier with link, two parcels' => array(
		array(
			'_wc_shipment_tracking_items' => array(
				array( 'tracking_provider' => '', 'custom_tracking_provider' => 'Mondial Relay', 'tracking_number' => 'MR123', 'custom_tracking_link' => 'https://track.example.test/MR123' ),
				array( 'tracking_provider' => 'dhl', 'tracking_number' => 'JD0002', 'custom_tracking_link' => '' ),
			),
		),
		array( 'Mondial Relay MR123 (https://track.example.test/MR123)', 'dhl JD0002' ),
	),
	'AfterShip'                     => array(
		array( '_aftership_tracking_provider_name' => 'UPS', '_aftership_tracking_number' => '1Z999AA10123456784' ),
		array( 'UPS 1Z999AA10123456784' ),
	),
	'YITH Order Tracking'           => array(
		array( 'ywot_carrier_name' => 'Colissimo', 'ywot_tracking_code' => '6A98765432109' ),
		array( 'Colissimo 6A98765432109' ),
	),
	'a plain tracking number field' => array(
		array( '_tracking_number' => 'TRK-42' ),
		array( 'TRK-42' ),
	),
	'markup in a tracking field'    => array(
		array( '_tracking_provider' => '<b>Chronopost</b>', '_tracking_number' => 'XY<script>x</script>12' ),
		array( 'Chronopost XY12' ),
	),
);
$tracked_orders = array();
foreach ( $tracked as $name => list( $meta, $want ) ) {
	$tracked_orders[ $name ] = order( $dan, array( array( $candle, 1 ) ), 'completed', 3, $meta );
}
$facts = facts( $dan, 'Where is my parcel?' );
foreach ( $tracked as $name => list( $meta, $want ) ) {
	$b     = block( $facts, $tracked_orders[ $name ] );
	$lines = array_map( static fn( $t ) => '  Tracking: ' . $t, $want );
	$found = array_values( array_filter( explode( "\n", $b ), static fn( $l ) => str_starts_with( $l, '  Tracking: ' ) ) );
	check( $found === $lines, 'tracking from ' . $name, $b );
}

// A long order history.
customer( 'e2e_cara', 'Cara' );
$history = array();
for ( $i = 0; $i < 60; $i++ ) {
	$history[ $i ] = order( $cara, array( array( 0 === $i % 2 ? $candle : $soap, 1 + $i % 3 ) ), $i < 3 ? 'processing' : 'completed', $i * 7 );
}
$facts = facts( $cara, 'What did I order?' );
check( str_contains( $facts, '(newest first, 50 most recent;' ), 'a long history says only the 50 most recent orders are listed', strtok( $facts, "\n" ) . "\n" . substr( $facts, strpos( $facts, 'Orders' ), 200 ) );
check( 50 === preg_match_all( '/^- Order #/m', $facts ), 'a long history lists 50 orders', (string) preg_match_all( '/^- Order #/m', $facts ) );
check( mentions( $facts, $history[0] ) && ! mentions( $facts, $history[50] ), 'the newest orders are the ones listed' );
$full_count = 0;
foreach ( array_slice( $history, 0, 50 ) as $o ) {
	$full_count += '' !== block( $facts, $o ) ? 1 : 0;
}
check( 10 === $full_count && '' !== block( $facts, $history[9] ) && '' === block( $facts, $history[10] ), 'the 10 newest orders are in full, the rest in a line each', (string) $full_count );
check( mb_strlen( $facts ) < 16000, 'a long history stays within the length limit', (string) mb_strlen( $facts ) );

$asked = facts( $cara, 'What happened to order #' . $history[30]->get_order_number() . '?' );
check( '' !== block( $asked, $history[30] ), 'an older order the question names is in full' );

$asked = facts( $cara, 'Where is order ' . $history[55]->get_order_number() . ', from last year?' );
check( '' !== block( $asked, $history[55] ), 'an order beyond the 50 most recent is in full when the question names it', substr( $asked, 0, 600 ) );

// Other people's orders.
$guest = wc_create_order();
$guest->add_product( $soap, 1 );
$guest->set_billing_email( 'e2e_cara@example.test' );
$guest->calculate_totals();
$guest->set_status( 'processing' );
$guest->save();
$eves  = order( $eve, array( array( $candle, 4 ) ), 'processing', 0 );
$asked = facts( $cara, 'Where are orders ' . $guest->get_order_number() . ' and ' . $eves->get_order_number() . '?' );
check( ! mentions( $asked, $guest ), 'a guest order with the same email address is left out' );
check( ! mentions( $asked, $eves ), 'another customer\'s order is left out even when the question names it' );

$draft = order( $eve, array( array( $candle, 1 ) ), 'checkout-draft', 0 );
check( ! mentions( facts( $eve, 'my orders ' . $draft->get_order_number() ), $draft ), 'an unfinished checkout is left out' );

// Big orders and empty accounts.
$big   = wc_create_order( array( 'customer_id' => $eve ) );
for ( $i = 1; $i <= 25; $i++ ) {
	$big->add_product( product( 'E2E-ITEM-' . $i, 'Sample item ' . $i, '1.00' ), 1 );
}
$big->calculate_totals();
$big->set_status( 'on-hold' );
$big->save();
$b = block( facts( $eve, 'my big order' ), $big );
check( str_contains( $b, 'Sample item 20' ) && ! str_contains( $b, 'Sample item 21;' ) && str_contains( $b, 'and 5 more' ), 'an order with many items lists 20 and counts the rest', $b );
check( str_contains( $b, 'Status: On hold' ), 'an on-hold order shows its status', $b );

$nobody = customer( 'e2e_finn', 'Finn' );
check( str_contains( facts( $nobody, 'my orders' ), 'Orders: this account has no orders.' ), 'an account with no orders says so' );
check( ! str_contains( facts( $cara, 'my orders', array( 'account:read' ) ), 'Order #' ), 'without orders:read, no orders are shown' );

echo "{$count} checks, {$failures} failed\n";
exit( $failures ? 1 : 0 );
