<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Two different languages, kept apart:
 * - the ADMIN's language: what the agent talks in (replies, buttons, suggestions);
 * - the CONTENT's language: what each page is written in (titles, meta, alt text).
 * Also: which multilingual plugin is active, and a guard against overwriting a field
 * that holds several languages at once (e.g. "[:en]Hello[:fr]Bonjour[:]").
 */
final class Brightfix_Lang {

	/** Setting values: 'user' = each admin's own WordPress language (default), 'site' = the site language, or a code below. */
	const USER = 'user';
	const SITE = 'site';

	/** Languages offered in "Talk to me in" (code => English name). */
	const NAMES = array(
		'ar'    => 'Arabic',
		'bn'    => 'Bengali',
		'cs'    => 'Czech',
		'da'    => 'Danish',
		'de'    => 'German',
		'el'    => 'Greek',
		'en'    => 'English',
		'es'    => 'Spanish',
		'fa'    => 'Persian',
		'fi'    => 'Finnish',
		'fr'    => 'French',
		'he'    => 'Hebrew',
		'hi'    => 'Hindi',
		'hu'    => 'Hungarian',
		'id'    => 'Indonesian',
		'it'    => 'Italian',
		'ja'    => 'Japanese',
		'ko'    => 'Korean',
		'ms'    => 'Malay',
		'nb'    => 'Norwegian',
		'nl'    => 'Dutch',
		'pl'    => 'Polish',
		'pt'    => 'Portuguese',
		'ro'    => 'Romanian',
		'ru'    => 'Russian',
		'sv'    => 'Swedish',
		'th'    => 'Thai',
		'tr'    => 'Turkish',
		'uk'    => 'Ukrainian',
		'ur'    => 'Urdu',
		'vi'    => 'Vietnamese',
		'zh'    => 'Chinese',
	);

	/** A clean setting value. */
	public static function clean( $v ): string {
		$v = (string) $v;
		if ( self::SITE === $v || isset( self::NAMES[ $v ] ) ) {
			return $v;
		}
		return self::USER;
	}

	/** Locale (or language code) the agent talks to the current admin in. */
	public static function reply_locale(): string {
		$set = self::clean( Brightfix_Settings::get( 'reply_language' ) );
		if ( self::SITE === $set ) {
			return (string) get_locale();
		}
		if ( self::USER === $set ) {
			return function_exists( 'get_user_locale' ) ? (string) get_user_locale() : (string) get_locale();
		}
		return $set;
	}

	/** "English" for en_US, "Italian" for it_IT, the code itself when unknown. */
	public static function name( string $locale ): string {
		$code = strtolower( (string) preg_replace( '/[_-].*$/', '', $locale ) );
		if ( isset( self::NAMES[ $code ] ) ) {
			return self::NAMES[ $code ];
		}
		if ( class_exists( 'Locale' ) ) {
			$n = (string) Locale::getDisplayLanguage( $locale, 'en' );
			if ( '' !== $n && strtolower( $n ) !== strtolower( $locale ) ) {
				return $n;
			}
		}
		return '' !== $locale ? $locale : 'English';
	}

	/** Short code shown on proposal cards ("IT", "FR"). */
	public static function tag( string $lang ): string {
		$code = strtolower( (string) preg_replace( '/[_-].*$/', '', trim( $lang ) ) );
		return preg_match( '/^[a-z]{2,3}$/', $code ) ? strtoupper( $code ) : '';
	}

	/** True when both are the same language (en_US = en_GB = en). */
	public static function same( string $a, string $b ): bool {
		$x = self::tag( $a );
		return '' !== $x && self::tag( $b ) === $x;
	}

	/**
	 * Active multilingual plugin, by how it stores translations:
	 * 'posts'    = one post per language (WPML, Polylang),
	 * 'inline'   = all languages in one field (WP Multilang, qTranslate-XT),
	 * 'external' = translations kept outside the post (TranslatePress, Weglot).
	 *
	 * @return array{name:string,model:string}|null
	 */
	public static function multilingual(): ?array {
		/**
		 * Lets a multilingual plugin Brightfix doesn't know declare itself.
		 *
		 * @param array{name:string,model:string}|null $found Detected plugin, or null.
		 */
		$found = apply_filters( 'brightfix_multilingual', self::detect() );
		if ( ! is_array( $found ) || empty( $found['name'] ) || ! in_array( $found['model'] ?? '', array( 'posts', 'inline', 'external' ), true ) ) {
			return null;
		}
		return array( 'name' => (string) $found['name'], 'model' => (string) $found['model'] );
	}

