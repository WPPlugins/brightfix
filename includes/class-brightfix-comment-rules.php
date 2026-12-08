<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- "same email, many names" needs one GROUP BY over the comments table (no WordPress API for it); live data, read once per request.

/**
 * Comment clean-up at scale, and saved comment rules (2.7.0).
 *
 * - A clean-up is a proposal (type "comment_cleanup"): the AI writes a rule from a sample, the
 *   server finds every matching PENDING comment (no AI), the admin approves, and it runs in
 *   batches. Each changed comment remembers the clean-up and its previous status, so Undo puts
 *   back exactly those (ones changed by hand since are left alone).
 * - The admin may keep the rule: new comments that match are held for moderation or marked as
 *   spam when they arrive. Rules run on the server only, never call the AI, never delete.
 * - Approved comments are only checked when the admin asks for it (Rules tab).
 */
final class Brightfix_Comment_Rules {

	const OPT          = 'brightfix_comment_rules';
	const META_CLEANUP = '_brightfix_cleanup';      // Proposal ID of the clean-up that changed it.
	const META_PREV    = '_brightfix_cleanup_prev'; // Its status before.
	const META_RULE    = '_brightfix_rule';         // Rule that caught it on arrival.
	const META_RPREV   = '_brightfix_rule_prev';    // What WordPress would have done: 1 approved, 0 pending.
	const BATCH        = 150;
	const SCAN_PAGE    = 500;
	const MAX_RULES    = 20;

	/** Common words per language (distinctive ones; short or shared words left out). */
	const WORDS = array(
		'en' => array( 'the', 'and', 'you', 'that', 'this', 'with', 'for', 'have', 'are', 'was', 'your', 'not', 'but', 'what', 'all', 'they', 'from', 'would', 'there', 'their', 'very', 'great', 'thanks', 'thank', 'just', 'like', 'will', 'can', 'about', 'more' ),
		'it' => array( 'il', 'che', 'della', 'per', 'sono', 'una', 'con', 'non', 'gli', 'anche', 'molto', 'grazie', 'questo', 'come', 'mi', 'ci', 'nel', 'alla', 'del', 'delle', 'ho', 'stato', 'siamo', 'tutto', 'buongiorno', 'perché', 'più', 'sempre', 'viaggio', 'bellissimo' ),
		'fr' => array( 'le', 'les', 'des', 'est', 'pour', 'pas', 'une', 'avec', 'dans', 'qui', 'sur', 'nous', 'vous', 'très', 'merci', 'mais', 'tout', 'cette', 'été', 'je', 'au', 'aux', 'ce', 'bonjour', 'avons', 'était', 'plus', 'aussi', 'votre', 'notre' ),
		'de' => array( 'der', 'die', 'und', 'das', 'ist', 'nicht', 'mit', 'ich', 'sie', 'wir', 'auf', 'ein', 'eine', 'auch', 'sehr', 'danke', 'für', 'war', 'aber', 'wie', 'uns', 'dem', 'den', 'zu', 'haben', 'hat', 'noch', 'schön', 'vielen', 'dass' ),
		'es' => array( 'el', 'los', 'las', 'que', 'por', 'una', 'con', 'para', 'muy', 'gracias', 'pero', 'como', 'del', 'nos', 'fue', 'todo', 'está', 'hola', 'también', 'nuestro', 'excelente', 'mucho', 'y', 'es', 'lo', 'su', 'al', 'hemos', 'viaje', 'muchas' ),
		'pt' => array( 'não', 'uma', 'com', 'para', 'muito', 'obrigado', 'obrigada', 'mas', 'como', 'você', 'foi', 'tudo', 'está', 'também', 'nosso', 'são', 'os', 'as', 'do', 'da', 'dos', 'das', 'em', 'um', 'ao', 'que', 'nós', 'olá', 'viagem', 'ótimo' ),
		'nl' => array( 'het', 'een', 'en', 'van', 'ik', 'niet', 'dat', 'zijn', 'met', 'voor', 'ook', 'heel', 'bedankt', 'maar', 'wij', 'onze', 'was', 'naar', 'deze', 'hebben', 'goed', 'mooi', 'erg', 'je', 'jullie', 'wat', 'nog', 'bij', 'dank', 'reis' ),
		'pl' => array( 'nie', 'się', 'jest', 'na', 'to', 'że', 'jak', 'ale', 'dla', 'bardzo', 'dziękuję', 'był', 'była', 'tak', 'czy', 'już', 'mnie', 'jestem', 'tylko', 'przez', 'oraz', 'gdy', 'który', 'która', 'jego', 'wszystko', 'polecam', 'super', 'dobry', 'wycieczka' ),
		'ro' => array( 'și', 'este', 'nu', 'cu', 'pentru', 'foarte', 'mulțumesc', 'dar', 'care', 'sunt', 'am', 'fost', 'acest', 'această', 'noi', 'mai', 'tot', 'bine', 'frumos', 'în', 'la', 'pe', 'un', 'o', 'ce', 'să', 'vă', 'excursie', 'minunat', 'recomand' ),
		'tr' => array( 've', 'bir', 'bu', 'çok', 'için', 'ile', 'ama', 'teşekkürler', 'teşekkür', 'gibi', 'daha', 'var', 'yok', 'olarak', 'ben', 'biz', 'siz', 'güzel', 'harika', 'değil', 'mi', 'da', 'de', 'ki', 'ne', 'her', 'olan', 'tavsiye', 'ederim', 'gezi' ),
		'sv' => array( 'och', 'att', 'det', 'som', 'är', 'för', 'inte', 'med', 'jag', 'vi', 'på', 'av', 'en', 'ett', 'har', 'var', 'mycket', 'tack', 'men', 'den', 'till', 'om', 'så', 'också', 'bra', 'fin', 'resa', 'kan', 'vår', 'från' ),
		'da' => array( 'jeg', 'ikke', 'og', 'det', 'er', 'med', 'til', 'af', 'på', 'den', 'som', 'mig', 'meget', 'tak', 'hvad', 'også', 'efter', 'eller', 'havde', 'være', 'har', 'blev', 'kan', 'vil', 'deres', 'jer', 'hej', 'måneder', 'endelig', 'tur' ),
		'id' => array( 'yang', 'dan', 'di', 'ini', 'itu', 'dengan', 'untuk', 'tidak', 'saya', 'kami', 'anda', 'ada', 'dari', 'sangat', 'terima', 'kasih', 'bisa', 'juga', 'akan', 'sudah', 'atau', 'pada', 'karena', 'bagus', 'sekali', 'mereka', 'kita', 'jadi', 'lagi', 'perjalanan' ),
	);

	/** Non-Latin scripts → language code. */
	const SCRIPTS = array(
		'Cyrillic'   => 'ru',
		'Arabic'     => 'ar',
		'Hebrew'     => 'he',
		'Greek'      => 'el',
		'Thai'       => 'th',
		'Devanagari' => 'hi',
		'Hangul'     => 'ko',
		'Hiragana'   => 'ja',
		'Katakana'   => 'ja',
		'Han'        => 'zh',
	);

