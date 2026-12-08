<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Front-end: only when NO SEO plugin is active, print the SEO title/description that
 * the user approved (stored in _brightfix_seo_title / _brightfix_seo_desc). Wrapped so that any
 * failure leaves the page exactly as WordPress would render it.
 */
final class Brightfix_SEO_Output {

	public static function init(): void {
		if ( is_admin() ) {
			return;
		}
		add_filter( 'pre_get_document_title', array( __CLASS__, 'title' ), 20 );
		add_action( 'wp_head', array( __CLASS__, 'description' ), 1 );
	}

	private static function post_id(): int {
		if ( Brightfix_Util::seo_plugin() || ! is_singular() || is_feed() || ! apply_filters( 'brightfix_output_seo_tags', true ) ) {
			return 0;
		}
		return (int) get_queried_object_id();
	}

	public static function title( $title ) {
		try {
			$id = self::post_id();
			if ( $id ) {
				$t = (string) get_post_meta( $id, '_brightfix_seo_title', true );
				if ( '' !== $t ) {
					// pre_get_document_title bypasses core's escaping, so escape here.
					return esc_html( $t );
				}
			}
		} catch ( \Throwable $e ) {
			Brightfix_Util::log( 'Brightfix (title): ' . $e->getMessage() );
		}
		return $title;
	}

	public static function description(): void {
		try {
			$id = self::post_id();
			if ( ! $id ) {
				return;
			}
			$d = (string) get_post_meta( $id, '_brightfix_seo_desc', true );
			if ( '' !== $d ) {
				echo '<meta name="description" content="' . esc_attr( $d ) . '" />' . "\n";
			}
		} catch ( \Throwable $e ) {
			Brightfix_Util::log( 'Brightfix (description): ' . $e->getMessage() );
		}
	}
}
