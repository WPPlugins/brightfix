<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Explicit agreement before anything is sent to an AI provider.
 *
 * - The admin ticks every box for the selected provider plus the plugin's own
 *   Terms of Use (Settings → Agreement).
 * - Each acceptance is recorded server-side in the brightfix_consent option: who, their
 *   e-mail, when, which version, plugin version, language, and a SHA-256
 *   fingerprint of the exact text shown. The text itself is kept too ("snapshot"),
 *   so the fingerprint can be re-checked later (verify()).
 * - A browser can't fake it: unticked boxes or a doctored form are refused on save,
 *   and every outbound AI request checks the stored record (Brightfix_API / Brightfix_Gemini
 *   http choke points), not the form.
 * - Changing VERSION (provider wording) or TERMS_VERSION (legal/terms.html) asks
 *   everyone again.
 */
final class Brightfix_Consent {

	const OPT           = 'brightfix_consent';
	const VERSION       = '2026-12-06'; // Comments added to what may be sent. 2026-11-28.2: "adult (18+)" wording. 2026-11-28: new plugin name (Brightfix). .2 of 2026-11-06: OkayAgent.
	const TERMS_VERSION = '2026-11-30'; // Placeholders filled: provider Brightfix, Egypt, Egyptian law. 2026-11-28.5: contact e-mail. .4: new name Brightfix. .3: liability cap USD 50. .2: "Who may use" moved to §8.
	const ITEMS         = array( 'terms', 'data', 'adult' );
	const PROVIDERS     = array( 'anthropic', 'gemini' );
	const PLUGIN        = 'plugin';
	const TERMS_FIELD   = 'agree_plugin_terms';
	const MAX_LOG       = 50;

	/* ------------------------------------------------------------ texts */

	/** Provider terms and policies the admin agrees to. */
	public static function links( string $p ): array {
		if ( 'gemini' === $p ) {
			return array(
				'terms'   => array( 'Google APIs Terms of Service', 'https://developers.google.com/terms' ),
				'extra'   => array( 'Gemini API Additional Terms of Service', 'https://ai.google.dev/gemini-api/terms' ),
				'policy'  => array( 'Generative AI Prohibited Use Policy', 'https://policies.google.com/terms/generative-ai/use-policy' ),
				'privacy' => array( 'Google Privacy Policy', 'https://policies.google.com/privacy' ),
			);
		}
		return array(
			'terms'   => array( 'Anthropic Commercial Terms of Service', 'https://www.anthropic.com/legal/commercial-terms' ),
			'policy'  => array( 'Anthropic Usage Policy', 'https://www.anthropic.com/legal/aup' ),
			'privacy' => array( 'Anthropic Privacy Policy', 'https://www.anthropic.com/legal/privacy' ),
		);
	}

	public static function provider_name( string $p ): string {
		return 'gemini' === $p ? 'Google (Gemini)' : 'Anthropic (Claude)';
	}

	/** The checkbox texts (plain text; links are rendered next to them). */
	public static function texts( string $p ): array {
		$who = self::provider_name( $p );
		return array(
			/* translators: %s: Anthropic (Claude) or Google (Gemini) */
			'terms' => sprintf( __( 'I have read and accept the terms and policies of %s listed above. I use my own account and API key with them.', 'brightfix' ), $who ),
			'data'  => 'gemini' === $p
				? __( 'I understand that my messages and the site content the assistant reads (pages, comments, settings, log excerpts) are sent to Google. On Google\'s free tier Google may use it to improve its products and human reviewers may read it, so I won\'t send personal or confidential data there. If I or other admins are in the EU/EEA, Switzerland or the UK, I use a paid (billing-enabled) Gemini API project.', 'brightfix' )
				: __( 'I understand that my messages and the site content the assistant reads (pages, comments, settings, log excerpts) are sent to Anthropic, or to the proxy I configure, to produce answers.', 'brightfix' ),
			'adult' => __( 'I\'m an adult (18+) and use Brightfix for a business, freelance, agency or organisation website, and I\'m allowed to accept these terms for the site owner. AI answers can be wrong or out of date: I check facts and review every proposed change before approving it, and I\'m responsible for what I apply.', 'brightfix' ),
		);
	}

