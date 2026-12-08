<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Brightfix_Util {

	/** Writes to the PHP error log only while WP_DEBUG_LOG (or WP_DEBUG) is on; silent on live sites. */
	public static function log( string $msg ): void {
		if ( ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) || ( defined( 'WP_DEBUG' ) && WP_DEBUG ) ) {
			error_log( $msg ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- only when debugging is on.
		}
	}

	/**
	 * Capability required for everything in this plugin (filterable).
	 * On multisite only super admins: the tools reach server-wide data (debug log,
	 * DB stats) and the shared API key, which sub-site admins must not control.
	 */
	public static function capability(): string {
		return (string) apply_filters( 'brightfix_capability', is_multisite() ? 'manage_network_options' : 'manage_options' );
	}

	public static function can(): bool {
		return current_user_can( self::capability() );
	}

	/** Which SEO plugin (if any) is active. */
	public static function seo_plugin(): string {
		if ( defined( 'WPSEO_VERSION' ) ) {
			return 'yoast';
		}
		if ( defined( 'RANK_MATH_VERSION' ) ) {
			return 'rankmath';
		}
		if ( defined( 'SEOPRESS_VERSION' ) ) {
			return 'seopress';
		}
		if ( defined( 'AIOSEO_VERSION' ) ) {
			return 'aioseo';
		}
		if ( defined( 'THE_SEO_FRAMEWORK_VERSION' ) ) {
			return 'tsf';
		}
		if ( defined( 'SLIM_SEO_VER' ) ) {
			return 'slimseo';
		}
		if ( defined( 'SMARTCRAWL_VERSION' ) ) {
			return 'smartcrawl';
		}
		if ( defined( 'SQ_VERSION' ) ) {
			return 'squirrly';
		}
		if ( class_exists( 'Jetpack' ) && method_exists( 'Jetpack', 'is_module_active' ) && \Jetpack::is_module_active( 'seo-tools' ) ) {
			return 'jetpack';
		}
		return (string) apply_filters( 'brightfix_detected_seo_plugin', '' );
	}

	/** Post-meta keys used for SEO title / description for the active SEO plugin. */
	public static function seo_keys(): array {
		$plugin = self::seo_plugin();
		return match ( $plugin ) {
			'yoast'    => array( 'plugin' => $plugin, 'title' => '_yoast_wpseo_title', 'desc' => '_yoast_wpseo_metadesc', 'writable' => true ),
			'rankmath' => array( 'plugin' => $plugin, 'title' => 'rank_math_title', 'desc' => 'rank_math_description', 'writable' => true ),
			'seopress' => array( 'plugin' => $plugin, 'title' => '_seopress_titles_title', 'desc' => '_seopress_titles_desc', 'writable' => true ),
			'tsf'      => array( 'plugin' => $plugin, 'title' => '_genesis_title', 'desc' => '_genesis_description', 'writable' => true ),
			// All in One SEO keeps its data in {prefix}aioseo_posts (see Brightfix_SEO_Store); these are its post-meta mirrors.
			'aioseo'   => array( 'plugin' => $plugin, 'title' => '_aioseo_title', 'desc' => '_aioseo_description', 'writable' => Brightfix_SEO_Store::aioseo_ready() ),
			// No SEO plugin: we store the values and print them ourselves (Brightfix_SEO_Output).
			''         => array( 'plugin' => 'brightfix', 'title' => '_brightfix_seo_title', 'desc' => '_brightfix_seo_desc', 'writable' => true ),
			// Slim SEO, SmartCrawl, Squirrly, Jetpack…: storage we
			// don't write to. the AI gives suggestions in chat instead.
			default    => array( 'plugin' => $plugin, 'title' => '_brightfix_seo_title', 'desc' => '_brightfix_seo_desc', 'writable' => false ),
		};
	}

	/** Public post types except attachments. */
	public static function public_types(): array {
		$types = get_post_types( array( 'public' => true ), 'names' );
		unset( $types['attachment'] );
		return array_values( $types );
	}

	/** Multibyte-safe length (Arabic, CJK, emoji…). */
	public static function len( $str ): int {
		return (int) mb_strlen( (string) $str, 'UTF-8' );
	}

	/** Multibyte-safe truncation. */
	public static function trunc( $str, int $len ): string {
		$str = (string) $str;
		return self::len( $str ) > $len ? mb_substr( $str, 0, $len, 'UTF-8' ) . '…[truncated]' : $str;
	}

	/** Unicode-aware word count (str_word_count() returns 0 for Arabic and other scripts). */
	public static function word_count( $html ): int {
		$text = wp_strip_all_tags( strip_shortcodes( (string) $html ) );
		$n    = preg_match_all( "/[\\p{L}\\p{N}][\\p{L}\\p{N}\\p{M}'’-]*/u", $text );
		if ( false === $n ) {
			return str_word_count( $text ); // Invalid UTF-8 fallback.
		}
		return (int) $n;
	}

	public static function finding( string $severity, string $area, string $message, $detail = null ): array {
		$f = array( 'severity' => $severity, 'area' => $area, 'message' => $message );
		if ( null !== $detail ) {
			$f['detail'] = $detail;
		}
		return $f;
	}

	/** Mask personal data / secrets before text leaves the server. */
	public static function mask( string $s ): string {
		$s = str_replace( array( ABSPATH, WP_CONTENT_DIR ), array( '[wp]/', '[wp-content]' ), $s );
		$s = (string) preg_replace( '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[email]', $s );
		$s = (string) preg_replace( '/\b(?:\d{1,3}\.){3}\d{1,3}\b/', '[ip]', $s );
		$s = (string) preg_replace( '/\b(?:[0-9a-f]{1,4}:){4,7}[0-9a-f]{1,4}\b/i', '[ip]', $s );
		$s = (string) preg_replace( '/\b(sk-ant-|sk-|ghp_|xox[abp]-)[A-Za-z0-9_\-]{8,}/', '$1[redacted]', $s );
		$s = (string) preg_replace( '/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=\-]{8,}/i', '$1 [redacted]', $s );
		$s = (string) preg_replace( '#([a-z][a-z0-9+.\-]*://[^:/\s@]+:)[^@\s/]+@#i', '$1[redacted]@', $s );
		$s = (string) preg_replace( '/((?:pass(?:word)?|pwd|token|secret|api[_-]?key|auth|key|nonce|session)[\'"]?\s*[=:]\s*[\'"]?)[^\s&\'",;]+/i', '$1[redacted]', $s );
		return $s;
	}

	public static function host( string $url ): string {
		return strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
	}

	/** Effective port of a URL (explicit, or 80/443 from the scheme). */
	public static function port( string $url ): int {
		$p = wp_parse_url( $url );
		if ( ! empty( $p['port'] ) ) {
			return (int) $p['port'];
		}
		return 'https' === strtolower( (string) ( $p['scheme'] ?? '' ) ) ? 443 : 80;
	}

	/** Same site = same host, http(s) only, and the site's own port (or 80/443). */
	public static function is_own_url( string $url ): bool {
		$home   = home_url( '/' );
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || '' === self::host( $home ) || self::host( $url ) !== self::host( $home ) ) {
			return false;
		}
		$port = self::port( $url );
		return $port === self::port( $home ) || in_array( $port, array( 80, 443 ), true );
	}

	/** Normalise a value to a comparable string (used for change detection). */
	public static function norm( $v ): string {
		if ( is_array( $v ) ) {
			ksort( $v );
			return (string) wp_json_encode( array_map( array( __CLASS__, 'norm' ), $v ) );
		}
		return trim( str_replace( "\r\n", "\n", (string) $v ) );
	}
}
