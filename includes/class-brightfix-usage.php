<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Daily token accounting + budget. Cache reads are counted at 10% (their relative price).
 */
final class Brightfix_Usage {

	const OPT = 'brightfix_usage';

	public static function today(): array {
		$u = get_option( self::OPT, array() );
		$d = gmdate( 'Y-m-d' );
		if ( ! is_array( $u ) || ( $u['date'] ?? '' ) !== $d ) {
			$u = array( 'date' => $d, 'input' => 0, 'output' => 0, 'cache_read' => 0, 'requests' => 0 );
		}
		return $u;
	}

	public static function add( array $usage ): array {
		$u                = self::today();
		$u['input']      += (int) ( $usage['input_tokens'] ?? 0 ) + (int) ( $usage['cache_creation_input_tokens'] ?? 0 );
		$u['cache_read'] += (int) ( $usage['cache_read_input_tokens'] ?? 0 );
		$u['output']     += (int) ( $usage['output_tokens'] ?? 0 );
		$u['requests']++;
		update_option( self::OPT, $u, false );
		return $u;
	}

	public static function weighted( array $u ): int {
		return (int) $u['input'] + (int) $u['output'] + (int) floor( (int) $u['cache_read'] / 10 );
	}

	public static function summary(): array {
		$u = self::today();
		return array(
			'used'     => self::weighted( $u ),
			'budget'   => (int) Brightfix_Settings::get( 'daily_token_budget' ),
			'requests' => (int) $u['requests'],
		);
	}

	public static function over_budget(): bool {
		$budget = (int) Brightfix_Settings::get( 'daily_token_budget' );
		return $budget > 0 && self::weighted( self::today() ) >= $budget;
	}
}
