<?php
declare(strict_types=1);

namespace DoormanAi\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * Counts the AI provider's tokens per day, so the settings page can show how much of each prompt
 * came from the provider's cache. A handful of numbers in one option, kept for 30 days.
 *
 * Two replies finishing at the same instant can each read the day before the other writes it, so a
 * count can come out a little low on a busy site. It's a guide to spending, not a bill.
 */
final class Usage {

	public const OPTION = 'doorman_ai_usage';
	private const DAYS  = 30;

	/** @param array{prompt:int,cached:int,reply:int,reasoning:int} $tokens */
	public static function record( array $tokens ): void {
		$days = self::all();
		$day  = gmdate( 'Ymd' );
		$row  = $days[ $day ] ?? array();
		$row['requests'] = (int) ( $row['requests'] ?? 0 ) + 1;
		foreach ( array( 'prompt', 'cached', 'reply', 'reasoning' ) as $field ) {
			$row[ $field ] = (int) ( $row[ $field ] ?? 0 ) + max( 0, (int) ( $tokens[ $field ] ?? 0 ) );
		}
		$days[ $day ] = $row;
		$from         = gmdate( 'Ymd', time() - ( self::DAYS - 1 ) * DAY_IN_SECONDS );
		$days         = array_filter( $days, static fn( $key ): bool => (string) $key >= $from, ARRAY_FILTER_USE_KEY );
		krsort( $days, SORT_STRING );
		$days = array_slice( $days, 0, self::DAYS, true ); // A cap, in case the clock went backwards.
		update_option( self::OPTION, $days, false );
	}

	/**
	 * Totals over the last $days days, today included.
	 *
	 * @return array{requests:int,prompt:int,cached:int,reply:int,reasoning:int}
	 */
	public static function total( int $days ): array {
		$sum  = array_fill_keys( array( 'requests', 'prompt', 'cached', 'reply', 'reasoning' ), 0 );
		$from = gmdate( 'Ymd', time() - ( max( 1, $days ) - 1 ) * DAY_IN_SECONDS );
		foreach ( self::all() as $day => $row ) {
			if ( (string) $day >= $from ) {
				foreach ( $sum as $field => $value ) {
					$sum[ $field ] = $value + (int) ( $row[ $field ] ?? 0 );
				}
			}
		}
		return $sum;
	}

	/** @return array<string,array<string,int>> */
	private static function all(): array {
		$days = get_option( self::OPTION, array() );
		return is_array( $days ) ? array_filter( $days, 'is_array' ) : array();
	}
}
