<?php
/**
 * WordPress implementations of the core's platform interfaces.
 *
 * @package DoormanAi
 */

declare(strict_types=1);

namespace DoormanAi\WordPress;

defined( 'ABSPATH' ) || exit;

use DoormanAi\Core\Brain;
use DoormanAi\Core\Cache;
use DoormanAi\Core\Db;
use DoormanAi\Core\Http;
use DoormanAi\Core\Knowledge;

final class WpDb implements Db {

	public function prefix(): string {
		global $wpdb;
		return $wpdb->prefix . 'doormanai_';
	}

	public function run( string $sql, array $params = array() ) {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		$result = $wpdb->query( $this->prepare( $sql, $params ) );
		$wpdb->suppress_errors( $suppress );
		return $result;
	}

	public function all( string $sql, array $params = array() ): array {
		global $wpdb;
		// A failed read must not print an error into a JSON response.
		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( $this->prepare( $sql, $params ), ARRAY_A );
		$wpdb->suppress_errors( $suppress );
		return is_array( $rows ) ? $rows : array();
	}

	private function prepare( string $sql, array $params ): string {
		global $wpdb;
		if ( ! $params ) {
			return $sql;
		}
		// The core's SQL uses `?` placeholders and never a literal `%` or `?`.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $wpdb->prepare( str_replace( '?', '%s', $sql ), $params );
	}
}

final class WpCache implements Cache {

	public function get( string $key ) {
		$value = get_transient( 'dai_' . $key );
		return false === $value ? null : $value;
	}

	public function set( string $key, $value, int $ttl ): void {
		set_transient( 'dai_' . $key, $value, $ttl );
	}
}

final class WpHttp implements Http {

	public function safeGet( string $url, int $max_bytes = 262144 ): ?array {
		// wp_safe_remote_get refuses loopback and private addresses, and unusual ports.
		$response = wp_safe_remote_get(
			$url,
			array(
				'redirection'         => 0,
				'timeout'             => 5,
				'limit_response_size' => $max_bytes,
				'headers'             => array( 'Accept' => 'application/json' ),
				'user-agent'          => 'DoormanAi/' . DOORMAN_AI_VERSION . '; ' . home_url( '/' ),
			)
		);
		return is_wp_error( $response ) ? null : array(
			'status' => (int) wp_remote_retrieve_response_code( $response ),
			'body'   => (string) wp_remote_retrieve_body( $response ),
		);
	}

	public function postJson( string $url, array $headers, array $json, int $timeout = 40 ): ?array {
		$response = wp_remote_post(
			$url,
			array(
				'timeout' => $timeout,
				'headers' => $headers + array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( $json ),
			)
		);
		return is_wp_error( $response ) ? null : array(
			'status' => (int) wp_remote_retrieve_response_code( $response ),
			'body'   => (string) wp_remote_retrieve_body( $response ),
		);
	}
}

/** The site's public content: posts, pages, and products. */
final class WpKnowledge implements Knowledge {

	private const STOPWORDS = array( 'the', 'and', 'for', 'are', 'with', 'you', 'your', 'that', 'this', 'what', 'when', 'where', 'which', 'how', 'can', 'does', 'have', 'has', 'from', 'about', 'user', 'users', 'wants', 'want', 'would', 'like', 'please', 'personal', 'agent', 'words', 'own', 'their', 'they', 'them', 'there', 'who', 'why', 'will', 'was', 'were', 'not', 'but', 'any', 'all', 'les', 'des', 'une', 'est', 'pour', 'que', 'qui', 'dans', 'avec', 'sur', 'vous', 'votre' );

	public function overview(): string {
		$cached = get_transient( 'dai_overview' );
		if ( is_string( $cached ) ) {
			return $cached;
		}
		$lines = array(
			'Name: ' . wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'Tagline: ' . wp_specialchars_decode( get_bloginfo( 'description' ), ENT_QUOTES ),
			'Address: ' . home_url( '/' ),
			'Language: ' . get_bloginfo( 'language' ),
		);
		$front = (int) get_option( 'page_on_front' );
		if ( $front ) {
			$lines[] = 'Home page: ' . self::excerpt( get_post( $front ), 1200 );
		}
		$pages = get_pages(
			array(
				'post_status' => 'publish',
				'sort_column' => 'menu_order,post_title',
				'number'      => 30,
			)
		);
		if ( $pages ) {
			$lines[] = 'Pages:';
			foreach ( $pages as $page ) {
				if ( '' === $page->post_password ) {
					$lines[] = '- ' . get_the_title( $page ) . ': ' . get_permalink( $page );
				}
			}
		}
		$overview = implode( "\n", $lines );
		set_transient( 'dai_overview', $overview, 10 * MINUTE_IN_SECONDS );
		return $overview;
	}

