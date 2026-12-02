<?php
/**
 * Test data for the sign-in end-to-end test: two customers, and orders for the first.
 * php tests/e2e/setup.php /path/to/wordpress   (WooCommerce active; a throwaway site only)
 */

$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost';
require $argv[1] . '/wp-load.php';

function e2e_user( string $login, string $email, string $first ): int {
	$user = get_user_by( 'login', $login );
	if ( $user ) {
		return (int) $user->ID;
	}
	return (int) wp_insert_user(
		array(
			'user_login' => $login,
			'user_email' => $email,
			'user_pass'  => 'e2e-' . $login . '-pass',
			'first_name' => $first,
			'last_name'  => 'Tester',
			'role'       => 'customer',
		)
	);
}

$ana = e2e_user( 'e2e_ana', 'ana@example.test', 'Ana' );
$bob = e2e_user( 'e2e_bob', 'bob@example.test', 'Bob' );

$product = wc_get_product_id_by_sku( 'E2E-CANDLE' );
if ( ! $product ) {
	$p = new WC_Product_Simple();
	$p->set_name( 'Lavender candle' );
	$p->set_sku( 'E2E-CANDLE' );
	$p->set_regular_price( '24.00' );
	$product = $p->save();
}

foreach ( wc_get_orders( array( 'customer_id' => $ana, 'limit' => -1 ) ) as $old ) {
	$old->delete( true );
}
foreach ( wc_get_orders( array( 'customer_id' => $bob, 'limit' => -1 ) ) as $old ) {
	$old->delete( true );
}

$shipped = wc_create_order( array( 'customer_id' => $ana ) );
$shipped->add_product( wc_get_product( $product ), 2 );
$shipped->set_shipping_city( 'Lyon' );
$shipped->set_shipping_country( 'FR' );
$shipped->calculate_totals();
$shipped->update_status( 'completed' );
$shipped->update_meta_data(
	'_wc_shipment_tracking_items',
	array( array( 'tracking_provider' => 'colissimo', 'tracking_number' => '6A12345678901', 'custom_tracking_link' => '' ) )
);
$shipped->save();
$shipped->add_order_note( 'Your parcel left our warehouse.', 1 );

$waiting = wc_create_order( array( 'customer_id' => $ana ) );
$waiting->add_product( wc_get_product( $product ), 1 );
$waiting->calculate_totals();
$waiting->update_status( 'processing' );

$other = wc_create_order( array( 'customer_id' => $bob ) );
$other->add_product( wc_get_product( $product ), 5 );
$other->calculate_totals();
$other->update_status( 'processing' );

echo json_encode(
	array(
		'ana'    => $ana,
		'bob'    => $bob,
		'orders' => array( $shipped->get_order_number(), $waiting->get_order_number() ),
		'other'  => $other->get_order_number(),
	)
), "\n";