	/* ------------------------------ language ------------------------------ */

	/**
	 * Language of a comment ("it", "en", "ru", …), or '' when unclear (too short, mixed, unknown).
	 * Only clear cases count, so a rule never catches a short "Grazie!" by mistake.
	 */
	public static function detect( string $text ): string {
		$t = wp_strip_all_tags( html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ) );
		$t = (string) preg_replace( '#\b(?:https?://|www\.)\S+#iu', ' ', $t );
		$t = (string) preg_replace( '/[0-9_@#]+/u', ' ', $t );
		$letters = (int) preg_match_all( '/\p{L}/u', $t );
		if ( $letters < 12 ) {
			return '';
		}
		$best = '';
		$most = 0;
		foreach ( self::SCRIPTS as $script => $code ) {
			$n = (int) preg_match_all( '/\p{' . $script . '}/u', $t );
			if ( $n > $most ) {
				$most = $n;
				$best = $code;
			}
		}
		if ( $most > 0.4 * $letters ) {
			if ( 'zh' === $best && preg_match( '/[\p{Hiragana}\p{Katakana}]/u', $t ) ) {
				return 'ja';
			}
			return $best;
		}
		$words = preg_split( '/[^\p{L}\']+/u', mb_strtolower( $t, 'UTF-8' ), -1, PREG_SPLIT_NO_EMPTY );
		if ( count( (array) $words ) < 4 ) {
			return '';
		}
		$score = array();
		foreach ( self::WORDS as $code => $list ) {
			$set            = array_flip( $list );
			$score[ $code ] = 0;
			foreach ( (array) $words as $w ) {
				if ( isset( $set[ $w ] ) ) {
					++$score[ $code ];
				}
			}
		}
		arsort( $score );
		$codes = array_keys( $score );
		$top   = $score[ $codes[0] ];
		$next  = $score[ $codes[1] ] ?? 0;
		// Needs at least 2 hits and a clear lead over the next language.
		if ( $top < 2 || $top < $next * 1.5 || $top === $next ) {
			return '';
		}
		return $codes[0];
	}

	/* ------------------------------ matching ------------------------------ */

	/** A clean rule definition (criteria + what to do). */
	public static function clean_criteria( array $c ): array {
		$langs = array();
		foreach ( (array) ( $c['keep_languages'] ?? array() ) as $l ) {
			$code = strtolower( Brightfix_Lang::tag( (string) $l ) );
			if ( '' !== $code ) {
				$langs[] = $code;
			}
		}
		$words = array();
		foreach ( (array) ( $c['words'] ?? array() ) as $w ) {
			$w = trim( mb_strtolower( sanitize_text_field( (string) $w ), 'UTF-8' ) );
			if ( mb_strlen( $w ) >= 3 ) {
				$words[] = mb_substr( $w, 0, 40 );
			}
		}
		$domains = array();
		foreach ( (array) ( $c['email_domains'] ?? array() ) as $d ) {
			$d = strtolower( trim( (string) $d, " \t\n\r\0\x0B@." ) );
			if ( preg_match( '/^[a-z0-9-]+(\.[a-z0-9-]+)*\.[a-z]{2,}$/', $d ) ) {
				$domains[] = $d;
			}
		}
		return array(
			'match'          => 'all' === ( $c['match'] ?? 'any' ) ? 'all' : 'any',
			'keep_languages' => array_values( array_unique( $langs ) ),
			'min_links'      => max( 0, min( 20, (int) ( $c['min_links'] ?? 0 ) ) ),
			'words'          => array_slice( array_values( array_unique( $words ) ), 0, 50 ),
			'author_url'     => ! empty( $c['author_url'] ),
			// 2.7.6: words and links also in the author name; random letters; email domains.
			'in_author'      => ! empty( $c['in_author'] ),
			'gibberish'      => ! empty( $c['gibberish'] ),
			'pingbacks'      => ! empty( $c['pingbacks'] ),
			'email_names'    => max( 0, min( 50, (int) ( $c['email_names'] ?? 0 ) ) ), // 0 = off; else "email used with N+ different names".
			'email_domains'  => array_slice( array_values( array_unique( $domains ) ), 0, 50 ),
		);
	}

	public static function has_criteria( array $c ): bool {
		return $c['keep_languages'] || $c['min_links'] > 0 || $c['words'] || $c['author_url'] || ! empty( $c['gibberish'] ) || ! empty( $c['email_domains'] ) || ! empty( $c['pingbacks'] ) || ! empty( $c['email_names'] );
	}

	/**
	 * Does the comment look like random letters? Real comments almost never do:
	 * 1-3 "words" where one is 12+ Latin letters with 5+ consonants in a row
	 * ("ihuguhnywpuoihvjyilvrowtpfpvvf"), or the whole comment is a 5-10 character
	 * code mixing letters and digits ("145qku", "r3qb8c").
	 */
	public static function is_gibberish( string $text ): bool {
		$t = trim( wp_strip_all_tags( html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ) ) );
		if ( '' === $t ) {
			return false;
		}
		if ( preg_match( '/^[a-z0-9]{5,10}$/i', $t ) && preg_match( '/[a-z]/i', $t ) && preg_match( '/[0-9]/', $t ) ) {
			return true;
		}
		$tokens = preg_split( '/[^\p{L}\p{N}]+/u', $t, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! $tokens ) {
			return false;
		}
		// Random capitals inside words ("qIkUQVqg imOkgLO QfIUawgV CpnUGzp"): 3+ words of 5+ letters,
		// and at least 70% of them switch from lower to upper case inside the word. Normal text
		// with a few "WordPress" or "YouTube" in it stays well below that.
		$long = array_values( array_filter( $tokens, static fn( $w ) => strlen( $w ) >= 5 && preg_match( '/^[a-z]+$/i', $w ) ) );
		if ( count( $long ) >= 3 && count( $long ) >= 0.6 * count( $tokens ) ) {
			$mixed = count( array_filter( $long, static fn( $w ) => (bool) preg_match( '/[a-z][A-Z]/', $w ) ) );
			if ( $mixed >= 0.7 * count( $long ) ) {
				return true;
			}
		}
		if ( count( $tokens ) > 3 ) {
			return false;
		}
		foreach ( $tokens as $w ) {
			if ( strlen( $w ) >= 12 && preg_match( '/^[a-z]+$/i', $w ) && preg_match( '/[bcdfghjklmnpqrstvwxz]{5,}/i', $w ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Why a comment matches (empty = it doesn't).
	 *
	 * @param array $c       Clean criteria.
	 * @param array $comment comment_content, comment_author_url.
	 * @return string[] Reasons in plain words.
	 */
	public static function reasons( array $c, array $comment ): array {
		$text   = (string) ( $comment['comment_content'] ?? '' );
		$author = ! empty( $c['in_author'] ) ? (string) ( $comment['comment_author'] ?? '' ) : '';
		$hits   = array();
		$used   = 0;
		if ( $c['keep_languages'] ) {
			++$used;
			$lang = self::detect( $text );
			if ( '' !== $lang && ! in_array( $lang, $c['keep_languages'], true ) ) {
				$hits[] = Brightfix_Lang::name( $lang );
			}
		}
		if ( $c['min_links'] > 0 ) {
			++$used;
			$n = (int) preg_match_all( '#https?://|www\.#i', $text . ' ' . $author );
			if ( $n >= $c['min_links'] ) {
				$hits[] = $n . ' links';
			}
		}
		if ( $c['words'] ) {
			++$used;
			$low = mb_strtolower( wp_strip_all_tags( $text . ' ' . $author ), 'UTF-8' );
			foreach ( $c['words'] as $w ) {
				// Whole words only: "bet" must not match "between", "win" not "window".
				if ( preg_match( '/(?<![\p{L}\p{N}])' . preg_quote( $w, '/' ) . '(?![\p{L}\p{N}])/u', $low ) ) {
					$hits[] = '"' . $w . '"';
					break;
				}
			}
		}
		if ( $c['author_url'] ) {
			++$used;
			if ( '' !== trim( (string) ( $comment['comment_author_url'] ?? '' ) ) ) {
				$hits[] = 'author website';
			}
		}
		if ( ! empty( $c['gibberish'] ) ) {
			++$used;
			if ( self::is_gibberish( $text ) ) {
				$hits[] = 'random letters';
			}
		}
		if ( ! empty( $c['pingbacks'] ) ) {
			++$used;
			if ( in_array( (string) ( $comment['comment_type'] ?? '' ), array( 'pingback', 'trackback' ), true ) ) {
				$hits[] = (string) $comment['comment_type'];
			}
		}
		if ( ! empty( $c['email_names'] ) && (int) $c['email_names'] >= 2 ) {
			++$used;
			$n = self::names_for_email( (string) ( $comment['comment_author_email'] ?? '' ), (string) ( $comment['comment_author'] ?? '' ), ! empty( $comment['comment_ID'] ) );
			if ( $n >= (int) $c['email_names'] ) {
				$hits[] = sprintf( 'same email under %d names', $n );
			}
		}
		if ( ! empty( $c['email_domains'] ) ) {
			++$used;
			$mail = strtolower( (string) ( $comment['comment_author_email'] ?? '' ) );
			$dom  = (string) substr( $mail, (int) strrpos( $mail, '@' ) + 1 );
			if ( false !== strpos( $mail, '@' ) ) {
				foreach ( $c['email_domains'] as $d ) {
					if ( $dom === $d || str_ends_with( $dom, '.' . $d ) ) {
						$hits[] = 'email @' . $d;
						break;
					}
				}
			}
		}
		if ( ! $used ) {
			return array();
		}
		if ( 'all' === $c['match'] && count( $hits ) < $used ) {
			return array();
		}
		return $hits;
	}

	/** Distinct author names per email (lowercase email => count), for emails used with 2+ names. */
	private static ?array $email_names = null;

	/**
	 * How many different names this email has used (bots post as "Bluetoothjyf", "Ascentvzg",
	 * "KitchenAidhiq"… with one address). For a comment already saved, it is counted in; for a
	 * new one, its name is added if it is new. Checked on the server only.
	 */
	public static function names_for_email( string $email, string $name, bool $saved ): int {
		global $wpdb;
		$email = strtolower( trim( $email ) );
		if ( '' === $email ) {
			return 0;
		}
		if ( $saved ) {
			if ( null === self::$email_names ) { // One query for the whole scan.
				self::$email_names = array();
				// No HAVING: kept portable (SQLite-backed sites); emails with one name are skipped here.
				$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT LOWER(comment_author_email) AS e, COUNT(DISTINCT LOWER(TRIM(comment_author))) AS n FROM %i WHERE comment_author_email <> '' GROUP BY LOWER(comment_author_email)", $wpdb->comments ), ARRAY_A );
				foreach ( $rows as $r ) {
					if ( (int) $r['n'] > 1 ) {
						self::$email_names[ (string) $r['e'] ] = (int) $r['n'];
					}
				}
			}
			return self::$email_names[ $email ] ?? 1;
		}
		$names = array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT LOWER(TRIM(comment_author)) FROM %i WHERE LOWER(comment_author_email) = %s LIMIT 60', $wpdb->comments, $email ) ) );
		$me    = strtolower( trim( $name ) );
		return count( $names ) + ( '' !== $me && ! in_array( $me, $names, true ) ? 1 : 0 );
	}

	/** Everyday words that never make a good spam word (on top of the language lists above). */
	const COMMON = array( 'about', 'above', 'across', 'after', 'again', 'against', 'almost', 'alone', 'along', 'already', 'although', 'always', 'amazing', 'among', 'anche', 'ancient', 'another', 'answer', 'anyone', 'anything', 'après', 'around', 'asked', 'aussi', 'author', 'authors', 'avant', 'avons', 'beaucoup', 'beautiful', 'became', 'because', 'become', 'before', 'began', 'behind', 'being', 'below', 'better', 'between', 'beyond', 'black', 'bring', 'built', 'called', 'cannot', 'certain', 'cette', 'change', 'children', 'close', 'comme', 'common', 'company', 'contrast', 'copied', 'could', 'country', 'course', 'created', 'during', 'early', 'earth', 'either', 'encore', 'enough', 'every', 'example', 'family', 'follow', 'following', 'found', 'friend', 'friends', 'general', 'given', 'going', 'grazie', 'great', 'group', 'happy', 'having', 'heard', 'hello', 'himself', 'history', 'house', 'however', 'human', 'important', 'include', 'including', 'inside', 'instead', 'itself', 'known', 'large', 'later', 'least', 'leave', 'little', 'local', 'looking', 'lovely', 'lower', 'major', 'making', 'matter', 'maybe', 'means', 'merci', 'might', 'molto', 'money', 'month', 'months', 'mostly', 'mother', 'music', 'myself', 'national', 'nature', 'never', 'night', 'nostra', 'nostro', 'nothing', 'notre', 'number', 'often', 'order', 'other', 'others', 'outside', 'paper', 'people', 'perché', 'perfect', 'perhaps', 'person', 'place', 'places', 'point', 'possible', 'power', 'present', 'probably', 'problem', 'public', 'questa', 'question', 'questo', 'quite', 'rather', 'reached', 'ready', 'really', 'reason', 'right', 'second', 'seemed', 'seems', 'sense', 'service', 'several', 'shall', 'short', 'should', 'shown', 'since', 'small', 'social', 'something', 'sometimes', 'sound', 'space', 'special', 'start', 'state', 'still', 'story', 'study', 'system', 'taken', 'taking', 'thank', 'thanks', 'their', 'themselves', 'there', 'these', 'thing', 'things', 'think', 'those', 'though', 'thought', 'three', 'through', 'times', 'today', 'together', 'toutes', 'toward', 'tutti', 'tutto', 'under', 'until', 'using', 'usually', 'various', 'visit', 'visited', 'visiting', 'votre', 'water', 'weeks', 'where', 'whether', 'which', 'while', 'white', 'whole', 'whose', 'within', 'without', 'woman', 'women', 'wonderful', 'words', 'worked', 'works', 'world', 'would', 'write', 'writing', 'written', 'wrong', 'years', 'young', 'était' );

	/**
	 * "Make a rule from these" (2.7.9): look at comments the admin is marking as spam and
	 * suggest conditions they share, checked against approved comments so real visitors
	 * aren't caught. Server only, no AI. The admin reviews it in the New rule form.
	 *
	 * @param int[] $ids Comments (e.g. a "Mark N comments as spam" card).
	 * @return array{criteria:array,rule:string[],covers:int,total:int,approved_hits:int,approved_checked:int}
	 */
	public static function suggest_from( array $ids ): array {
		$ids  = array_slice( array_values( array_unique( array_map( 'intval', $ids ) ) ), 0, 500 );
		$list = $ids ? (array) get_comments( array( 'comment__in' => $ids, 'status' => 'any', 'number' => count( $ids ), 'no_found_rows' => true ) ) : array();
		$n    = count( $list );
		$tok  = static function ( string $s ): array {
			$s = mb_strtolower( wp_strip_all_tags( html_entity_decode( $s, ENT_QUOTES, 'UTF-8' ) ), 'UTF-8' );
			$s = (string) preg_replace( '#\b(?:https?://|www\.)\S+#iu', ' ', $s );
			$w = preg_split( '/[^\p{L}]+/u', $s, -1, PREG_SPLIT_NO_EMPTY );
			return array_values( array_unique( array_filter( (array) $w, static fn( $x ) => mb_strlen( $x ) >= 5 ) ) );
		};
		$skip = array_flip( array_merge( self::COMMON, ...array_values( self::WORDS ) ) );
		$df   = array();
		$gib  = 0;
		$lnk  = 0;
		foreach ( $list as $cm ) {
			foreach ( $tok( (string) $cm->comment_content ) as $w ) {
				if ( ! isset( $skip[ $w ] ) ) {
					$df[ $w ] = ( $df[ $w ] ?? 0 ) + 1;
				}
			}
			if ( self::is_gibberish( (string) $cm->comment_content ) ) {
				++$gib;
			}
			if ( preg_match_all( '#https?://|www\.#i', (string) $cm->comment_content . ' ' . (string) $cm->comment_author ) >= 2 ) {
				++$lnk;
			}
		}
		// Words real visitors also use are dropped: compare with approved comments.
		$appr = (array) get_comments( array( 'status' => 'approve', 'number' => 800, 'orderby' => 'comment_ID', 'order' => 'DESC', 'type' => 'comment', 'no_found_rows' => true ) );
		$adf  = array();
		foreach ( $appr as $cm ) {
			foreach ( $tok( (string) $cm->comment_content ) as $w ) {
				$adf[ $w ] = ( $adf[ $w ] ?? 0 ) + 1;
			}
		}
		// A word also counts as "used by visitors" if an approved comment has a word with the same
		// start ("libraries" vs "library").
		$stem  = static fn( string $w ): string => mb_strlen( $w ) >= 7 ? mb_substr( $w, 0, 6 ) : $w;
		$astem = array();
		foreach ( array_keys( $adf ) as $w ) {
			$astem[ $stem( $w ) ] = true;
		}
		$min   = max( 2, (int) ceil( 0.03 * $n ) );
		$cands = array_filter( $df, static fn( $c, $w ) => $c >= $min && ! isset( $adf[ $w ] ) && ! isset( $astem[ $stem( (string) $w ) ] ), ARRAY_FILTER_USE_BOTH );
		arsort( $cands );
		$crit = array(
			'match'       => 'any',
			'words'       => array_slice( array_keys( $cands ), 0, 15 ),
			'in_author'   => true,
			'gibberish'   => $n && $gib >= max( 2, 0.1 * $n ),
			'min_links'   => $n && $lnk >= 0.5 * $n ? 2 : 0,
			'email_names' => 3,
		);
		$c = self::clean_criteria( $crit );
		self::flush_cache();
		$covers = 0;
		foreach ( $list as $cm ) {
			if ( self::reasons( $c, (array) $cm ) ) {
				++$covers;
			}
		}
		$hits = 0;
		foreach ( $appr as $cm ) {
			if ( self::reasons( $c, (array) $cm ) ) {
				++$hits;
			}
		}
		return array( 'criteria' => $c, 'rule' => self::describe( $c ), 'covers' => $covers, 'total' => $n, 'approved_hits' => $hits, 'approved_checked' => count( $appr ) );
	}

	/** Forget the cached counts (tests, or after many comments changed). */
	public static function flush_cache(): void {
		self::$email_names = null;
	}

	/** The rule in plain words, one line per criterion. */
	public static function describe( array $c ): array {
		$out = array();
		if ( $c['keep_languages'] ) {
			$out[] = sprintf( 'not written in %s', implode( ' or ', array_map( array( 'Brightfix_Lang', 'name' ), $c['keep_languages'] ) ) );
		}
		if ( $c['min_links'] > 0 ) {
			$out[] = sprintf( '%d or more links', $c['min_links'] ) . ( ! empty( $c['in_author'] ) ? ' (comment or author name)' : '' );
		}
		if ( $c['words'] ) {
			$out[] = ( ! empty( $c['in_author'] ) ? 'comment or author name contains: ' : 'contains: ' ) . implode( ', ', array_slice( $c['words'], 0, 12 ) ) . ( count( $c['words'] ) > 12 ? ', …' : '' );
		}
		if ( $c['author_url'] ) {
			$out[] = 'the author gave a website';
		}
		if ( ! empty( $c['gibberish'] ) ) {
			$out[] = 'just random letters or a short code';
		}
		if ( ! empty( $c['pingbacks'] ) ) {
			$out[] = 'pingbacks and trackbacks (automatic link notices from other sites)';
		}
		if ( ! empty( $c['email_names'] ) ) {
			$out[] = sprintf( 'the same email was used under %d or more different names', (int) $c['email_names'] );
		}
		if ( ! empty( $c['email_domains'] ) ) {
			$out[] = 'email ends with ' . implode( ', ', array_map( static fn( $d ) => '@' . $d, array_slice( $c['email_domains'], 0, 8 ) ) ) . ( count( $c['email_domains'] ) > 8 ? ', …' : '' );
		}
		return $out;
	}

	/**
	 * Scan comments of one status (pending or approved) in pages; no AI involved.
	 *
	 * @return array{ids:int[],before:array<string,string>,left:int,examples:array,left_examples:array,languages:array<string,int>}
	 */
	public static function scan( array $c, string $scope ): array {
		$status  = 'approved' === $scope ? 'approve' : 'hold';
		$ids     = array();
		$before  = array();
		$left    = 0;
		$ex      = array();
		$lx      = array();
		$langs   = array();
		$offset  = 0;
		$started = microtime( true );
		do {
			$page = get_comments( array( 'status' => $status, 'number' => self::SCAN_PAGE, 'offset' => $offset, 'orderby' => 'comment_ID', 'order' => 'ASC', 'type__in' => ! empty( $c['pingbacks'] ) ? array( 'comment', 'pingback', 'trackback' ) : array( 'comment' ) ) );
			foreach ( (array) $page as $cm ) {
				$why  = self::reasons( $c, (array) $cm );
				$lang = self::detect( (string) $cm->comment_content );
				$langs[ '' === $lang ? '?' : $lang ] = ( $langs[ '' === $lang ? '?' : $lang ] ?? 0 ) + 1;
				if ( $why ) {
					$ids[]                             = (int) $cm->comment_ID;
					$before[ (string) $cm->comment_ID ] = 'approved' === $scope ? 'approved' : 'unapproved';
					if ( count( $ex ) < 10 ) {
						$ex[] = self::example( $cm, $why );
					}
				} else {
					++$left;
					if ( count( $lx ) < 10 ) {
						$lx[] = self::example( $cm, array() );
					}
				}
			}
			$offset += self::SCAN_PAGE;
		} while ( count( (array) $page ) === self::SCAN_PAGE && microtime( true ) - $started < 25 && $offset < 100000 );
		arsort( $langs );
		return array( 'ids' => $ids, 'before' => $before, 'left' => $left, 'examples' => $ex, 'left_examples' => $lx, 'languages' => array_slice( $langs, 0, 8, true ) );
	}

	private static function example( $cm, array $why ): array {
		return array(
			'id'   => (int) $cm->comment_ID,
			'line' => '#' . $cm->comment_ID . ' ' . Brightfix_Tools::mask_comment( (string) $cm->comment_content, 90 ),
			'why'  => implode( ', ', $why ),
		);
	}

	/* ------------------------------ the clean-up proposal ------------------------------ */

	/**
	 * Create a clean-up proposal from criteria. $scope is 'pending' (from the AI) or 'approved'
	 * (only from the Rules tab, when the admin asks to re-check approved comments).
	 *
	 * @return string|WP_Error Proposal ID.
	 */
	public static function propose( array $criteria, string $action, string $scope, string $name, string $reason, string $rule_id = '' ) {
		$c = self::clean_criteria( $criteria );
		if ( ! self::has_criteria( $c ) ) {
			return new WP_Error( 'brightfix_rule', 'Give at least one criterion: keep_languages, min_links, words or author_url.' );
		}
		$scope  = 'approved' === $scope ? 'approved' : 'pending';
		$action = in_array( $action, array( 'spam', 'trash', 'unapprove' ), true ) ? $action : 'spam';
		if ( 'pending' === $scope && 'unapprove' === $action ) {
			$action = 'spam';
		}
		$s = self::scan( $c, $scope );
		if ( ! $s['ids'] ) {
			return new WP_Error( 'brightfix_noop', sprintf( 'Nothing to change: no %s comment matches this rule (%d checked).', $scope, $s['left'] ) );
		}
		$n      = count( $s['ids'] );
		$target = Brightfix_Tools::COMMENT_ACTIONS[ $action ];
		$name   = '' !== trim( $name ) ? mb_substr( sanitize_text_field( $name ), 0, 80 ) : 'Comment clean-up';
		$verbs  = array( 'spam' => 'Mark %s %s comments as spam', 'trash' => 'Move %s %s comments to the Trash', 'unapprove' => 'Unapprove %s %s comments' );
		return Brightfix_Proposals::create(
			'comment_cleanup',
			'comment_cleanup|' . $scope . '|' . $action . '|' . md5( (string) wp_json_encode( $c ) ),
			array(
				'name'          => $name,
				'criteria'      => $c,
				'scope'         => $scope,
				'action'        => $action,
				'ids'           => $s['ids'],
				'left'          => $s['left'],
				'examples'      => $s['examples'],
				'left_examples' => $s['left_examples'],
				'languages'     => $s['languages'],
				'done'          => 0,
				'applied'       => 0,
				'skipped'       => 0,
				'rule_id'       => $rule_id,
			),
			sprintf( $verbs[ $action ], number_format_i18n( $n ), $scope ),
			$reason,
			$s['before'],
			array_fill_keys( array_keys( $s['before'] ), $target ),
			true
		);
	}

	/** Extra fields for the card. */
	public static function view( array $p, array $v ): array {
		$a  = $p['args'];
		$c  = self::clean_criteria( (array) ( $a['criteria'] ?? array() ) );
		$n  = count( (array) ( $a['ids'] ?? array() ) );
		$mk = static function ( array $ex ) {
			$cm = get_comment( (int) $ex['id'] );
			return array(
				'id'       => (int) $ex['id'],
				'line'     => (string) $ex['line'],
				'why'      => (string) ( $ex['why'] ?? '' ),
				'edit_url' => $cm ? admin_url( 'comment.php?action=editcomment&c=' . (int) $ex['id'] ) : '',
				'page_url' => $cm ? (string) get_permalink( (int) $cm->comment_post_ID ) : '',
				'status'   => $cm ? (string) wp_get_comment_status( $cm ) : '',
			);
		};
		$v['cleanup'] = array(
			'name'          => (string) ( $a['name'] ?? '' ),
			'match'         => $c['match'],
			'rule'          => self::describe( $c ),
			'scope'         => (string) ( $a['scope'] ?? 'pending' ),
			'action'        => (string) ( $a['action'] ?? 'spam' ),
			'matched'       => $n,
			'left'          => (int) ( $a['left'] ?? 0 ),
			'examples'      => array_map( $mk, (array) ( $a['examples'] ?? array() ) ),
			'left_examples' => array_map( $mk, (array) ( $a['left_examples'] ?? array() ) ),
			'done'          => (int) ( $a['done'] ?? 0 ),
			'applied'       => (int) ( $a['applied'] ?? 0 ),
			'skipped'       => (int) ( $a['skipped'] ?? 0 ),
			'rule_id'       => (string) ( $a['rule_id'] ?? '' ),
			'can_keep_rule' => 'pending' === ( $a['scope'] ?? 'pending' ) && ( '' === (string) ( $a['rule_id'] ?? '' ) || ! self::get( (string) $a['rule_id'] ) ) && in_array( $p['status'], array( 'pending', 'applied' ), true ),
		);
		if ( '' !== $v['cleanup']['rule_id'] ) {
			$r                             = self::get( $v['cleanup']['rule_id'] );
			$v['cleanup']['rule_name']     = $r ? $r['name'] : '';
			$v['cleanup']['rule_status']   = $r ? $r['status'] : 'deleted';
		}
		if ( 'undoing' === $p['status'] ) {
			$v['cleanup']['left_to_undo'] = self::count_meta( self::META_CLEANUP, $p['id'] );
		}
		$v['before'] = sprintf( '%s %s comments', number_format_i18n( $n ), 'approved' === $v['cleanup']['scope'] ? 'approved' : 'pending' );
		$v['after']  = array(
			'spam'      => __( 'Marked as spam (Undo puts them back)', 'brightfix' ),
			'trash'     => __( 'In the Trash (Undo puts them back)', 'brightfix' ),
			'unapprove' => __( 'Unapproved, waiting for moderation (Undo puts them back)', 'brightfix' ),
		)[ $v['cleanup']['action'] ] ?? '';
		if ( in_array( $p['status'], array( 'applied', 'applying' ), true ) && current_user_can( 'moderate_comments' ) ) {
			$st                = array( 'spam' => 'spam', 'trash' => 'trash', 'unapprove' => 'moderated' )[ $v['cleanup']['action'] ] ?? 'all';
			$v['comments_url'] = admin_url( 'edit-comments.php?comment_status=' . $st );
		}
		return $v;
	}

	/** Current status of many comments, a few queries in total ('' = deleted). */
	private static function statuses( array $ids ): array {
		$out = array();
		foreach ( array_chunk( array_map( 'intval', $ids ), 500 ) as $chunk ) {
			foreach ( (array) get_comments( array( 'comment__in' => $chunk, 'status' => 'any', 'number' => count( $chunk ), 'update_comment_meta_cache' => false, 'no_found_rows' => true ) ) as $cm ) {
				$out[ (string) $cm->comment_ID ] = (string) wp_get_comment_status( $cm );
			}
		}
		return $out;
	}

	/** Pre-apply check for the card ("Check & apply"). */
	public static function check( array $p, callable $add ): bool {
		$ids  = (array) ( $p['args']['ids'] ?? array() );
		$now  = self::statuses( $ids );
		$same = 0;
		foreach ( $ids as $id ) {
			if ( isset( $now[ (string) $id ] ) && $now[ (string) $id ] === (string) ( $p['before'][ (string) $id ] ?? '' ) ) {
				++$same;
			}
		}
		if ( 0 === $same ) {
			$add( 'bad', __( 'None of these comments is still as it was. Nothing to do.', 'brightfix' ) );
			return false;
		}
		if ( $same < count( $ids ) ) {
			/* translators: 1: comments still as they were, 2: total, 3: changed since */
			$add( 'warn', sprintf( __( '%1$d of %2$d comments are still as they were; %3$d changed or deleted since will be left alone.', 'brightfix' ), $same, count( $ids ), count( $ids ) - $same ) );
		} else {
			/* translators: %d: count */
			$add( 'ok', sprintf( __( 'All %d comments are still as they were.', 'brightfix' ), $same ) );
		}
		return true;
	}

	/** Approve: optionally keep the rule, then run the first batch. */
	public static function start( array $p, array $opts ) {
		$a = $p['args'];
		if ( ! empty( $opts['keep_rule'] ) && 'pending' === ( $a['scope'] ?? '' ) && '' === (string) ( $a['rule_id'] ?? '' ) ) {
			$rid = self::save_rule( array( 'name' => (string) $a['name'], 'criteria' => (array) $a['criteria'], 'action' => 'spam' === ( $opts['rule_action'] ?? '' ) ? 'spam' : 'hold', 'source' => $p['id'] ) );
			if ( is_wp_error( $rid ) ) {
				return $rid;
			}
			$a['rule_id'] = $rid;
		}
		if ( ! Brightfix_Proposals::begin( $p['id'], 'pending', 'applying', $a ) ) {
			return new WP_Error( 'brightfix_state', __( 'This proposal is already being processed.', 'brightfix' ), array( 'status' => 409 ) );
		}
		return self::step( $p['id'], 100 );
	}

	/**
	 * Keep the rule of a clean-up that already ran (it was applied "just this once").
	 *
	 * @return array|WP_Error The card.
	 */
	public static function keep_rule( string $id, string $action ) {
		$p = Brightfix_Proposals::get( $id );
		if ( ! $p || 'comment_cleanup' !== $p['type'] || 'pending' !== ( $p['args']['scope'] ?? '' ) ) {
			return new WP_Error( 'brightfix_state', __( 'Only a clean-up of pending comments can become a rule.', 'brightfix' ), array( 'status' => 409 ) );
		}
		if ( '' !== (string) ( $p['args']['rule_id'] ?? '' ) && self::get( (string) $p['args']['rule_id'] ) ) {
			return new WP_Error( 'brightfix_state', __( 'This clean-up already has its rule (see the Rules tab).', 'brightfix' ), array( 'status' => 409 ) );
		}
		$rid = self::save_rule( array( 'name' => (string) $p['args']['name'], 'criteria' => (array) $p['args']['criteria'], 'action' => 'spam' === $action ? 'spam' : 'hold', 'source' => $id ) );
		if ( is_wp_error( $rid ) ) {
			return $rid;
		}
		$a            = $p['args'];
		$a['rule_id'] = $rid;
		Brightfix_Proposals::progress( $id, $a );
		return Brightfix_Proposals::view( Brightfix_Proposals::get( $id ) );
	}

	/** Undo: optionally pause the rule it created, then put back the first batch. */
	public static function start_undo( array $p, array $opts ) {
		if ( ! empty( $opts['pause_rule'] ) && '' !== (string) ( $p['args']['rule_id'] ?? '' ) ) {
			self::update_rule( (string) $p['args']['rule_id'], array( 'status' => 'paused' ) );
		}
		if ( ! Brightfix_Proposals::begin( $p['id'], 'applied', 'undoing', null ) ) {
			return new WP_Error( 'brightfix_state', __( 'This change is already being processed.', 'brightfix' ), array( 'status' => 409 ) );
		}
		return self::step( $p['id'], 100 );
	}

	/**
	 * One batch of whatever this clean-up is doing (applying or undoing). The screen repeats it.
	 * A batch stops after about 12 seconds (filter `brightfix_cleanup_seconds`) or $size comments,
	 * so slow hosts don't time out; progress is saved as it goes, and a comment this clean-up
	 * already changed (e.g. the request was cut off) is recognised, never counted twice.
	 *
	 * @param string $id   Proposal ID.
	 * @param int    $size Comments per batch (10-500); 0 = default (300). The screen lowers it after a timeout.
	 */
	public static function step( string $id, int $size = 0 ) {
		$p = Brightfix_Proposals::get( $id );
		if ( ! $p || 'comment_cleanup' !== $p['type'] ) {
			return new WP_Error( 'brightfix_404', __( 'Proposal not found.', 'brightfix' ), array( 'status' => 404 ) );
		}
		if ( ! in_array( $p['status'], array( 'applying', 'undoing' ), true ) ) {
			return Brightfix_Proposals::view( $p );
		}
		@set_time_limit( 60 ); // phpcs:ignore
		$size     = $size > 0 ? max( 10, min( 500, $size ) ) : 300;
		$deadline = microtime( true ) + max( 3.0, (float) apply_filters( 'brightfix_cleanup_seconds', 12 ) );
		$a        = $p['args'];
		$target   = Brightfix_Tools::COMMENT_ACTIONS[ $a['action'] ] ?? 'spam';
		// Recount each post's comments once at the end of the batch, not once per comment.
		wp_defer_comment_counting( true );
		try {
			if ( 'applying' === $p['status'] ) {
				$ids   = array_values( (array) $a['ids'] );
				$start = (int) $a['done'];
				$chunk = array_slice( $ids, $start, $size );
				if ( $chunk ) { // One query for the whole batch (comments and their meta).
					get_comments( array( 'comment__in' => array_map( 'intval', $chunk ), 'status' => 'any', 'number' => count( $chunk ), 'no_found_rows' => true ) );
				}
				$i = $start;
				foreach ( $chunk as $cid ) {
					if ( $i > $start && microtime( true ) > $deadline ) {
						break;
					}
					$cid = (int) $cid;
					++$i;
					$cm = get_comment( $cid );
					if ( $cm && (string) get_comment_meta( $cid, self::META_CLEANUP, true ) === $id ) {
						++$a['applied']; // Done by this clean-up in a request that was cut off.
						continue;
					}
					$was = (string) ( $p['before'][ (string) $cid ] ?? '' );
					// Changed or deleted since it was proposed: left alone.
					if ( ! $cm || (string) wp_get_comment_status( $cm ) !== $was ) {
						++$a['skipped'];
						continue;
					}
					if ( Brightfix_Proposals::set_comment_status( $cid, $target ) ) {
						update_comment_meta( $cid, self::META_CLEANUP, $id );
						update_comment_meta( $cid, self::META_PREV, $was );
						++$a['applied'];
					} else {
						++$a['skipped'];
					}
					if ( 0 === ( $i - $start ) % 50 ) {
						$a['done'] = $i;
						Brightfix_Proposals::progress( $id, $a );
					}
				}
				$a['done'] = $i;
				if ( $i >= count( $ids ) ) {
					$verb = array( 'spam' => 'Marked %d comments as spam.', 'trash' => 'Moved %d comments to the Trash.', 'unapprove' => 'Unapproved %d comments.' )[ $a['action'] ] ?? 'Changed %d comments.';
					$msg  = sprintf( $verb, $a['applied'] ) . ( $a['skipped'] ? sprintf( ' %d changed or deleted since were left alone.', $a['skipped'] ) : '' ) . ' Undo puts them back.';
					Brightfix_Proposals::finish( $id, 'applying', 'applied', $a, $msg );
				} else {
					Brightfix_Proposals::progress( $id, $a );
				}
			} else {
				$list = get_comments( array( 'meta_key' => self::META_CLEANUP, 'meta_value' => $id, 'number' => $size, 'status' => 'any', 'no_found_rows' => true ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key,WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- only comments this clean-up changed; batched.
				$back = (int) ( $a['undone'] ?? 0 );
				$kept = (int) ( $a['kept'] ?? 0 );
				$all  = true;
				foreach ( (array) $list as $n => $cm ) {
					if ( $n > 0 && microtime( true ) > $deadline ) {
						$all = false;
						break;
					}
					$cid  = (int) $cm->comment_ID;
					$prev = (string) get_comment_meta( $cid, self::META_PREV, true );
					// Changed by hand since the clean-up: leave it as the admin set it.
					if ( (string) wp_get_comment_status( $cm ) === $target && '' !== $prev ) {
						Brightfix_Proposals::set_comment_status( $cid, $prev );
						++$back;
					} else {
						++$kept;
					}
					delete_comment_meta( $cid, self::META_CLEANUP );
					delete_comment_meta( $cid, self::META_PREV );
				}
				$a['undone'] = $back;
				$a['kept']   = $kept;
				if ( $all && count( (array) $list ) < $size ) {
					$msg = sprintf( 'Put back %d comments as they were.', $back ) . ( $kept ? sprintf( ' %d you changed by hand since were left as they are.', $kept ) : '' );
					Brightfix_Proposals::finish( $id, 'undoing', 'undone', $a, $msg );
				} else {
					Brightfix_Proposals::progress( $id, $a );
				}
			}
		} finally {
			wp_defer_comment_counting( false );
		}
		return Brightfix_Proposals::view( Brightfix_Proposals::get( $id ) );
	}

	private static function count_meta( string $key, string $value ): int {
		return (int) get_comments( array( 'meta_key' => $key, 'meta_value' => $value, 'count' => true, 'status' => 'any' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key,WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- count of comments one clean-up or rule changed.
	}

	/* ------------------------------ saved rules ------------------------------ */

	public static function all(): array {
		$r = get_option( self::OPT, array() );
		return is_array( $r ) ? $r : array();
	}

	public static function get( string $id ): ?array {
		foreach ( self::all() as $r ) {
			if ( ( $r['id'] ?? '' ) === $id ) {
				return $r;
			}
		}
		return null;
	}

	private static function store( array $rules ): void {
		update_option( self::OPT, array_values( $rules ), false );
	}

	/** @return string|WP_Error New rule ID. */
	public static function save_rule( array $in ) {
		$c = self::clean_criteria( (array) ( $in['criteria'] ?? array() ) );
		if ( ! self::has_criteria( $c ) ) {
			return new WP_Error( 'brightfix_rule', __( 'A rule needs at least one condition.', 'brightfix' ), array( 'status' => 400 ) );
		}
		$rules = self::all();
		if ( count( $rules ) >= self::MAX_RULES ) {
			return new WP_Error( 'brightfix_rule', __( 'You already have 20 rules. Delete one first.', 'brightfix' ), array( 'status' => 400 ) );
		}
		$id      = 'r' . bin2hex( random_bytes( 5 ) );
		$u       = wp_get_current_user();
		$rules[] = array(
			'id'       => $id,
			'name'     => mb_substr( sanitize_text_field( (string) ( $in['name'] ?? '' ) ), 0, 80 ) ?: __( 'Comment rule', 'brightfix' ),
			'criteria' => $c,
			'action'   => 'spam' === ( $in['action'] ?? '' ) ? 'spam' : 'hold',
			'status'   => 'on',
			'source'   => (string) ( $in['source'] ?? '' ),
			'by'       => (string) $u->user_login,
			'created'  => time(),
		);
		self::store( $rules );
		return $id;
	}

	/** Change name, conditions, action or status (on / paused). */
	public static function update_rule( string $id, array $in ) {
		$rules = self::all();
		foreach ( $rules as $i => $r ) {
			if ( ( $r['id'] ?? '' ) !== $id ) {
				continue;
			}
			if ( isset( $in['name'] ) ) {
				$rules[ $i ]['name'] = mb_substr( sanitize_text_field( (string) $in['name'] ), 0, 80 ) ?: $r['name'];
			}
			if ( isset( $in['criteria'] ) && is_array( $in['criteria'] ) ) {
				$c = self::clean_criteria( $in['criteria'] );
				if ( ! self::has_criteria( $c ) ) {
					return new WP_Error( 'brightfix_rule', __( 'A rule needs at least one condition.', 'brightfix' ), array( 'status' => 400 ) );
				}
				$rules[ $i ]['criteria'] = $c;
			}
			if ( isset( $in['action'] ) ) {
				$rules[ $i ]['action'] = 'spam' === $in['action'] ? 'spam' : 'hold';
			}
			if ( isset( $in['status'] ) ) {
				$rules[ $i ]['status'] = 'paused' === $in['status'] ? 'paused' : 'on';
			}
			self::store( $rules );
			return self::rule_view( $rules[ $i ] );
		}
		return new WP_Error( 'brightfix_404', __( 'Rule not found.', 'brightfix' ), array( 'status' => 404 ) );
	}

	public static function delete_rule( string $id ): bool {
		$rules = self::all();
		$keep  = array_values( array_filter( $rules, static fn( $r ) => ( $r['id'] ?? '' ) !== $id ) );
		if ( count( $keep ) === count( $rules ) ) {
			return false;
		}
		self::store( $keep );
		return true;
	}

	public static function rule_view( array $r ): array {
		$c = self::clean_criteria( (array) $r['criteria'] );
		return array(
			'id'       => $r['id'],
			'name'     => $r['name'],
			'criteria' => $c,
			'rule'     => self::describe( $c ),
			'action'   => $r['action'],
			'status'   => $r['status'],
			'by'       => $r['by'] ?? '',
			'created'  => (int) ( $r['created'] ?? 0 ),
			'caught'   => self::count_meta( self::META_RULE, $r['id'] ),
		);
	}

	public static function views(): array {
		return array_map( array( __CLASS__, 'rule_view' ), self::all() );
	}

	/** "Clean up pending comments" with a saved rule: a clean-up card (mark as spam), nothing changes yet. */
	public static function cleanup_from_rule( string $id ) {
		$r = self::get( $id );
		if ( ! $r ) {
			return new WP_Error( 'brightfix_404', __( 'Rule not found.', 'brightfix' ), array( 'status' => 404 ) );
		}
		return self::propose( (array) $r['criteria'], 'spam', 'pending', $r['name'], __( 'Clean-up of pending comments with a saved rule, asked from the Rules tab.', 'brightfix' ), $id );
	}

	/** What the rule would catch now, without changing anything. */
	public static function test( string $id ): array {
		$r = self::get( $id );
		if ( ! $r ) {
			return array( 'error' => 'Rule not found.' );
		}
		$c   = self::clean_criteria( (array) $r['criteria'] );
		$out = array();
		foreach ( array( 'pending', 'approved' ) as $scope ) {
			$s             = self::scan( $c, $scope );
			$out[ $scope ] = array( 'matched' => count( $s['ids'] ), 'left' => $s['left'] );
		}
		return $out;
	}

	/** Comments this rule caught on arrival (newest first). */
	public static function caught( string $id, int $limit = 50 ): array {
		$out = array();
		foreach ( (array) get_comments( array( 'meta_key' => self::META_RULE, 'meta_value' => $id, 'number' => max( 1, min( 200, $limit ) ), 'status' => 'any', 'orderby' => 'comment_ID', 'order' => 'DESC' ) ) as $cm ) { // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key,WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- comments one rule caught.
			$out[] = array(
				'id'       => (int) $cm->comment_ID,
				'line'     => '#' . $cm->comment_ID . ' ' . Brightfix_Tools::mask_comment( (string) $cm->comment_content, 90 ),
				'status'   => (string) wp_get_comment_status( $cm ),
				'date'     => mysql2date( 'Y-m-d', $cm->comment_date ),
				'edit_url' => admin_url( 'comment.php?action=editcomment&c=' . (int) $cm->comment_ID ),
				'page_url' => (string) get_permalink( (int) $cm->comment_post_ID ),
			);
		}
		return $out;
	}

	/**
	 * Release what a rule caught: each comment goes to where WordPress would have put it
	 * (approved or pending). Ones changed by hand since are left as they are. Batched.
	 */
	public static function release( string $id ): array {
		$r = self::get( $id );
		if ( ! $r ) {
			return array( 'error' => 'Rule not found.' );
		}
		$held = 'spam' === $r['action'] ? 'spam' : 'unapproved';
		$list = get_comments( array( 'meta_key' => self::META_RULE, 'meta_value' => $id, 'number' => self::BATCH, 'status' => 'any', 'fields' => 'ids' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key,WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- comments one rule caught; batched.
		$back = 0;
		$kept = 0;
		foreach ( (array) $list as $cid ) {
			$cid  = (int) $cid;
			$prev = '1' === (string) get_comment_meta( $cid, self::META_RPREV, true ) ? 'approved' : 'unapproved';
			if ( (string) wp_get_comment_status( $cid ) === $held ) {
				Brightfix_Proposals::set_comment_status( $cid, $prev );
				++$back;
			} else {
				++$kept;
			}
			delete_comment_meta( $cid, self::META_RULE );
			delete_comment_meta( $cid, self::META_RPREV );
		}
		return array( 'released' => $back, 'kept' => $kept, 'more' => count( (array) $list ) >= self::BATCH );
	}

	/* ------------------------------ new comments ------------------------------ */

	/** Set while a new comment is being saved: which rule caught it, and what WordPress would have done. */
	private static ?array $caught = null;

	public static function init(): void {
		add_filter( 'pre_comment_approved', array( __CLASS__, 'on_new' ), 99, 2 );
		add_action( 'comment_post', array( __CLASS__, 'after_new' ), 10, 1 );
	}

	/**
	 * A new comment arrives: if an active rule matches, hold it or mark it as spam.
	 * Spam / trash decisions by WordPress or other plugins are never weakened.
	 *
	 * @param int|string|WP_Error $approved    1, 0, 'spam', 'trash' or an error.
	 * @param array               $commentdata The comment.
	 */
	public static function on_new( $approved, $commentdata ) {
		self::$caught = null;
		if ( is_wp_error( $approved ) || in_array( (string) $approved, array( 'spam', 'trash' ), true ) ) {
			return $approved;
		}
		$type  = (string) ( $commentdata['comment_type'] ?? '' );
		$pings = in_array( $type, array( 'pingback', 'trackback' ), true );
		if ( '' !== $type && 'comment' !== $type && ! $pings ) {
			return $approved;
		}
		foreach ( self::all() as $r ) {
			if ( 'on' !== ( $r['status'] ?? '' ) || ( $pings && empty( $r['criteria']['pingbacks'] ) ) ) {
				continue;
			}
			if ( self::reasons( self::clean_criteria( (array) $r['criteria'] ), (array) $commentdata ) ) {
				self::$caught = array( 'rule' => $r['id'], 'prev' => (string) $approved );
				return 'spam' === $r['action'] ? 'spam' : 0;
			}
		}
		return $approved;
	}

	public static function after_new( $comment_id ): void {
		if ( null === self::$caught ) {
			return;
		}
		update_comment_meta( (int) $comment_id, self::META_RULE, self::$caught['rule'] );
		update_comment_meta( (int) $comment_id, self::META_RPREV, '1' === self::$caught['prev'] ? '1' : '0' );
		self::$caught = null;
	}

	/** Reset / uninstall: the rules and the bookkeeping on comments (comments themselves stay). */
	public static function remove_all(): void {
		delete_option( self::OPT );
		foreach ( array( self::META_CLEANUP, self::META_PREV, self::META_RULE, self::META_RPREV ) as $k ) {
			delete_metadata( 'comment', 0, $k, '', true );
		}
	}
}
