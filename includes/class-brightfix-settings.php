<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Brightfix_Settings {

	const OPT = 'brightfix_settings';

	const GEMINI_TIERS = array( 'paid', 'free', 'unsure' );

	/** Set only by the plugin's own PHP writes (never by a request), to skip the agreement check. */
	private static bool $internal = false;

	public static function defaults(): array {
		return array(
			'provider'           => 'anthropic', // anthropic | gemini
			'gemini_key_enc'     => '',
			'gemini_model'       => 'gemini-3.8-flash',
			'gemini_tier'        => 'unsure', // paid | free | unsure (self-declared; decides the warnings shown)
			'auth_mode'          => 'api_key', // api_key | proxy
			'api_key_enc'        => '',
			'workspace_id'       => '',
			'proxy_url'          => '',
			'proxy_token_enc'    => '',
			'proxy_auth_header'  => 'authorization', // authorization | x-api-key | custom
			'proxy_custom_header' => '',
			'proxy_allow_private' => 0,
			'model'              => 'claude-sonnet-5-5',
			'effort'             => 'medium', // default | low | medium | high | xhigh | max
			'max_tokens'         => 4096,
			'max_iterations'     => 8,
			'request_timeout'    => 100,
			'daily_token_budget' => 500000,
			'allow_debug_log'    => 1,
			'allow_fetch'        => 1,
			'allow_comments'     => 1,
			'history_days'       => 7, // 0 = don't save chats
			'reply_language'     => 'user', // user = each admin's WordPress language | site | a language code
		);
	}

	const HISTORY_DAYS     = array( 0, 1, 3, 7, 14, 30, 90 ); // Shown in the dropdown; any 1–3650 via "Custom…".
	const MAX_HISTORY_DAYS = 3650;

	/** 0 = don't save chats; 1–3650 days. Anything invalid (negative, text) falls back to 7, never to 0. */
	public static function clean_days( $v ): int {
		return ( is_numeric( $v ) && (int) $v >= 0 ) ? min( self::MAX_HISTORY_DAYS, (int) $v ) : 7;
	}

	/** Import settings saved under the plugin's previous name (already sanitised there). */
	public static function import( array $raw ): void {
		self::$internal = true;
		update_option( self::OPT, self::validate( wp_parse_args( $raw, self::defaults() ) ) );
		self::$internal = false;
	}

	/** Remove one saved secret right away (Settings → "Remove saved key"). */
	public static function remove_secret( string $which ): bool {
		$field = array( 'api_key' => 'api_key_enc', 'gemini_key' => 'gemini_key_enc', 'proxy_token' => 'proxy_token_enc' )[ $which ] ?? '';
		if ( '' === $field ) {
			return false;
		}
		$all           = self::all();
		$all[ $field ] = '';
		self::$internal = true; // Removing a secret never needs the agreement.
		update_option( self::OPT, self::validate( $all ) );
		self::$internal = false;
		return '' === (string) self::get( $field );
	}

	public static function init(): void {
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
	}

	public static function register(): void {
		register_setting(
			'brightfix_group',
			self::OPT,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => self::defaults(),
				'show_in_rest'      => false,
			)
		);
	}

	public static function all(): array {
		$o = get_option( self::OPT, array() );
		return wp_parse_args( is_array( $o ) ? $o : array(), self::defaults() );
	}

	public static function get( string $key ) {
		$a = self::all();
		return $a[ $key ] ?? null;
	}

	/* ------------------------- secrets (constants win) ------------------------- */

	public static function api_key(): string {
		if ( defined( 'BRIGHTFIX_API_KEY' ) && BRIGHTFIX_API_KEY ) {
			return (string) BRIGHTFIX_API_KEY;
		}
		return self::decrypt( (string) self::get( 'api_key_enc' ) );
	}

	public static function gemini_key(): string {
		if ( defined( 'BRIGHTFIX_GEMINI_API_KEY' ) && BRIGHTFIX_GEMINI_API_KEY ) {
			return (string) BRIGHTFIX_GEMINI_API_KEY;
		}
		return self::decrypt( (string) self::get( 'gemini_key_enc' ) );
	}

	public static function provider(): string {
		return 'gemini' === self::get( 'provider' ) ? 'gemini' : 'anthropic';
	}

	/** Model of the active provider. */
	public static function active_model(): string {
		return 'gemini' === self::provider() ? (string) self::get( 'gemini_model' ) : (string) self::get( 'model' );
	}

	/** "Claude" or "Gemini" (for UI text and the system prompt). */
	public static function ai_name(): string {
		return 'gemini' === self::provider() ? 'Gemini' : 'Claude';
	}

	public static function proxy_url(): string {
		if ( defined( 'BRIGHTFIX_PROXY_URL' ) && BRIGHTFIX_PROXY_URL ) {
			return (string) BRIGHTFIX_PROXY_URL;
		}
		return (string) self::get( 'proxy_url' );
	}

	public static function proxy_token(): string {
		if ( defined( 'BRIGHTFIX_PROXY_TOKEN' ) && BRIGHTFIX_PROXY_TOKEN ) {
			return (string) BRIGHTFIX_PROXY_TOKEN;
		}
		return self::decrypt( (string) self::get( 'proxy_token_enc' ) );
	}

	public static function is_configured(): bool {
		if ( 'gemini' === self::provider() ) {
			return '' !== self::gemini_key();
		}
		if ( 'proxy' === self::get( 'auth_mode' ) ) {
			return '' !== trim( self::proxy_url() );
		}
		return '' !== self::api_key();
	}

	/** A secret is stored but can't be decrypted (e.g. salts were rotated). */
	public static function decrypt_failed(): bool {
		foreach ( array( 'api_key_enc', 'proxy_token_enc', 'gemini_key_enc' ) as $k ) {
			$v = (string) self::get( $k );
			if ( '' !== $v && '' === self::decrypt( $v ) ) {
				return true;
			}
		}
		return false;
	}

	/* ------------------------------ sanitising ------------------------------ */

	/**
	 * Called by the Settings API. WordPress may call this twice on the first save
	 * (update_option → add_option → sanitize_option), the second time with the
	 * already-sanitised array; detect that and only validate, so secrets survive.
	 */
	public static function sanitize( $in ): array {
		if ( ! is_array( $in ) ) {
			return self::all();
		}
		if ( array_key_exists( 'api_key_enc', $in ) || array_key_exists( 'proxy_token_enc', $in ) || array_key_exists( 'gemini_key_enc', $in ) ) {
			// Second pass of the same save, or the plugin's own write. A crafted request that
			// posts raw *_enc fields still can't skip the agreement.
			$p = 'gemini' === ( $in['provider'] ?? '' ) ? 'gemini' : 'anthropic';
			if ( ! self::$internal && ! Brightfix_Consent::has( $p ) ) {
				return self::all();
			}
			return self::validate( wp_parse_args( $in, self::defaults() ) );
		}

		// The agreement for the selected provider is required to save anything. Checked here,
		// on the server: a Save button enabled through the browser's dev tools changes nothing.
		$chosen = ( isset( $in['provider'] ) && 'gemini' === $in['provider'] ) ? 'gemini' : ( isset( $in['provider'] ) ? 'anthropic' : self::provider() );
		if ( ! Brightfix_Consent::accept( $in, $chosen, 'settings' ) ) {
			if ( function_exists( 'add_settings_error' ) ) {
				/* translators: %s: Anthropic (Claude) or Google (Gemini) */
				add_settings_error( self::OPT, 'brightfix_consent', sprintf( __( 'Settings were not saved: tick every box of the agreement for %s and the Terms of Use first (Agreement section).', 'brightfix' ), Brightfix_Consent::provider_name( $chosen ) ), 'error' );
			}
			return self::all();
		}

		$out              = self::all();
		$out['auth_mode'] = ( isset( $in['auth_mode'] ) && 'proxy' === $in['auth_mode'] ) ? 'proxy' : 'api_key';
		if ( isset( $in['provider'] ) ) {
			$out['provider'] = $in['provider'];
		}
		if ( ! empty( $in['gemini_api_key'] ) ) {
			$out['gemini_key_enc'] = self::encrypt( trim( (string) $in['gemini_api_key'] ) );
		}
		if ( ! empty( $in['clear_gemini_key'] ) ) {
			$out['gemini_key_enc'] = '';
		}
		if ( isset( $in['gemini_tier'] ) ) {
			$out['gemini_tier'] = $in['gemini_tier'];
		}
		if ( isset( $in['gemini_model'] ) ) {
			$out['gemini_model'] = '__custom__' === $in['gemini_model'] ? (string) ( $in['gemini_model_custom'] ?? '' ) : $in['gemini_model'];
		}

		if ( ! empty( $in['api_key'] ) ) {
			$out['api_key_enc'] = self::encrypt( trim( (string) $in['api_key'] ) );
		}
		if ( ! empty( $in['clear_api_key'] ) ) {
			$out['api_key_enc'] = '';
		}
		if ( ! empty( $in['proxy_token'] ) ) {
			$out['proxy_token_enc'] = self::encrypt( trim( (string) $in['proxy_token'] ) );
		}
		if ( ! empty( $in['clear_proxy_token'] ) ) {
			$out['proxy_token_enc'] = '';
		}
		foreach ( array( 'workspace_id', 'proxy_url', 'proxy_auth_header', 'proxy_custom_header', 'model', 'effort', 'max_tokens', 'max_iterations', 'request_timeout', 'daily_token_budget', 'history_days', 'reply_language' ) as $k ) {
			if ( isset( $in[ $k ] ) ) {
				$out[ $k ] = $in[ $k ];
			}
		}
		// Keep chat history: "Custom…" sends the typed number of days.
		if ( isset( $in['history_days'] ) && 'custom' === $in['history_days'] ) {
			$out['history_days'] = absint( $in['history_days_custom'] ?? 0 ) ?: 7;
		}
		// Model dropdown: "Other model ID…" sends the typed ID in model_custom.
		if ( isset( $in['model'] ) && '__custom__' === $in['model'] ) {
			$out['model'] = (string) ( $in['model_custom'] ?? '' );
		}
		$out['allow_debug_log']     = empty( $in['allow_debug_log'] ) ? 0 : 1;
		$out['allow_fetch']         = empty( $in['allow_fetch'] ) ? 0 : 1;
		$out['allow_comments']      = empty( $in['allow_comments'] ) ? 0 : 1;
		$out['proxy_allow_private'] = empty( $in['proxy_allow_private'] ) ? 0 : 1;

		return self::validate( $out );
	}

	private static function validate( array $s ): array {
		$d = self::defaults();
		if ( '__custom__' === ( $s['model'] ?? '' ) ) {
			$s['model'] = (string) ( $s['model_custom'] ?? '' );
		}
		$gm = sanitize_text_field( (string) ( $s['gemini_model'] ?? '' ) );
		if ( '__custom__' === $gm ) {
			$gm = sanitize_text_field( (string) ( $s['gemini_model_custom'] ?? '' ) );
		}
		$out = array(
			'provider'           => 'gemini' === ( $s['provider'] ?? '' ) ? 'gemini' : 'anthropic',
			'gemini_key_enc'     => (string) ( $s['gemini_key_enc'] ?? '' ),
			'gemini_model'       => '' !== $gm ? $gm : $d['gemini_model'],
			'gemini_tier'        => in_array( $s['gemini_tier'] ?? '', self::GEMINI_TIERS, true ) ? $s['gemini_tier'] : 'unsure',
			'auth_mode'          => 'proxy' === $s['auth_mode'] ? 'proxy' : 'api_key',
			'api_key_enc'        => (string) $s['api_key_enc'],
			'workspace_id'       => self::clean_workspace_id( (string) $s['workspace_id'] ),
			'proxy_url'          => esc_url_raw( trim( (string) $s['proxy_url'] ), array( 'http', 'https' ) ),
			'proxy_token_enc'    => (string) $s['proxy_token_enc'],
			'proxy_auth_header'  => self::clean_auth_header( (string) $s['proxy_auth_header'] ),
			'proxy_custom_header' => self::clean_header_name( (string) $s['proxy_custom_header'] ),
			'proxy_allow_private' => empty( $s['proxy_allow_private'] ) ? 0 : 1,
			'model'              => sanitize_text_field( (string) $s['model'] ),
			'effort'             => self::clean_effort( (string) ( $s['effort'] ?? 'medium' ) ),
			'max_tokens'         => max( 512, min( 32000, absint( $s['max_tokens'] ) ) ),
			'max_iterations'     => max( 1, min( 20, absint( $s['max_iterations'] ) ) ),
			'request_timeout'    => max( 15, min( 300, absint( $s['request_timeout'] ) ) ),
			'daily_token_budget' => absint( $s['daily_token_budget'] ),
			'allow_debug_log'    => empty( $s['allow_debug_log'] ) ? 0 : 1,
			'allow_fetch'        => empty( $s['allow_fetch'] ) ? 0 : 1,
			'allow_comments'     => ! isset( $s['allow_comments'] ) || ! empty( $s['allow_comments'] ) ? 1 : 0,
			'history_days'       => self::clean_days( $s['history_days'] ?? 7 ),
			'reply_language'     => Brightfix_Lang::clean( $s['reply_language'] ?? 'user' ),
		);
		if ( '' === $out['model'] ) {
			$out['model'] = $d['model'];
		}
		return $out;
	}

	public static function clean_auth_header( string $v ): string {
		return in_array( $v, array( 'authorization', 'x-api-key', 'custom' ), true ) ? $v : 'authorization';
	}

	const EFFORTS = array( 'default', 'low', 'medium', 'high', 'xhigh', 'max' );

	public static function clean_effort( string $v ): string {
		return in_array( $v, self::EFFORTS, true ) ? $v : 'medium';
	}

	private static function model_from_form( array $f ): ?string {
		$m = (string) ( $f['model'] ?? '' );
		if ( '__custom__' === $m ) {
			$m = (string) ( $f['model_custom'] ?? '' );
		}
		$m = sanitize_text_field( trim( $m ) );
		return '' !== $m ? $m : null;
	}

	public static function clean_workspace_id( string $v ): string {
		return substr( (string) preg_replace( '/[^A-Za-z0-9_\-]/', '', trim( $v ) ), 0, 100 );
	}

	/** Workspace to act in (for keys not scoped to a single workspace). Constant wins. */
	public static function workspace_id(): string {
		if ( defined( 'BRIGHTFIX_WORKSPACE_ID' ) && BRIGHTFIX_WORKSPACE_ID ) {
			return self::clean_workspace_id( (string) BRIGHTFIX_WORKSPACE_ID );
		}
		return (string) self::get( 'workspace_id' );
	}

	public static function clean_header_name( string $v ): string {
		return substr( (string) preg_replace( '/[^A-Za-z0-9-]/', '', $v ), 0, 64 );
	}

	/** Safe-to-display hint of a secret, e.g. "sk-ant-…a1B2". */
	public static function hint( string $secret ): string {
		if ( '' === $secret ) {
			return '';
		}
		$len = strlen( $secret );
		if ( $len <= 8 ) {
			return str_repeat( '•', 4 );
		}
		$prefix = str_starts_with( $secret, 'sk-ant-' ) ? 'sk-ant-' : '';
		return $prefix . '…' . substr( $secret, -4 );
	}

	/**
	 * Connection values from the (unsaved) settings form, for Test connection.
	 * Blank secret fields fall back to the saved secrets, like Save does.
	 */
	public static function connection_from_form( array $f ): array {
		$mode     = ( isset( $f['auth_mode'] ) && 'proxy' === $f['auth_mode'] ) ? 'proxy' : 'api_key';
		$key      = trim( (string) ( $f['api_key'] ?? '' ) );
		$token    = trim( (string) ( $f['proxy_token'] ?? '' ) );
		$gkey     = trim( (string) ( $f['gemini_api_key'] ?? '' ) );
		$gmodel   = (string) ( $f['gemini_model'] ?? '' );
		if ( '__custom__' === $gmodel ) {
			$gmodel = (string) ( $f['gemini_model_custom'] ?? '' );
		}
		$gmodel   = sanitize_text_field( trim( $gmodel ) );
		$override = array(
			'provider'      => isset( $f['provider'] ) ? ( 'gemini' === $f['provider'] ? 'gemini' : 'anthropic' ) : null,
			'gemini_key'    => ( defined( 'BRIGHTFIX_GEMINI_API_KEY' ) && BRIGHTFIX_GEMINI_API_KEY ) ? null : ( '' !== $gkey ? $gkey : ( ! empty( $f['clear_gemini_key'] ) ? '' : null ) ),
			'gemini_model'  => '' !== $gmodel ? $gmodel : null,
			'mode'          => $mode,
			'api_key'       => '' !== $key ? $key : ( ! empty( $f['clear_api_key'] ) ? '' : null ),
			'proxy_token'   => '' !== $token ? $token : ( ! empty( $f['clear_proxy_token'] ) ? '' : null ),
			'workspace_id'  => ( isset( $f['workspace_id'] ) && ! ( defined( 'BRIGHTFIX_WORKSPACE_ID' ) && BRIGHTFIX_WORKSPACE_ID ) ) ? self::clean_workspace_id( (string) $f['workspace_id'] ) : null,
			'auth_header'   => isset( $f['proxy_auth_header'] ) ? self::clean_auth_header( (string) $f['proxy_auth_header'] ) : null,
			'custom_header' => isset( $f['proxy_custom_header'] ) ? self::clean_header_name( (string) $f['proxy_custom_header'] ) : null,
			'model'         => self::model_from_form( $f ),
			'effort'        => isset( $f['effort'] ) ? self::clean_effort( (string) $f['effort'] ) : null,
			'timeout'       => isset( $f['request_timeout'] ) ? max( 15, min( 300, absint( $f['request_timeout'] ) ) ) : null,
		);
		if ( ! ( defined( 'BRIGHTFIX_PROXY_URL' ) && BRIGHTFIX_PROXY_URL ) && isset( $f['proxy_url'] ) ) {
			$override['proxy_url'] = esc_url_raw( trim( (string) $f['proxy_url'] ), array( 'http', 'https' ) );
		}
		if ( array_key_exists( 'proxy_allow_private', $f ) ) {
			$override['allow_private'] = ! empty( $f['proxy_allow_private'] ) || ( defined( 'BRIGHTFIX_PROXY_URL' ) && BRIGHTFIX_PROXY_URL );
		}
		if ( defined( 'BRIGHTFIX_API_KEY' ) && BRIGHTFIX_API_KEY ) {
			$override['api_key'] = null; // Constant always wins.
		}
		return Brightfix_API::connection( $override );
	}

	/* ------------------- at-rest obfuscation of secrets -------------------
	 * The key derives from this site's salts, which live on the same server, so this
	 * protects against DB-only leaks (backups, SQL dumps), not a full server compromise.
	 * Prefer the wp-config.php constants.
	 */

	private static function key(): string {
		// '|csa' is kept from the plugin's first name (AI Site Assistant) so keys saved under any earlier name still decrypt.
		return hash( 'sha256', wp_salt( 'auth' ) . '|' . wp_salt( 'secure_auth' ) . '|csa', true );
	}

	public static function encrypt( string $plain ): string {
		if ( '' === $plain ) {
			return '';
		}
		try {
			if ( function_exists( 'sodium_crypto_secretbox' ) ) {
				$nonce = random_bytes( 24 );
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- stores the encrypted API key; not code.
				return 'sbx:' . base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::key() ) );
			}
			if ( function_exists( 'openssl_encrypt' ) ) {
				$iv  = random_bytes( 12 );
				$tag = '';
				$ct  = openssl_encrypt( $plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag );
				if ( false !== $ct ) {
					// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- stores the encrypted API key; not code.
					return 'gcm:' . base64_encode( $iv . $tag . $ct );
				}
			}
		} catch ( \Throwable $e ) {
			Brightfix_Util::log( 'Brightfix: could not encrypt secret: ' . $e->getMessage() );
		}
		return '';
	}

	public static function decrypt( string $stored ): string {
		if ( '' === $stored ) {
			return '';
		}
		try {
			$prefix = substr( $stored, 0, 4 );
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- reads the encrypted API key; not code.
			$raw    = base64_decode( substr( $stored, 4 ), true );
			if ( false === $raw ) {
				return '';
			}
			if ( 'sbx:' === $prefix && function_exists( 'sodium_crypto_secretbox_open' ) && strlen( $raw ) > 24 ) {
				$pt = sodium_crypto_secretbox_open( substr( $raw, 24 ), substr( $raw, 0, 24 ), self::key() );
				return false === $pt ? '' : $pt;
			}
			if ( 'gcm:' === $prefix && function_exists( 'openssl_decrypt' ) && strlen( $raw ) > 28 ) {
				$pt = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
				return false === $pt ? '' : $pt;
			}
			if ( 'enc:' === $prefix && function_exists( 'openssl_decrypt' ) && strlen( $raw ) > 16 ) {
				// v1.0.0 format (AES-CBC keyed on the auth salt).
				$k  = hash( 'sha256', wp_salt( 'auth' ), true );
				$pt = openssl_decrypt( substr( $raw, 16 ), 'aes-256-cbc', $k, OPENSSL_RAW_DATA, substr( $raw, 0, 16 ) );
				return false === $pt ? '' : $pt;
			}
		} catch ( \Throwable $e ) {
			return '';
		}
		return '';
	}
}