	/**
	 * One-line summaries shown next to "Accept all" (the full statements above stay on the page,
	 * in the expandable section, and are what each acceptance record stores).
	 */
	public static function summary( string $p ): array {
		$who = self::provider_name( $p );
		return array(
			/* translators: %s: Anthropic (Claude) or Google (Gemini) */
			'terms' => sprintf( __( 'The terms and policies of %s, used with your own account and API key:', 'brightfix' ), $who ),
			'data'  => 'gemini' === $p
				? __( 'What is sent to Google, and Google\'s free-tier and EU/EEA/UK/Swiss rules', 'brightfix' )
				: __( 'What is sent to Anthropic (or your proxy) to produce answers', 'brightfix' ),
			'adult' => __( 'You\'re an adult (18+) using it for a business, freelance, agency or organisation website, and you review every change before approving it', 'brightfix' ),
		);
	}

	public static function terms_text(): string {
		return __( 'I have read and accept the Brightfix Terms of Use, for myself and for the owner of this website.', 'brightfix' );
	}

	public static function terms_url(): string {
		return admin_url( 'admin.php?page=brightfix-terms' );
	}

	/** The plugin's Terms of Use (bundled, so the exact text is part of each release). */
	public static function terms_html(): string {
		$f = BRIGHTFIX_PATH . 'legal/terms.html';
		return is_readable( $f ) ? (string) file_get_contents( $f ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	public static function terms_hash(): string {
		return hash( 'sha256', self::terms_html() );
	}

	/* ------------------------------------------------------ fingerprints */

	/** Exactly what the admin was shown for this agreement (stored with the record). */
	public static function snapshot( string $k ): array {
		if ( self::PLUGIN === $k ) {
			return array(
				'agreement'    => 'brightfix/terms-of-use',
				'version'      => self::TERMS_VERSION,
				'checkbox'     => self::terms_text(),
				'terms_sha256' => self::terms_hash(),
			);
		}
		return array(
			'agreement' => 'brightfix/provider/' . $k,
			'version'   => self::VERSION,
			'links'     => self::links( $k ),
			'checkboxes' => self::texts( $k ),
		);
	}

	public static function fingerprint_of( array $snapshot ): string {
		return hash( 'sha256', (string) wp_json_encode( $snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}

	/** Does the stored fingerprint still match the stored text (nothing edited in the database)? */
	public static function verify( string $k ): bool {
		$r = self::store()[ $k ] ?? null;
		return is_array( $r ) && isset( $r['snapshot'], $r['fingerprint'] ) && hash_equals( (string) $r['fingerprint'], self::fingerprint_of( (array) $r['snapshot'] ) );
	}

	/* ------------------------------------------------------------ storage */

	private static function store(): array {
		$o = get_option( self::OPT, array() );
		return is_array( $o ) ? $o : array();
	}

	private static function valid_key( string $k ): bool {
		return self::PLUGIN === $k || in_array( $k, self::PROVIDERS, true );
	}

	private static function current_version( string $k ): string {
		return self::PLUGIN === $k ? self::TERMS_VERSION : self::VERSION;
	}

	/** Current, valid record for a provider or for the plugin's terms, or null. */
	public static function get( string $k ): ?array {
		$r = self::store()[ $k ] ?? null;
		if ( ! is_array( $r ) || ( $r['version'] ?? '' ) !== self::current_version( $k ) ) {
			return null;
		}
		return $r;
	}

	/** May the assistant contact this provider? (Its agreement AND the plugin's terms.) */
	public static function has( string $p ): bool {
		if ( self::PLUGIN === $p ) {
			return null !== self::get( self::PLUGIN );
		}
		return null !== self::get( $p ) && null !== self::get( self::PLUGIN );
	}

	/** An older acceptance exists, but the text changed since. */
	public static function outdated( string $k ): bool {
		$r = self::store()[ $k ] ?? null;
		return is_array( $r ) && ( $r['version'] ?? '' ) !== self::current_version( $k );
	}

	/** Form field name of one checkbox (inside brightfix_settings[...]). */
	public static function field( string $p, string $item ): string {
		return 'agree_' . $p . '_' . $item;
	}

	/** Every box ticked for this provider in a submitted form? */
	public static function ticked( array $in, string $p ): bool {
		foreach ( self::ITEMS as $item ) {
			if ( empty( $in[ self::field( $p, $item ) ] ) ) {
				return false;
			}
		}
		return true;
	}

	public static function terms_ticked( array $in ): bool {
		return ! empty( $in[ self::TERMS_FIELD ] );
	}

	/**
	 * Records what a submitted form agrees to. Both the provider boxes and the
	 * Terms of Use box are needed (the Terms box may be missing only if the Terms
	 * were accepted before). Returns whether the provider may now be contacted.
	 */
	public static function accept( array $in, string $p, string $via ): bool {
		if ( ! in_array( $p, self::PROVIDERS, true ) || ! self::ticked( $in, $p ) ) {
			return self::has( $p );
		}
		if ( ! self::terms_ticked( $in ) && null === self::get( self::PLUGIN ) ) {
			return false;
		}
		if ( self::terms_ticked( $in ) ) {
			self::record( self::PLUGIN, $via );
		}
		self::record( $p, $via );
		return self::has( $p );
	}

	/** Records an acceptance (only an admin who may use the plugin, never a logged-out request). */
	public static function record( string $k, string $via = 'settings' ): bool {
		if ( ! self::valid_key( $k ) || ! Brightfix_Util::can() ) {
			return false;
		}
		if ( null !== self::get( $k ) ) {
			return true; // Keep the original date.
		}
		$u    = wp_get_current_user();
		$snap = self::snapshot( $k );
		$all  = self::store();
		$all[ $k ] = array(
			'version'        => self::current_version( $k ),
			'user_id'        => (int) $u->ID,
			'user'           => (string) $u->user_login,
			'email'          => (string) $u->user_email,
			'time'           => time(),
			'via'            => sanitize_key( $via ),
			'site'           => home_url( '/' ),
			'plugin_version' => defined( 'BRIGHTFIX_VERSION' ) ? BRIGHTFIX_VERSION : '',
			'locale'         => function_exists( 'get_user_locale' ) ? get_user_locale() : get_locale(),
			'items'          => self::PLUGIN === $k ? array( 'terms_of_use' ) : self::ITEMS,
			'fingerprint'    => self::fingerprint_of( $snap ),
			'snapshot'       => $snap,
		);
		$all['log'] = self::log_add( $all['log'] ?? array(), 'agree', $k, $via, $all[ $k ]['fingerprint'] );
		update_option( self::OPT, $all, false );
		return true;
	}

	public static function withdraw( string $k ): bool {
		if ( ! self::valid_key( $k ) ) {
			return false;
		}
		$all = self::store();
		unset( $all[ $k ] );
		$all['log'] = self::log_add( $all['log'] ?? array(), 'withdraw', $k, 'settings', '' );
		update_option( self::OPT, $all, false );
		return null === self::get( $k );
	}

	private static function log_add( $log, string $action, string $k, string $via, string $fp ): array {
		$log   = is_array( $log ) ? $log : array();
		$log[] = array(
			'a'  => $action,
			'p'  => $k,
			'v'  => self::current_version( $k ),
			'u'  => get_current_user_id(),
			't'  => time(),
			'w'  => sanitize_key( $via ),
			'fp' => $fp,
		);
		return array_slice( $log, -self::MAX_LOG );
	}

	/* ------------------------------------------------------------ messages */

	/** The error every AI request returns while there is no valid acceptance. */
	public static function error( string $p ): WP_Error {
		if ( null === self::get( self::PLUGIN ) && null !== self::get( $p ) ) {
			$msg = self::outdated( self::PLUGIN )
				? __( 'The Brightfix Terms of Use were updated. Please review and accept them again in Brightfix → Settings → Agreement. Nothing was sent.', 'brightfix' )
				: __( 'Nothing was sent. Accept the Brightfix Terms of Use in Brightfix → Settings → Agreement first.', 'brightfix' );
		} elseif ( self::outdated( $p ) ) {
			/* translators: %s: Anthropic (Claude) or Google (Gemini) */
			$msg = sprintf( __( 'The agreement for %s was updated. Please review and accept it again in Brightfix → Settings → Agreement. Nothing was sent.', 'brightfix' ), self::provider_name( $p ) );
		} else {
			/* translators: %s: Anthropic (Claude) or Google (Gemini) */
			$msg = sprintf( __( 'Nothing was sent. Before the assistant can contact %s, accept the agreement and the Terms of Use in Brightfix → Settings → Agreement.', 'brightfix' ), self::provider_name( $p ) );
		}
		return new WP_Error( 'brightfix_consent', $msg, array( 'status' => 403 ) );
	}

	/** Plain-text receipt of one provider agreement plus the Terms of Use. */
	public static function receipt( string $p ): string {
		$fmt  = 'Y-m-d H:i:s';
		$line = str_repeat( '-', 60 );
		$out  = array(
			/* translators: %s: site name */
			sprintf( __( 'Brightfix: record of your acceptance on %s', 'brightfix' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
			$line,
		);
		foreach ( array( self::PLUGIN, $p ) as $k ) {
			$r = self::get( $k );
			if ( ! $r ) {
				continue;
			}
			$out[] = self::PLUGIN === $k ? __( 'Brightfix Terms of Use', 'brightfix' ) : sprintf( /* translators: %s: provider */ __( 'Agreement for %s', 'brightfix' ), self::provider_name( $k ) );
			$out[] = sprintf( __( 'Accepted by: %1$s <%2$s> (user ID %3$d)', 'brightfix' ), $r['user'], $r['email'] ?? '', (int) $r['user_id'] );
			$out[] = sprintf( /* translators: 1: date and time in UTC, 2: date and time in the site time zone */ __( 'Date: %1$s UTC (%2$s site time)', 'brightfix' ), gmdate( $fmt, (int) $r['time'] ), wp_date( $fmt, (int) $r['time'] ) );
			$out[] = sprintf( /* translators: %s: website address */ __( 'Website: %s', 'brightfix' ), $r['site'] ?? home_url( '/' ) );
			$out[] = sprintf( /* translators: 1: agreement version, 2: plugin version, 3: language code */ __( 'Agreement version: %1$s · Plugin version: %2$s · Language: %3$s', 'brightfix' ), $r['version'], $r['plugin_version'] ?? '', $r['locale'] ?? '' );
			$out[] = sprintf( /* translators: %s: SHA-256 fingerprint */ __( 'Fingerprint (SHA-256 of the exact text shown): %s', 'brightfix' ), $r['fingerprint'] ?? '' );
			$snap  = (array) ( $r['snapshot'] ?? array() );
			if ( self::PLUGIN === $k ) {
				$out[] = __( 'You ticked:', 'brightfix' ) . ' "' . ( $snap['checkbox'] ?? '' ) . '"';
				$out[] = sprintf( /* translators: 1: SHA-256 fingerprint, 2: URL of the Terms of Use */ __( 'Terms of Use text (SHA-256 %1$s): %2$s', 'brightfix' ), $snap['terms_sha256'] ?? '', self::terms_url() );
			} else {
				$out[] = __( 'Terms and policies shown:', 'brightfix' );
				foreach ( (array) ( $snap['links'] ?? array() ) as $l ) {
					$out[] = '  - ' . $l[0] . ': ' . $l[1];
				}
				$out[] = __( 'You ticked:', 'brightfix' );
				foreach ( (array) ( $snap['checkboxes'] ?? array() ) as $t ) {
					$out[] = '  [x] ' . $t;
				}
			}
			$out[] = $line;
		}
		$out[] = __( 'Keep this e-mail. It is your copy of what was accepted. The same record, with the full text, is stored on the website (option brightfix_consent) and its fingerprint can be re-checked there.', 'brightfix' );
		$out[] = __( 'To withdraw, use "Withdraw agreement" in Brightfix → Settings.', 'brightfix' );
		return implode( "\n", $out );
	}

	/** E-mails the receipt to the logged-in admin's own address. */
	public static function email( string $p ) {
		if ( ! in_array( $p, self::PROVIDERS, true ) || ! self::has( $p ) ) {
			return new WP_Error( 'brightfix_consent', __( 'There is no accepted agreement to send yet.', 'brightfix' ), array( 'status' => 400 ) );
		}
		$to = (string) wp_get_current_user()->user_email;
		if ( ! is_email( $to ) ) {
			return new WP_Error( 'brightfix_email', __( 'Your user profile has no valid e-mail address.', 'brightfix' ), array( 'status' => 400 ) );
		}
		/* translators: 1: site name, 2: provider */
		$subject = sprintf( __( '[%1$s] Your Brightfix agreement (%2$s)', 'brightfix' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), self::provider_name( $p ) );
		$sent    = wp_mail( $to, $subject, self::receipt( $p ) );
		if ( ! $sent ) {
			return new WP_Error( 'brightfix_email', __( 'WordPress could not send the e-mail. Check that this site can send mail (for example with an SMTP plugin).', 'brightfix' ), array( 'status' => 500 ) );
		}
		$all        = self::store();
		$all['log'] = self::log_add( $all['log'] ?? array(), 'emailed', $p, 'settings', (string) ( self::get( $p )['fingerprint'] ?? '' ) );
		update_option( self::OPT, $all, false );
		return $to;
	}

	/** Summary for the screens. */
	public static function view(): array {
		$out = array();
		foreach ( array_merge( self::PROVIDERS, array( self::PLUGIN ) ) as $k ) {
			$r         = self::get( $k );
			$out[ $k ] = array(
				'agreed'      => null !== $r,
				'outdated'    => self::outdated( $k ),
				'time'        => $r ? (int) $r['time'] : 0,
				'user'        => $r ? (string) $r['user'] : '',
				'fingerprint' => $r ? (string) ( $r['fingerprint'] ?? '' ) : '',
				'verified'    => $r ? self::verify( $k ) : false,
			);
		}
		return $out;
	}
}
