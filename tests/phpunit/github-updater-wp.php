<?php
/**
 * WordPress stand-ins used only by the GitHub updater tests.
 *
 * Copyright (C) 2026 Arnaud Budkiewicz
 */

declare(strict_types=1);

if ( ! class_exists( 'DoormanTestWpError' ) ) {
	class DoormanTestWpError extends Exception {}
}

if ( ! function_exists( 'is_admin' ) ) {
	function is_admin(): bool {
		return ! empty( $GLOBALS['doorman_test_is_admin'] );
	}
}

if ( ! function_exists( 'wp_doing_cron' ) ) {
	function wp_doing_cron(): bool {
		return ! empty( $GLOBALS['doorman_test_cron'] );
	}
}

if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( $capability, ...$args ): bool {
		unset( $args );
		return ! empty( $GLOBALS['doorman_test_caps'][ (string) $capability ] );
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $thing ): bool {
		return $thing instanceof DoormanTestWpError;
	}
}

if ( ! function_exists( 'wp_remote_get' ) ) {
	function wp_remote_get( $url, $args = array() ) {
		$GLOBALS['doorman_http_log'][] = array(
			'url'  => (string) $url,
			'args' => $args,
		);
		return $GLOBALS['doorman_http_response'] ?? new DoormanTestWpError( 'no response' );
	}
}

if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	function wp_remote_retrieve_response_code( $response ): int {
		return (int) ( is_array( $response ) ? ( $response['response']['code'] ?? 0 ) : 0 );
	}
}

if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	function wp_remote_retrieve_body( $response ): string {
		return is_array( $response ) ? (string) ( $response['body'] ?? '' ) : '';
	}
}

if ( ! function_exists( 'get_site_transient' ) ) {
	function get_site_transient( $transient ) {
		$key = (string) $transient;
		$all = $GLOBALS['doorman_site_transients'] ?? array();
		return array_key_exists( $key, $all ) ? $all[ $key ] : false;
	}
}

if ( ! function_exists( 'set_site_transient' ) ) {
	function set_site_transient( $transient, $value, $expiration = 0 ) {
		$key = (string) $transient;
		$GLOBALS['doorman_site_transients'][ $key ]     = $value;
		$GLOBALS['doorman_site_transient_ttl'][ $key ] = (int) $expiration;
		return true;
	}
}

if ( ! function_exists( 'delete_site_transient' ) ) {
	function delete_site_transient( $transient ): bool {
		unset( $GLOBALS['doorman_site_transients'][ (string) $transient ] );
		return true;
	}
}

if ( ! function_exists( 'wp_using_ext_object_cache' ) ) {
	function wp_using_ext_object_cache(): bool {
		return ! empty( $GLOBALS['doorman_ext_object_cache'] );
	}
}

if ( ! function_exists( 'wp_cache_delete' ) ) {
	function wp_cache_delete( $key, $group = '' ): bool {
		$GLOBALS['doorman_cache_deleted'][] = array( (string) $key, (string) $group );
		// An external object cache stores the site transient in this group.
		if ( 'site-transient' === $group && wp_using_ext_object_cache() ) {
			unset( $GLOBALS['doorman_site_transients'][ (string) $key ] );
		}
		return true;
	}
}
