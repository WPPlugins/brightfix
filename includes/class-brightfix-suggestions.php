<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own suggestions table; admin-only, must always be fresh (no object cache).

/**
 * Suggestions ({prefix}brightfix_suggestions): things to look at that are NOT a ready change.
 * - kind "ai":     the AI can prepare the change when asked ("Ask AI to fix" → proposals → Approvals).
 * - kind "manual": needs a person (theme/plugin code, server, content decisions); has steps.
 * - kind "step":   a next step the user saved with ⏱ Later.
 * Notes about the same issue are merged (same title, or same pages), and a dismissed
 * suggestion is not raised again. Suggestions never expire; the user marks them done or dismisses them.
 */
final class Brightfix_Suggestions {

	const KINDS      = array( 'ai', 'manual', 'step' );
	const PRIORITIES = array( 'high', 'medium', 'low' );
	const STATUSES   = array( 'open', 'done', 'dismissed' );
	const ID_RE      = '/^s[a-f0-9]{10}$/';

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'brightfix_suggestions';
	}

	private static function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	private static function ts( ?string $mysql ): int {
		return $mysql ? (int) strtotime( $mysql . ' UTC' ) : 0;
	}

	/** Same issue → same key: lower-case letters/digits of the title (+ kind). */
	public static function key( string $kind, string $title ): string {
		$t = mb_strtolower( $title, 'UTF-8' );
		$t = (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $t );
		return md5( $kind . '|' . trim( preg_replace( '/\s+/', ' ', $t ) ) );
	}

	private static function decode( array $r ): array {
		$ids = json_decode( (string) $r['post_ids'], true );
		return array(
			'id'         => (string) $r['id'],
			'kind'       => (string) $r['kind'],
			'priority'   => (string) $r['priority'],
			'title'      => (string) $r['title'],
			'detail'     => (string) $r['detail'],
			'post_ids'   => is_array( $ids ) ? array_map( 'intval', $ids ) : array(),
			'prompt'     => (string) $r['fix_prompt'],
			'steps'      => (string) $r['steps'],
			'status'     => (string) $r['status'],
			'thread_id'  => (string) $r['thread_id'],
			'seen'       => (int) $r['seen'],
			'created_at' => (string) $r['created_at'],
			'updated_at' => (string) $r['updated_at'],
			'asked_at'   => (string) ( $r['asked_at'] ?? '' ),
		);
	}

	public static function get( string $id ): ?array {
		global $wpdb;
		if ( ! preg_match( self::ID_RE, $id ) ) {
			return null;
		}
		$t   = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- only the plugin's own table names, integers or placeholders it builds itself; no user input.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %s", $t, $id ), ARRAY_A );
		return is_array( $row ) ? self::decode( $row ) : null;
	}

	/** For the screen: pages resolved to titles and links. */
	public static function view( array $s ): array {
		$pages = array();
		foreach ( array_slice( $s['post_ids'], 0, 20 ) as $pid ) {
			$p = get_post( $pid );
			if ( ! $p ) {
				continue;
			}
			$pages[] = array(
				'id'       => $p->ID,
				'title'    => '' !== $p->post_title ? $p->post_title : '#' . $p->ID,
				'url'      => 'publish' === $p->post_status ? (string) get_permalink( $p ) : '',
				'edit_url' => (string) get_edit_post_link( $p->ID, 'raw' ),
				'status'   => $p->post_status,
			);
		}
		return array(
			'id'        => $s['id'],
			'kind'      => $s['kind'],
			'priority'  => $s['priority'],
			'title'     => $s['title'],
			'detail'    => $s['detail'],
			'prompt'    => $s['prompt'],
			'steps'     => $s['steps'],
			'status'    => $s['status'],
			'thread_id' => $s['thread_id'],
			'seen'      => $s['seen'],
			'pages'     => $pages,
			'more'      => max( 0, count( $s['post_ids'] ) - count( $pages ) ),
			'created'   => self::ts( $s['created_at'] ),
			'updated'   => self::ts( $s['updated_at'] ),
			'asked'     => self::ts( $s['asked_at'] ),
		);
	}

	public static function list_views( int $limit = 300 ): array {
		global $wpdb;
		$t    = self::table();
		$sup  = $wpdb->suppress_errors( true ); // Table may not exist yet during an upgrade.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- only the plugin's own table names, integers or placeholders it builds itself; no user input.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i ORDER BY (status = 'open') DESC, CASE priority WHEN 'high' THEN 0 WHEN 'medium' THEN 1 ELSE 2 END, updated_at DESC LIMIT %d", $t, max( 1, min( 1000, $limit ) ) ), ARRAY_A );
		$wpdb->suppress_errors( $sup );
		return array_map( static fn( $r ) => self::view( self::decode( $r ) ), is_array( $rows ) ? $rows : array() );
	}

	public static function open_count(): int {
		global $wpdb;
		$t   = self::table();
		$sup = $wpdb->suppress_errors( true );
		$n   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status = 'open'", $t ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$wpdb->suppress_errors( $sup );
		return $n;
	}

	/** Short list for the AI's instructions, so it updates instead of duplicating. */
	public static function prompt_summary( int $max = 30 ): string {
		global $wpdb;
		$t    = self::table();
		$sup  = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- only the plugin's own table names, integers or placeholders it builds itself; no user input.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, kind, title, status FROM %i WHERE status IN ('open','dismissed') AND kind <> 'step' ORDER BY updated_at DESC LIMIT %d", $t, $max ), ARRAY_A );
		$wpdb->suppress_errors( $sup );
		if ( ! is_array( $rows ) || ! $rows ) {
			return 'Saved suggestions: none yet.';
		}
		$lines = array_map( static fn( $r ) => '- ' . $r['id'] . ' [' . $r['kind'] . ( 'dismissed' === $r['status'] ? ', DISMISSED by the user: do not raise again' : '' ) . '] ' . Brightfix_Util::trunc( $r['title'], 100 ), $rows );
		return "Saved suggestions (pass existing_id to note_suggestion to update one instead of adding a duplicate):\n" . implode( "\n", $lines );
	}

	/**
	 * From the AI (note_suggestion tool). Merges with an existing suggestion about the same issue.
	 *
	 * @return array{suggestion_id:string,status:string}|array{error:string}
	 */
	public static function note( array $in, string $thread_id = '' ): array {
		global $wpdb;
		Brightfix_Install::maybe_upgrade();
		$kind  = in_array( $in['kind'] ?? '', array( 'ai', 'manual' ), true ) ? (string) $in['kind'] : 'manual';
		$title = Brightfix_Util::trunc( sanitize_text_field( (string) ( $in['title'] ?? '' ) ), 150 );
		$title = (string) preg_replace( '/…\[truncated\]$/', '…', $title );
		if ( '' === $title ) {
			return array( 'error' => 'Provide a short title.' );
		}
		$detail = mb_substr( sanitize_textarea_field( (string) ( $in['detail'] ?? '' ) ), 0, 4000, 'UTF-8' );
		$prio   = in_array( $in['priority'] ?? '', self::PRIORITIES, true ) ? (string) $in['priority'] : 'medium';
		$types  = Brightfix_Util::public_types();
		$ids    = array();
		foreach ( array_slice( (array) ( $in['post_ids'] ?? array() ), 0, 100 ) as $pid ) {
			$p = get_post( (int) $pid );
			if ( $p && in_array( $p->post_type, $types, true ) ) {
				$ids[] = (int) $p->ID;
			}
		}
		$ids = array_values( array_unique( $ids ) );
		sort( $ids );
		$prompt = mb_substr( sanitize_textarea_field( (string) ( $in['fix_prompt'] ?? '' ) ), 0, 1500, 'UTF-8' );
		if ( 'ai' === $kind && '' === trim( $prompt ) ) {
			$prompt = 'Fix this: ' . $title . ( $ids ? ' (post IDs ' . implode( ', ', array_slice( $ids, 0, 50 ) ) . ')' : '' ) . '. Propose the changes.';
		}
		$steps = mb_substr( sanitize_textarea_field( (string) ( $in['manual_steps'] ?? '' ) ), 0, 4000, 'UTF-8' );
		$key   = self::key( $kind, $title );
		$t     = self::table();

		// Find the same issue: explicit id, same title, or same kind + same pages.
		$existing = null;
		if ( ! empty( $in['existing_id'] ) ) {
			$existing = self::get( (string) $in['existing_id'] );
		}
		if ( ! $existing ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- only the plugin's own table names, integers or placeholders it builds itself; no user input.
			$row      = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE skey = %s AND kind <> 'step' ORDER BY updated_at DESC LIMIT 1", $t, $key ), ARRAY_A );
			$existing = is_array( $row ) ? self::decode( $row ) : null;
		}
		if ( ! $existing && $ids ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- only the plugin's own table names, integers or placeholders it builds itself; no user input.
			$row      = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE kind = %s AND post_ids = %s AND status = 'open' LIMIT 1", $t, $kind, (string) wp_json_encode( $ids ) ), ARRAY_A );
			$existing = is_array( $row ) ? self::decode( $row ) : null;
		}

		if ( $existing ) {
			if ( 'dismissed' === $existing['status'] ) {
				return array( 'suggestion_id' => $existing['id'], 'status' => 'dismissed_by_user', 'note' => 'The user dismissed this earlier. Do not raise it again unless they ask.' );
			}
			$wpdb->update(
				$t,
				array(
					// Keep the first title unless the AI deliberately updates this one (existing_id).
					'title'      => ! empty( $in['existing_id'] ) ? $title : $existing['title'],
					'skey'       => self::key( $kind, ! empty( $in['existing_id'] ) ? $title : $existing['title'] ),
					'detail'     => '' !== $detail ? $detail : $existing['detail'],
					'priority'   => $prio,
					'kind'       => $kind,
					'post_ids'   => (string) wp_json_encode( $ids ?: $existing['post_ids'] ),
					'fix_prompt' => '' !== $prompt ? $prompt : $existing['prompt'],
					'steps'      => '' !== $steps ? $steps : $existing['steps'],
					'status'     => 'open', // Seen again after "done": it's back.
					'seen'       => $existing['seen'] + 1,
					'updated_at' => self::now(),
				),
				array( 'id' => $existing['id'] )
			);
			return array( 'suggestion_id' => $existing['id'], 'status' => 'updated_existing' );
		}

		$id = 's' . bin2hex( random_bytes( 5 ) );
		$ok = $wpdb->insert(
			$t,
			array(
				'id'         => $id,
				'skey'       => $key,
				'kind'       => $kind,
				'priority'   => $prio,
				'title'      => $title,
				'detail'     => $detail,
				'post_ids'   => (string) wp_json_encode( $ids ),
				'fix_prompt' => $prompt,
				'steps'      => $steps,
				'status'     => 'open',
				'thread_id'  => Brightfix_Threads::valid_id( $thread_id ) ? $thread_id : '',
				'created_by' => get_current_user_id(),
				'seen'       => 1,
				'created_at' => self::now(),
				'updated_at' => self::now(),
			)
		);
		return $ok ? array( 'suggestion_id' => $id, 'status' => 'saved' ) : array( 'error' => 'Could not save the suggestion: ' . ( $wpdb->last_error ?: 'database error' ) );
	}

	/** ⏱ Later on a next-step button. Same prompt saved once. */
	public static function add_step( string $label, string $prompt, string $thread_id = '' ) {
		global $wpdb;
		Brightfix_Install::maybe_upgrade();
		$label  = (string) preg_replace( '/…\[truncated\]$/', '…', Brightfix_Util::trunc( sanitize_text_field( $label ), 100 ) );
		$prompt = mb_substr( sanitize_textarea_field( $prompt ), 0, 2000, 'UTF-8' );
		if ( '' === $label || '' === trim( $prompt ) ) {
			return new WP_Error( 'brightfix_bad', __( 'Nothing to save.', 'brightfix' ), array( 'status' => 400 ) );
		}
		$key = md5( 'step|' . $prompt );
		$t   = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- only the plugin's own table names, integers or placeholders it builds itself; no user input.
		$old = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE skey = %s AND status = 'open' LIMIT 1", $t, $key ), ARRAY_A );
		if ( is_array( $old ) ) {
			return self::view( self::decode( $old ) );
		}
		$id = 's' . bin2hex( random_bytes( 5 ) );
		$wpdb->insert(
			$t,
			array(
				'id'         => $id,
				'skey'       => $key,
				'kind'       => 'step',
				'priority'   => 'medium',
				'title'      => $label,
				'detail'     => '',
				'post_ids'   => '[]',
				'fix_prompt' => $prompt,
				'steps'      => '',
				'status'     => 'open',
				'thread_id'  => Brightfix_Threads::valid_id( $thread_id ) ? $thread_id : '',
				'created_by' => get_current_user_id(),
				'seen'       => 1,
				'created_at' => self::now(),
				'updated_at' => self::now(),
			)
		);
		$s = self::get( $id );
		return $s ? self::view( $s ) : new WP_Error( 'brightfix_db', __( 'Could not save.', 'brightfix' ), array( 'status' => 500 ) );
	}

	/** done | dismiss | reopen | asked ("Ask AI to fix" was clicked). */
	public static function action( string $id, string $action ) {
		global $wpdb;
		$s = self::get( $id );
		if ( ! $s ) {
			return new WP_Error( 'brightfix_404', __( 'Suggestion not found.', 'brightfix' ), array( 'status' => 404 ) );
		}
		$data = match ( $action ) {
			'done'    => array( 'status' => 'done' ),
			'dismiss' => array( 'status' => 'dismissed' ),
			'reopen'  => array( 'status' => 'open' ),
			'asked'   => 'step' === $s['kind'] ? array( 'status' => 'done', 'asked_at' => self::now() ) : array( 'asked_at' => self::now() ),
			default   => null,
		};
		if ( null === $data ) {
			return new WP_Error( 'brightfix_bad', 'Unknown action.', array( 'status' => 400 ) );
		}
		$data['updated_at'] = self::now();
		$wpdb->update( self::table(), $data, array( 'id' => $id ) );
		return self::view( self::get( $id ) );
	}

	/** v1.6–1.7 kept ⏱ Later steps in user meta: move them here (once). */
	public static function migrate_later(): void {
		global $wpdb;
		$rows = $wpdb->get_results( "SELECT user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key = 'brightfix_later'", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			$items = maybe_unserialize( $r['meta_value'] );
			$prev  = get_current_user_id();
			wp_set_current_user( (int) $r['user_id'] );
			foreach ( is_array( $items ) ? $items : array() as $it ) {
				if ( is_array( $it ) && ! empty( $it['label'] ) && ! empty( $it['prompt'] ) ) {
					self::add_step( (string) $it['label'], (string) $it['prompt'], (string) ( $it['thread_id'] ?? '' ) );
				}
			}
			wp_set_current_user( $prev );
		}
		delete_metadata( 'user', 0, 'brightfix_later', '', true );
	}
}