	private static function detect(): ?array {
		if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
			return array( 'name' => 'WPML', 'model' => 'posts' );
		}
		if ( function_exists( 'pll_languages_list' ) || defined( 'POLYLANG_VERSION' ) ) {
			return array( 'name' => 'Polylang', 'model' => 'posts' );
		}
		if ( function_exists( 'wpm_get_languages' ) || defined( 'WPM_PLUGIN_FILE' ) ) {
			return array( 'name' => 'WP Multilang', 'model' => 'inline' );
		}
		if ( function_exists( 'qtranxf_getLanguage' ) || defined( 'QTRANSLATE_FILE' ) ) {
			return array( 'name' => 'qTranslate-XT', 'model' => 'inline' );
		}
		if ( class_exists( 'TRP_Translate_Press' ) ) {
			return array( 'name' => 'TranslatePress', 'model' => 'external' );
		}
		if ( defined( 'WEGLOT_VERSION' ) || function_exists( 'weglot_get_current_language' ) ) {
			return array( 'name' => 'Weglot', 'model' => 'external' );
		}
		return null;
	}

	/**
	 * Does this value hold several languages in one field?
	 * Recognises [:en]…[:fr]…[:] (WP Multilang, qTranslate), {:en}…{:} and <!--:en-->…<!--:-->.
	 */
	public static function is_multi( $value ): bool {
		if ( is_array( $value ) || is_object( $value ) ) {
			foreach ( (array) $value as $v ) {
				if ( self::is_multi( $v ) ) {
					return true;
				}
			}
			return false;
		}
		$s = (string) $value;
		if ( '' === $s || ( false === strpos( $s, '[:' ) && false === strpos( $s, '{:' ) && false === strpos( $s, '<!--:' ) ) ) {
			return false;
		}
		return (bool) preg_match( '/\[:[a-z]{2,3}(?:[_-][a-z0-9]{2,4})?\]|\{:[a-z]{2,3}(?:[_-][a-z0-9]{2,4})?\}|<!--:[a-z]{2,3}(?:[_-][a-z0-9]{2,4})?-->/i', $s );
	}

	/** Message used when a change is refused because the field holds several languages. */
	public static function multi_refusal(): string {
		$ml = self::multilingual();
		return $ml
			/* translators: %s: multilingual plugin name such as WP Multilang */
			? sprintf( __( 'Nothing was changed: this field holds several languages at once (%s). Brightfix doesn\'t change such fields yet, so no translation is lost. Edit it in that plugin\'s editor instead.', 'brightfix' ), $ml['name'] )
			: __( 'Nothing was changed: this field holds several languages at once. Brightfix doesn\'t change such fields yet, so no translation is lost. Edit it in your multilingual plugin\'s editor instead.', 'brightfix' );
	}

	/** Lines for the AI's instructions: who speaks which language. */
	public static function prompt_block(): string {
		$reply = self::reply_locale();
		$rname = self::name( $reply );
		$site  = (string) get_locale();
		$ml    = self::multilingual();
		$lines = array();
		$lines[] = 'LANGUAGES (important):';
		$lines[] = sprintf( '- Talk to the admin in %1$s (%2$s): every reply, explanation, question, suggest_next_actions label and prompt, note_suggestion text, and the label and reason of every proposal. Do this even when the site content, the page text or tool results are in another language. If the admin writes to you in a different language, answer in that language instead.', $rname, $reply );
		$lines[] = sprintf( '- Site content is written for visitors, not for the admin: titles, meta descriptions, alt text and post text you propose must be in the language of the page they belong to (site language: %1$s, %2$s), never translated into the admin\'s language unless that page is in it.', self::name( $site ), $site );
		$lines[] = sprintf( '- On every propose_* call that writes text, set "lang" to the language code of that text (e.g. "it", "fr"). When that language is not %1$s, also set "meaning" to a faithful %1$s translation of the new text, so the admin understands what they approve.', $rname );
		if ( $ml ) {
			if ( 'posts' === $ml['model'] ) {
				$lines[] = sprintf( '- This site uses %s: each language has its own posts. Check a post\'s language before writing for it, and write each post in its own language.', $ml['name'] );
			} elseif ( 'inline' === $ml['model'] ) {
				$lines[] = sprintf( '- This site uses %s, which keeps all languages inside the same field (like "[:en]…[:fr]…[:]"). Brightfix refuses to change such fields for now, so do not propose changes to fields that contain these markers; explain the fix instead.', $ml['name'] );
			} else {
				$lines[] = sprintf( '- This site uses %s, which keeps translations outside the posts. You can only change the original language; say that translations are edited in %s.', $ml['name'], $ml['name'] );
			}
		}
		return implode( "\n", $lines );
	}

	/** One line for Settings: what Brightfix sees about the site's languages. */
	public static function site_summary(): string {
		$site = (string) get_locale();
		$ml   = self::multilingual();
		/* translators: 1: language name, 2: locale code */
		$out = sprintf( __( 'Site content: %1$s (%2$s).', 'brightfix' ), self::name( $site ), $site );
		$out .= ' ' . ( $ml
			/* translators: %s: plugin name such as WPML */
			? sprintf( __( 'Multilingual plugin: %s.', 'brightfix' ), $ml['name'] )
			: __( 'Multilingual plugin: none detected.', 'brightfix' ) );
		return $out;
	}
}
