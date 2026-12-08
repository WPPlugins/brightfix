<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Donation prompts, all inside the plugin's own pages (WordPress.org guideline 11: no
 * admin-wide nags, everything dismissible). Plain links only: nothing is loaded from or
 * sent to Liberapay (guidelines 6/7, COMPLIANCE R1/R7).
 *
 *  A. "Support Brightfix" button in the plugin's page header (always).
 *  C. A thank-you line under "All done!" after Approve all. "Not now" or clicking Donate hides
 *     it for LATER_DAYS days; "done" hides it for good.
 *  (B, a card on the Assistant page, was removed in 2.6.2 at the owner's request.)
 *
 * The choice is per administrator (user meta), so one admin's "donated" doesn't hide it for others.
 */
final class Brightfix_Donate {

	const URL              = 'https://liberapay.com/BrightFix/donate';
	const META             = 'brightfix_donate';
	const INSTALLED_OPT    = 'brightfix_installed'; // Only cleaned up by Reset/uninstall (used by 2.6.0–2.6.1).
	const LATER_DAYS       = 60;
	const ACTIONS          = array( 'later', 'done', 'clicked' );

	/** 'open' (prompts may show), 'later' (hidden until a date) or 'done' (hidden for good). */
	public static function state( int $user_id = 0 ): string {
		$user_id = $user_id ? $user_id : get_current_user_id();
		$m       = get_user_meta( $user_id, self::META, true );
		if ( ! is_array( $m ) || empty( $m['state'] ) ) {
			return 'open';
		}
		if ( 'done' === $m['state'] ) {
			return 'done';
		}
		return ( (int) ( $m['until'] ?? 0 ) > time() ) ? 'later' : 'open';
	}

	/** Records an administrator's choice. Returns the new state. */
	public static function remember( string $action, int $user_id = 0 ): string {
		$user_id = $user_id ? $user_id : get_current_user_id();
		if ( ! in_array( $action, self::ACTIONS, true ) || ! $user_id ) {
			return self::state( $user_id );
		}
		$value = 'done' === $action
			? array( 'state' => 'done', 'time' => time() )
			: array( 'state' => 'later', 'until' => time() + self::LATER_DAYS * DAY_IN_SECONDS, 'time' => time() );
		update_user_meta( $user_id, self::META, $value );
		return self::state( $user_id );
	}

	/** A: header button. */
	public static function header_button(): string {
		return '<a class="button brightfix-donate-btn" href="' . esc_url( self::URL ) . '" target="_blank" rel="noopener noreferrer" data-brightfix-donate="clicked">'
			. '<span aria-hidden="true">♥</span> ' . esc_html__( 'Support Brightfix', 'brightfix' ) . '</a>';
	}

	/** Data for admin.js (C: thank-you line). */
	public static function js_data(): array {
		return array(
			'url'    => self::URL,
			'thanks' => 'open' === self::state(),
		);
	}

	/** REST: POST /donate {action: later|done|clicked}. */
	public static function rest( WP_REST_Request $req ) {
		return array( 'state' => self::remember( (string) $req->get_param( 'action' ) ) );
	}
}