	public function search( string $query, int $limit = 4 ): array {
		$words = array();
		foreach ( preg_split( '/[^\p{L}\p{N}]+/u', mb_strtolower( $query ) ) ?: array() as $word ) {
			if ( mb_strlen( $word ) >= 3 && ! in_array( $word, self::STOPWORDS, true ) ) {
				$words[ $word ] = mb_strlen( $word );
			}
		}
		arsort( $words );
		$types = array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) );
		$score = array();
		// WordPress search needs every word to match, so search the strongest words one at a time and rank by hits.
		foreach ( array_slice( array_keys( $words ), 0, 5 ) as $word ) {
			$found = get_posts(
				array(
					's'                => $word,
					'post_type'        => $types,
					'post_status'      => 'publish',
					'has_password'     => false,
					'posts_per_page'   => 5,
					'fields'           => 'ids',
					'suppress_filters' => false,
				)
			);
			foreach ( $found as $rank => $post_id ) {
				$score[ $post_id ] = ( $score[ $post_id ] ?? 0 ) + 10 - $rank;
			}
		}
		arsort( $score );
		$pages = array();
		foreach ( array_slice( array_keys( $score ), 0, $limit ) as $post_id ) {
			$post = get_post( $post_id );
			if ( ! $post ) {
				continue;
			}
			$excerpt = self::excerpt( $post, 1500 );
			if ( 'product' === $post->post_type && function_exists( 'wc_get_product' ) ) {
				$product = wc_get_product( $post_id );
				if ( $product && '' !== (string) $product->get_price() ) {
					$excerpt = 'Price: ' . $product->get_price() . ' ' . get_woocommerce_currency() . '. ' . ( $product->is_in_stock() ? 'In stock. ' : 'Out of stock. ' ) . $excerpt;
				}
			}
			$pages[] = array(
				'title'   => wp_specialchars_decode( get_the_title( $post ), ENT_QUOTES ),
				'url'     => (string) get_permalink( $post ),
				'excerpt' => $excerpt,
			);
		}
		return $pages;
	}

	private static function excerpt( ?\WP_Post $post, int $length ): string {
		if ( ! $post || '' !== $post->post_password ) {
			return '';
		}
		$text = wp_strip_all_tags( strip_shortcodes( $post->post_excerpt . "\n" . $post->post_content ), true );
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		return mb_strlen( $text ) > $length ? mb_substr( $text, 0, $length ) . '…' : $text;
	}
}

/** Stops the brain after a daily number of replies, so an open endpoint can't run up the owner's bill. */
final class BudgetedBrain implements Brain {

	public function __construct( private Brain $inner, private Limits $limits, private int $daily ) {}

	public function reply( array $messages, array $context ): string {
		$bucket = 'replies_' . gmdate( 'Ymd' );
		if ( ! $this->limits->allow( $bucket, $this->daily, DAY_IN_SECONDS ) ) {
			return __( 'The assistant has answered as many questions as it can today. Please try again tomorrow, or use the contact page.', 'doorman-ai' );
		}
		try {
			return $this->inner->reply( $messages, $context );
		} catch ( \DoormanAi\Core\ProviderError $e ) {
			// No reply was written, so it doesn't count toward today's limit.
			$this->limits->giveBack( $bucket, DAY_IN_SECONDS );
			throw $e;
		}
	}
}

/** Simple counters with expiry. They are approximate under heavy concurrency, which is fine for abuse limits. */
final class Limits {

	public function __construct( private Cache $cache ) {}

	public function allow( string $bucket, int $limit, int $window ): bool {
		if ( $limit <= 0 ) {
			return false;
		}
		$count = (int) $this->cache->get( 'lim_' . $bucket );
		if ( $count >= $limit ) {
			return false;
		}
		$this->cache->set( 'lim_' . $bucket, $count + 1, $window );
		return true;
	}

	/** Undoes one allow() in the bucket, such as for work that failed before it cost anything. */
	public function giveBack( string $bucket, int $window ): void {
		$count = (int) $this->cache->get( 'lim_' . $bucket );
		if ( $count > 0 ) {
			$this->cache->set( 'lim_' . $bucket, $count - 1, $window );
		}
	}

	public function used( string $bucket ): int {
		return (int) $this->cache->get( 'lim_' . $bucket );
	}

	/** A bucket name for the visitor, without storing their IP address. */
	public static function visitor(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return substr( hash_hmac( 'sha256', $ip, wp_salt( 'nonce' ) ), 0, 24 );
	}
}
