<?php
/**
 * The chat button's screen position: the allow-list, and the layout the widget ships.
 */

declare(strict_types=1);

use DoormanAi\WordPress\Plugin;

check( 'bottom-right' === Plugin::defaults()['widget_position'], 'the widget sits at the bottom right unless a site owner moves it' );

foreach ( Plugin::WIDGET_POSITIONS as $widget_position ) {
	check( $widget_position === Plugin::widgetPosition( ' ' . strtoupper( $widget_position ) . ' ' ), "{$widget_position} is kept" );
}
check( 'bottom-right' === Plugin::widgetPosition( '' ), 'an empty position is bottom-right' );
check( 'bottom-right' === Plugin::widgetPosition( 'top-left' ), 'an unknown position is bottom-right' );
check( 'bottom-right' === Plugin::widgetPosition( 'bottom-right<script>' ), 'a value outside the list is bottom-right' );

$widget_js = (string) file_get_contents( dirname( __DIR__ ) . '/assets/widget.js' );
foreach ( Plugin::WIDGET_POSITIONS as $widget_position ) {
	check( str_contains( $widget_js, $widget_position ), "the widget anchors {$widget_position}" );
}
check( str_contains( $widget_js, 'translateX(-50%)' ), 'bottom-center uses translateX(-50%)' );
check( str_contains( $widget_js, 'translateY(-50%)' ), 'the middle positions use translateY(-50%)' );
check( str_contains( $widget_js, 'max-width: 520px' ), 'a narrow screen drops the middle positions to the bottom' );
check(
	str_contains( $widget_js, 'right: 20px' ) && str_contains( $widget_js, 'left: 20px' ) && str_contains( $widget_js, 'bottom: 20px' ) && str_contains( $widget_js, 'top: 50%' ),
	'the button sits 20px from the edges, and the middle positions use the vertical center'
);
