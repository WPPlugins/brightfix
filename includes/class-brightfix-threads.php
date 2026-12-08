<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own saved-chats table; admin-only, per-user, must always be fresh (no object cache).

/**
 * Saved chats ({prefix}brightfix_threads). Each user sees only their own chats.
 * `messages` is the AI conversation (sent back to the model when you continue);
 * `display` is what the chat screen shows (your messages, replies, buttons, cards).
 * Chats older than the "Keep chat history" setting are deleted automatically.
 */
final class Brightfix_Threads {

	const MAX_EVENTS = 600;
	const ID_RE      = '/^t[a-f0-9]{12}$/';

	public static function table(): string {
		return Brightfix_Install::threads_table();
	}

	public static function days(): int {
		return (int) Brightfix_Settings::get( 'history_days' );
	}

	public static function enabled(): bool {
		return self::days() > 0;
	}

	public static function valid_id( string $id ): bool {
		return (bool) preg_match( self::ID_RE, $id );
	}

	public static function create( string $first_message ): string {
		global $wpdb;
		Brightfix_Install::maybe_upgrade();
		$id    = 't' . bin2hex( random_bytes( 6 ) );
		$title = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $first_message ) ) );
		$title = Brightfix_Util::len( $title ) > 70 ? mb_substr( $title, 0, 70, 'UTF-8' ) . '…' : $title;
		$now   = gmdate( 'Y-m-d H:i:s' );
		$ok    = $wpdb->insert(
			self::table(),
			array(
				'id'         => $id,
				'user_id'    => get_current_user_id(),
				'title'      => '' !== $title ? $title : __( 'New chat', 'brightfix' ),
				'messages'   => '[]',
				'display'    => '[]',
				'created_at' => $now,
				'updated_at' => $now,
			),
			array( '%s', '%d', '%s', '%s', '%s', '%s', '%s' )
		);
		return $ok ? $id : '';
	}

	/** The row, if it belongs to the current user. */
	private static function row( string $id ): ?array {
		global $wpdb;
		if ( ! self::valid_id( $id ) ) {
			return null;
		}
		$t   = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- only the plugin's own table names, integers or placeholders it builds itself; no user input.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %s AND user_id = %d", $t, $id, get_current_user_id() ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	public static function owns( string $id ): bool {
		return null !== self::row( $id );
	}

	private static function ts( string $mysql ): int {
		return $mysql ? (int) strtotime( $mysql . ' UTC' ) : 0;
	}

	/** Full chat for the screen: display events, AI history and the current state of its proposals. */
	public static function get( string $id ): ?array {
		$row = self::row( $id );
		if ( ! $row ) {
			return null;
		}
		$display = json_decode( (string) $row['display'], true );
		$display = is_array( $display ) ? $display : array();
		$ids     = array();
		foreach ( $display as $e ) {
			foreach ( (array) ( $e['proposals'] ?? array() ) as $pid ) {
				$ids[ (string) $pid ] = true;
			}
		}
		$props = array();
		foreach ( array_keys( $ids ) as $pid ) {
			$p = Brightfix_Proposals::get( (string) $pid );
			if ( $p ) {
				$props[ $pid ] = Brightfix_Proposals::view( $p );
			}
		}
		$messages = json_decode( (string) $row['messages'], true );
		return array(
			'id'        => (string) $row['id'],
			'title'     => (string) $row['title'],
			'created'   => self::ts( (string) $row['created_at'] ),
			'updated'   => self::ts( (string) $row['updated_at'] ),
			'messages'  => is_array( $messages ) ? $messages : array(),
			'display'   => $display,
			'proposals' => (object) $props,
		);
	}

	public static function list( int $limit = 100 ): array {
		global $wpdb;
		self::purge_expired();
		$t    = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- only the plugin's own table names, integers or placeholders it builds itself; no user input.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, title, created_at, updated_at FROM %i WHERE user_id = %d ORDER BY updated_at DESC LIMIT %d", $t, get_current_user_id(), max( 1, min( 500, $limit ) ) ), ARRAY_A );
		return array_map(
			static fn( $r ) => array(
				'id'      => (string) $r['id'],
				'title'   => (string) $r['title'],
				'created' => self::ts( (string) $r['created_at'] ),
				'updated' => self::ts( (string) $r['updated_at'] ),
			),
			is_array( $rows ) ? $rows : array()
		);
	}

	/**
	 * Search the current user's chats: every word must appear in the title or the
	 * conversation. Returns the list rows plus a short snippet around the first match.
	 */
	public static function search( string $q, int $limit = 50 ): array {
		global $wpdb;
		$words = array_slice( array_values( array_filter( preg_split( '/\s+/u', trim( $q ) ) ?: array(), static fn( $w ) => '' !== $w ) ), 0, 6 );
		if ( ! $words ) {
			return self::list( $limit );
		}
		$t     = self::table();
		$args = array( $t, get_current_user_id() );
		foreach ( $words as $w ) {
			$like   = '%' . $wpdb->esc_like( mb_substr( $w, 0, 60, 'UTF-8' ) ) . '%';
			$args[] = $like;
			$args[] = $like;
		}
		$args[] = max( 1, min( 200, $limit ) );
		$cond   = implode( '', array_fill( 0, count( $words ), ' AND (title LIKE %s OR display LIKE %s)' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $cond is only fixed text with %s placeholders, built just above; the values come as one array (two per search word).
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, title, display, created_at, updated_at FROM %i WHERE user_id = %d{$cond} ORDER BY updated_at DESC LIMIT %d", $args ), ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			$out[] = array(
				'id'      => (string) $r['id'],
				'title'   => (string) $r['title'],
				'created' => self::ts( (string) $r['created_at'] ),
				'updated' => self::ts( (string) $r['updated_at'] ),
				'snippet' => self::snippet( (string) $r['display'], $words[0] ),
			);
		}
		return $out;
	}

	private static function snippet( string $display, string $word ): string {
		$events = json_decode( $display, true );
		foreach ( is_array( $events ) ? $events : array() as $e ) {
			$texts = array( (string) ( $e['text'] ?? '' ) );
			foreach ( (array) ( $e['turns'] ?? array() ) as $t ) {
				$texts[] = (string) ( $t['text'] ?? $t['title'] ?? '' );
			}
			foreach ( $texts as $txt ) {
				$txt = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( str_replace( array( '**', '`' ), '', $txt ) ) ) );
				$pos = '' === $txt ? false : mb_stripos( $txt, $word, 0, 'UTF-8' );
				if ( false !== $pos ) {
					$start = max( 0, $pos - 30 );
					return ( $start > 0 ? '…' : '' ) . mb_substr( $txt, $start, 90, 'UTF-8' ) . ( mb_strlen( $txt, 'UTF-8' ) > $start + 90 ? '…' : '' );
				}
			}
		}
		return '';
	}

	/**
	 * Store one step: append display events; replace the AI history when given.
	 *
	 * @param array|null $messages Null = keep the stored history (e.g. after an error).
	 */
	public static function save_step( string $id, ?array $messages, array $events ): bool {
		global $wpdb;
		$row = self::row( $id );
		if ( ! $row ) {
			return false;
		}
		$display = json_decode( (string) $row['display'], true );
		$display = array_merge( is_array( $display ) ? $display : array(), $events );
		if ( count( $display ) > self::MAX_EVENTS ) {
			$display = array_slice( $display, -self::MAX_EVENTS );
		}
		$data = array(
			'display'    => (string) wp_json_encode( $display, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR ),
			'updated_at' => gmdate( 'Y-m-d H:i:s' ),
		);
		if ( null !== $messages ) {
			$data['messages'] = (string) wp_json_encode( $messages, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR );
		}
		return false !== $wpdb->update( self::table(), $data, array( 'id' => $id, 'user_id' => get_current_user_id() ) );
	}

	public static function delete( string $id ): bool {
		global $wpdb;
		if ( ! self::valid_id( $id ) ) {
			return false;
		}
		return (bool) $wpdb->delete( self::table(), array( 'id' => $id, 'user_id' => get_current_user_id() ), array( '%s', '%d' ) );
	}

	/** Delete the current user's chats, or everyone's ($everyone, from Settings). */
	public static function delete_all( bool $everyone = false ): int {
		global $wpdb;
		$t = self::table();
		if ( $everyone ) {
			return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM %i", $t ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- only the plugin's own table names, integers or placeholders it builds itself; no user input.
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE user_id = %d", $t, get_current_user_id() ) );
	}

	/** Remove chats older than the retention setting ("Don't save" removes all). Runs daily and on list. */
	public static function purge_expired(): int {
		global $wpdb;
		$t     = self::table();
		$days  = self::days();
		$sup   = $wpdb->suppress_errors( true ); // Table may not exist yet during an upgrade.
		$n     = $days > 0
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- only the plugin's own table names, integers or placeholders it builds itself; no user input.
			? (int) $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE updated_at < %s", $t, gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) )
			: (int) $wpdb->query( $wpdb->prepare( "DELETE FROM %i", $t ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$wpdb->suppress_errors( $sup );
		return $n;
	}
}
