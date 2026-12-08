<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own proposals table and the clean-up tasks the admin approved; admin-only, must always be fresh (no object cache).

/**
 * Proposed changes, stored in {prefix}brightfix_proposals.
 * The AI can only create proposals; a human approves them. Status changes are
 * atomic (UPDATE … WHERE status = expected) so a proposal can't be applied twice.
 */
final class Brightfix_Proposals {

	/** Chat the proposals being created belong to (set by the chat endpoint). */
	public static string $thread = '';

	/** IDs of waiting proposals replaced by a newer one during this request (sent to the chat so it stops counting them). */
	public static array $superseded = array();

	public static function table(): string {
		return Brightfix_Install::table();
	}

	private static function decode( array $row ): array {
		return array(
			'id'          => (string) $row['id'],
			'type'        => (string) $row['type'],
			'key'         => (string) $row['target_key'],
			'status'      => (string) $row['status'],
			'args'        => (array) json_decode( (string) $row['args'], true ),
			'label'       => (string) $row['label'],
			'reason'      => (string) $row['reason'],
			'before'      => json_decode( (string) $row['before_value'], true ),
			'after'       => json_decode( (string) $row['after_value'], true ),
			'reversible'  => (bool) (int) $row['reversible'],
			'message'     => (string) $row['message'],
			'created_by'  => (int) $row['created_by'],
			'approved_by' => (int) $row['approved_by'],
			'created_at'  => (string) $row['created_at'],
			'applied_at'  => (string) ( $row['applied_at'] ?? '' ),
			'thread_id'   => (string) ( $row['thread_id'] ?? '' ),
			'snoozed'     => (bool) (int) ( $row['snoozed'] ?? 0 ),
		);
	}

	public static function get( string $id ): ?array {
		global $wpdb;
		$t   = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- only the plugin's own table names, integers or placeholders it builds itself; no user input.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %s", $t, $id ), ARRAY_A );
		return is_array( $row ) ? self::decode( $row ) : null;
	}

	public static function create( string $type, string $key, array $args, string $label, string $reason, $before, $after, bool $reversible ) {
		global $wpdb;
		Brightfix_Install::maybe_upgrade();
		$t = self::table();

		// The site owner blocked this exact change ("don't suggest again"): refuse.
		if ( self::is_blocked( $key ) ) {
			return new WP_Error( 'brightfix_blocked', 'The site owner BLOCKED this change (it is on their Blocked list). Do not propose it again; move on to other items.' );
		}

		// Nothing would change: the site already has exactly this value (e.g. the AI re-proposed a
		// change that was just approved). Refuse, so no do-nothing proposal waits for approval.
		if ( in_array( $type, array( 'post_update', 'seo_meta', 'image_alt', 'site_option' ), true ) && Brightfix_Util::norm( $before ) === Brightfix_Util::norm( $after ) ) {
			return new WP_Error( 'brightfix_noop', 'Nothing to change: the site already has exactly this value (it may have just been approved). Do not propose it again.' );
		}

		// Replace an older pending proposal for the same target (the chat is told which one); prune old history.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- only the plugin's own table names, integers or placeholders it builds itself; no user input.
		$old = (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE target_key = %s AND status = 'pending'", $t, $key ) );
		self::$superseded = array_values( array_unique( array_merge( self::$superseded, array_map( 'strval', $old ) ) ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- only the plugin's own table names, integers or placeholders it builds itself; no user input.
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE target_key = %s AND status = 'pending'", $t, $key ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- only the plugin's own table names, integers or placeholders it builds itself; no user input.
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE status IN ('rejected','undone','failed') AND created_at < %s", $t, gmdate( 'Y-m-d H:i:s', time() - 90 * DAY_IN_SECONDS ) ) );

		$id = 'p' . bin2hex( random_bytes( 6 ) );
		$ok = $wpdb->insert(
			$t,
			array(
				'id'           => $id,
				'type'         => $type,
				'target_key'   => mb_substr( $key, 0, 191 ),
				'status'       => 'pending',
				'args'         => (string) wp_json_encode( $args ),
				'label'        => $label,
				'reason'       => $reason,
				'before_value' => (string) wp_json_encode( $before ),
				'after_value'  => (string) wp_json_encode( $after ),
				'reversible'   => $reversible ? 1 : 0,
				'message'      => '',
				'created_by'   => get_current_user_id(),
				'approved_by'  => 0,
				'created_at'   => gmdate( 'Y-m-d H:i:s' ),
				'thread_id'    => self::$thread,
				'snoozed'      => 0,
				'history'      => (string) wp_json_encode( array( array( 'to' => 'pending', 'from' => 'proposed', 'u' => get_current_user_id(), 'who' => (string) wp_get_current_user()->user_login, 't' => time() ) ) ),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%d', '%s', '%s', '%d', '%s' )
		);
		if ( ! $ok ) {
			return new WP_Error( 'brightfix_db', 'Could not save the proposal: ' . ( $wpdb->last_error ?: 'unknown database error' ) );
		}
		return $id;
	}

	/* Long jobs (comment clean-ups run in batches): start, save progress, finish. */

	public static function begin( string $id, string $from, string $to, ?array $args ): bool {
		$extra = array( 'locked_at' => gmdate( 'Y-m-d H:i:s' ) );
		if ( 'applying' === $to ) {
			$extra['approved_by'] = get_current_user_id();
		}
		if ( null !== $args ) {
			$extra['args'] = (string) wp_json_encode( $args );
		}
		return self::transition( $id, $from, $to, $extra );
	}

	public static function progress( string $id, array $args ): void {
		global $wpdb;
		$wpdb->update( self::table(), array( 'args' => (string) wp_json_encode( $args ), 'locked_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => $id ) );
	}

	public static function finish( string $id, string $from, string $to, array $args, string $message ): void {
		$extra = array( 'args' => (string) wp_json_encode( $args ), 'message' => $message );
		if ( 'applied' === $to ) {
			$extra['applied_at'] = gmdate( 'Y-m-d H:i:s' );
		}
		self::transition( $id, $from, $to, $extra );
	}

	/** Atomic status transition. Returns true only if the row was in $from. */
	private static function transition( string $id, string $from, string $to, array $extra = array() ): bool {
		global $wpdb;
		$data = array_merge( array( 'status' => $to ), $extra );
		$n    = $wpdb->update( self::table(), $data, array( 'id' => $id, 'status' => $from ) );
		if ( 1 !== (int) $n ) {
			return false;
		}
		self::log_event( $id, $to, $from );
		return true;
	}

	/** Who did what, when: kept with the proposal as evidence of every decision. */
	private static function log_event( string $id, string $to, string $from = '' ): void {
		global $wpdb;
		$t    = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- only the plugin's own table names, integers or placeholders it builds itself; no user input.
		$raw  = (string) $wpdb->get_var( $wpdb->prepare( "SELECT history FROM %i WHERE id = %s", $t, $id ) );
		$hist = json_decode( $raw, true );
		$hist = is_array( $hist ) ? $hist : array();
		$u    = wp_get_current_user();
		$hist[] = array(
			'to'   => $to,
			'from' => $from,
			'u'    => (int) $u->ID,
			'who'  => (string) $u->user_login,
			't'    => time(),
		);
		$wpdb->update( $t, array( 'history' => (string) wp_json_encode( array_slice( $hist, -100 ) ) ), array( 'id' => $id ) );
	}

	/** @return array<int,array{to:string,from:string,u:int,who:string,t:int}> */
	public static function history( string $id ): array {
		global $wpdb;
		$t    = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- only the plugin's own table names, integers or placeholders it builds itself; no user input.
		$hist = json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT history FROM %i WHERE id = %s", $t, $id ) ), true );
		return is_array( $hist ) ? $hist : array();
	}

	public static function view( array $p ): array {
		$v = array(
			'id'         => $p['id'],
			'type'       => $p['type'],
			'label'      => $p['label'],
			'reason'     => $p['reason'],
			'before'     => $p['before'],
			'after'      => $p['after'],
			'reversible' => $p['reversible'],
			'status'     => $p['status'],
			'message'    => $p['message'],
			'created'    => $p['created_at'] ? (int) strtotime( $p['created_at'] . ' UTC' ) : 0,
			'applied_at' => $p['applied_at'] ? (int) strtotime( $p['applied_at'] . ' UTC' ) : 0,
			'thread_id'  => $p['thread_id'],
			'snoozed'    => $p['snoozed'],
		);
		if ( 'db_cleanup' === $p['type'] ) {
			$v = array_merge( $v, self::cleanup_info( (string) ( $p['args']['task'] ?? '' ) ) );
		}
		if ( 'comment_status' === $p['type'] ) {
			$v['before'] = implode( "\n", (array) ( $p['args']['lines'] ?? array() ) );
			$v['after']  = array(
				'spam'      => __( 'Marked as spam (Undo puts them back)', 'brightfix' ),
				'trash'     => __( 'In the Trash (Undo puts them back)', 'brightfix' ),
				'unapprove' => __( 'Unapproved, waiting for moderation (Undo puts them back)', 'brightfix' ),
				'approve'   => __( 'Approved (Undo puts them back)', 'brightfix' ),
			)[ (string) ( $p['args']['action'] ?? '' ) ] ?? '';
			// One row per comment: read it in full (WordPress's comment screen) or on its page,
			// and what it says in the admin's language when the AI gave that.
			$meanings   = (array) ( $p['args']['meanings'] ?? array() );
			$v['items'] = array();
			$by_id      = array();
			foreach ( (array) ( $p['args']['lines'] ?? array() ) as $ln ) {
				if ( preg_match( '/^#(\d+)\s/', (string) $ln, $mm ) ) {
					$by_id[ $mm[1] ] = (string) $ln;
				}
			}
			foreach ( (array) ( $p['args']['comment_ids'] ?? array() ) as $cid ) {
				$c   = get_comment( (int) $cid );
				$row = array(
					'id'      => (int) $cid,
					'line'    => $by_id[ (string) $cid ] ?? '#' . $cid,
					'meaning' => (string) ( $meanings[ (string) $cid ] ?? '' ),
				);
				if ( $c ) {
					$row['edit_url'] = admin_url( 'comment.php?action=editcomment&c=' . (int) $cid );
					$row['page_url'] = (string) get_permalink( (int) $c->comment_post_ID );
					$row['status']   = (string) wp_get_comment_status( $c );
				}
				$v['items'][] = $row;
			}
			$v['can_make_rule'] = in_array( (string) ( $p['args']['action'] ?? '' ), array( 'spam', 'trash' ), true ) && current_user_can( 'moderate_comments' );
			if ( 'applied' === $p['status'] && current_user_can( 'moderate_comments' ) ) {
				$st                  = array( 'spam' => 'spam', 'trash' => 'trash', 'unapprove' => 'moderated', 'approve' => 'approved' )[ (string) ( $p['args']['action'] ?? '' ) ] ?? 'all';
				$v['comments_url']   = admin_url( 'edit-comments.php?comment_status=' . $st );
			}
		}
		if ( 'comment_cleanup' === $p['type'] ) {
			$v = Brightfix_Comment_Rules::view( $p, $v );
		}
		if ( 'trash_posts' === $p['type'] ) {
			$v['before'] = implode( "\n", (array) ( $p['args']['titles'] ?? array() ) );
			$v['after']  = __( 'In the Trash (Undo restores them)', 'brightfix' );
			if ( 'applied' === $p['status'] ) {
				$v['trash_links'] = self::trash_links( (array) ( $p['args']['post_ids'] ?? array() ) );
			}
		}
		$pid = (int) ( $p['args']['post_id'] ?? $p['args']['attachment_id'] ?? 0 );
		if ( $pid ) {
			$v['edit_url'] = (string) get_edit_post_link( $pid, 'raw' );
		}
		// Language of the proposed text, and its meaning when that isn't the admin's language.
		$lang = Brightfix_Lang::tag( (string) ( $p['args']['lang'] ?? '' ) );
		if ( '' !== $lang ) {
			$v['lang']      = $lang;
			$v['lang_name'] = Brightfix_Lang::name( strtolower( $lang ) );
			$meaning        = trim( (string) ( $p['args']['meaning'] ?? '' ) );
			if ( '' !== $meaning && ! Brightfix_Lang::same( $lang, Brightfix_Lang::reply_locale() ) ) {
				$v['meaning'] = $meaning;
			}
		}
		return $v;
	}

	/**
	 * If PHP died mid-change (timeout, OOM), a row could stay "applying"/"undoing"
	 * forever. Release locks older than 5 minutes.
	 */
	public static function recover_stuck(): void {
		global $wpdb;
		$t   = self::table();
		$old = gmdate( 'Y-m-d H:i:s', time() - 5 * MINUTE_IN_SECONDS );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- only the plugin's own table names, integers or placeholders it builds itself; no user input.
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'failed', message = %s WHERE status = 'applying' AND type <> 'comment_cleanup' AND locked_at < %s", $t, 'Interrupted while applying. Check the item; it may be partially changed.', $old ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- only the plugin's own table names, integers or placeholders it builds itself; no user input.
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'applied', message = %s WHERE status = 'undoing' AND type <> 'comment_cleanup' AND locked_at < %s", $t, 'Undo was interrupted. Check the item and try Undo again.', $old ) );
	}

	public static function list_views( int $limit = 1000 ): array {
		global $wpdb;
		self::recover_stuck();
		$t    = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- only the plugin's own table names, integers or placeholders it builds itself; no user input.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE status <> 'cleared' ORDER BY (status = 'pending') DESC, created_at DESC LIMIT %d", $t, max( 1, min( 2000, $limit ) ) ), ARRAY_A );
		return array_map( static fn( $r ) => self::view( self::decode( $r ) ), is_array( $rows ) ? $rows : array() );
	}

	/* --------------------------- blocked list ("don't suggest again") --------------------------- */

	public static function is_blocked( string $key ): bool {
		global $wpdb;
		$t = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- only the plugin's own table names, integers or placeholders it builds itself; no user input.
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE target_key = %s AND status = 'blocked'", $t, mb_substr( $key, 0, 191 ) ) );
	}

	/**
	 * Links to the WordPress Trash screen for the post types these items belong to,
	 * e.g. [{label: "Pages", count: 12, url: ".../edit.php?post_status=trash&post_type=page"}].
	 */
	public static function trash_links( array $ids ): array {
		$by = array();
		foreach ( $ids as $id ) {
			$t = get_post_type( (int) $id );
			if ( $t ) {
				$by[ $t ] = ( $by[ $t ] ?? 0 ) + 1;
			}
		}
		$out = array();
		foreach ( $by as $t => $n ) {
			$o = get_post_type_object( $t );
			if ( ! $o || ! current_user_can( $o->cap->edit_posts ) ) {
				continue;
			}
			$out[] = array(
				'label' => (string) $o->labels->name,
				'count' => (int) $n,
				'url'   => add_query_arg( array( 'post_status' => 'trash', 'post_type' => $t ), admin_url( 'edit.php' ) ),
			);
		}
		return $out;
	}

	/** Post IDs the owner blocked from being moved to the Trash. */
	public static function blocked_trash_ids(): array {
		global $wpdb;
		$t    = self::table();
		$ids  = array();
		$rows = $wpdb->get_col( $wpdb->prepare( "SELECT args FROM %i WHERE type = 'trash_posts' AND status = 'blocked'", $t ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		foreach ( (array) $rows as $a ) {
			$a = json_decode( (string) $a, true );
			foreach ( (array) ( $a['post_ids'] ?? array() ) as $id ) {
				$ids[] = (int) $id;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/** Back to "waiting for approval" (from rejected / undone / failed). It is re-checked when applied. */
	public static function restore( string $id ) {
		foreach ( array( 'rejected', 'undone', 'failed' ) as $from ) {
			if ( self::transition( $id, $from, 'pending', array( 'approved_by' => 0, 'message' => '', 'snoozed' => 0 ) ) ) {
				return self::view( self::get( $id ) );
			}
		}
		return new WP_Error( 'brightfix_state', __( 'Only rejected, undone or failed items can be restored.', 'brightfix' ), array( 'status' => 409 ) );
	}

	/** Delete for good (history only: never a pending or applied change, so Undo is never lost). */
	public static function remove( string $id ) {
		global $wpdb;
		$p = self::get( $id );
		if ( ! $p || ! in_array( $p['status'], array( 'rejected', 'undone', 'failed', 'blocked' ), true ) ) {
			return new WP_Error( 'brightfix_state', __( 'Only rejected, undone, failed or blocked items can be deleted.', 'brightfix' ), array( 'status' => 409 ) );
		}
		$wpdb->delete( self::table(), array( 'id' => $id ) );
		return array( 'id' => $id, 'deleted' => true );
	}

	/**
	 * Clear an applied change from the list. The change stays on the site; only the Undo data
	 * (old/new values) is dropped. A short record stays as proof of who approved what and when
	 * (label, approver, dates, history), hidden from the lists.
	 */
	public static function clear( string $id ) {
		if ( self::transition( $id, 'applied', 'cleared', array( 'before_value' => 'null', 'after_value' => 'null', 'args' => '{}', 'message' => '' ) ) ) {
			return array( 'id' => $id, 'deleted' => true, 'cleared' => true );
		}
		return new WP_Error( 'brightfix_state', __( 'Only applied changes can be cleared from the list.', 'brightfix' ), array( 'status' => 409 ) );
	}

	/** "Delete & don't suggest again": kept on the Blocked list; the AI can't propose it again until unblocked. */
	public static function block( string $id ) {
		foreach ( array( 'pending', 'rejected', 'undone', 'failed' ) as $from ) {
			if ( self::transition( $id, $from, 'blocked', array( 'approved_by' => get_current_user_id(), 'message' => '' ) ) ) {
				return self::view( self::get( $id ) );
			}
		}
		return new WP_Error( 'brightfix_state', __( 'This item cannot be blocked in its current state.', 'brightfix' ), array( 'status' => 409 ) );
	}

	/** Off the Blocked list (back to Rejected): the AI may propose it again. */
	public static function unblock( string $id ) {
		if ( self::transition( $id, 'blocked', 'rejected', array( 'message' => 'Unblocked.' ) ) ) {
			return self::view( self::get( $id ) );
		}
		return new WP_Error( 'brightfix_state', __( 'This item is not blocked.', 'brightfix' ), array( 'status' => 409 ) );
	}

	const BULK_ACTIONS = array( 'approve', 'reject', 'snooze', 'undo', 'restore', 'delete', 'block', 'unblock', 'check', 'clear' );

	/**
	 * One action on many items (the screen sends them in chunks). "approve" re-checks each
	 * item first and skips the ones that changed meanwhile (they stay waiting).
	 *
	 * @return array<int, array{id:string, ok:bool, item?:array, error?:string, code?:string}>
	 */
	public static function bulk( string $action, array $ids ): array {
		@set_time_limit( 120 ); // phpcs:ignore
		$out = array();
		if ( 'approve' === $action && ! Brightfix_Consent::has( Brightfix_Consent::PLUGIN ) ) {
			$err = self::apply( '' ); // Same refusal (and message) as a single approve.
			foreach ( array_slice( array_values( array_unique( array_map( 'strval', $ids ) ) ), 0, 50 ) as $id ) {
				$out[] = array( 'id' => $id, 'ok' => false, 'code' => 'brightfix_consent', 'error' => $err->get_error_message() );
			}
			return $out;
		}
		foreach ( array_slice( array_values( array_unique( array_map( 'strval', $ids ) ) ), 0, 50 ) as $id ) {
			if ( ! preg_match( '/^p[a-z0-9]{6,20}$/', $id ) ) {
				continue;
			}
			// A comment clean-up runs in batches with its own progress: only from its card.
			if ( in_array( $action, array( 'approve', 'undo' ), true ) ) {
				$bp = self::get( $id );
				if ( $bp && 'comment_cleanup' === $bp['type'] ) {
					$out[] = array( 'id' => $id, 'ok' => false, 'code' => 'brightfix_own_card', 'error' => __( 'A comment clean-up runs on its own card (it shows its progress). Open it and use its button.', 'brightfix' ) );
					continue;
				}
			}
			if ( 'approve' === $action ) {
				$c = self::check( $id );
				if ( is_wp_error( $c ) || ! $c['ok'] ) {
					$why   = is_wp_error( $c ) ? $c->get_error_message() : implode( ' ', array_column( array_filter( $c['checks'], static fn( $x ) => 'bad' === $x['state'] ), 'text' ) );
					$out[] = array( 'id' => $id, 'ok' => false, 'code' => 'brightfix_check', 'error' => $why );
					continue;
				}
			}
			if ( 'check' === $action ) {
				// Read-only: is this still valid against the site as it is now?
				$c     = self::check( $id );
				$out[] = is_wp_error( $c ) ? array( 'id' => $id, 'ok' => false, 'error' => $c->get_error_message() ) : array( 'id' => $id, 'ok' => true, 'check' => $c );
				continue;
			}
			$r = match ( $action ) {
				'approve' => self::apply( $id ),
				'reject'  => self::reject( $id ),
				'snooze'  => self::snooze( $id, true ), // "Later all": stays pending, waits in Approvals.
				'undo'    => self::undo( $id ),
				'restore' => self::restore( $id ),
				'delete'  => self::remove( $id ),
				'block'   => self::block( $id ),
				'unblock' => self::unblock( $id ),
				'clear'   => self::clear( $id ),
				default   => new WP_Error( 'brightfix_bad', 'Unknown action.' ),
			};
			$out[] = is_wp_error( $r )
				? array( 'id' => $id, 'ok' => false, 'code' => $r->get_error_code(), 'error' => $r->get_error_message() )
				: array( 'id' => $id, 'ok' => true, 'item' => $r );
		}
		return $out;
	}

	public static function pending_count(): int {
		global $wpdb;
		$t = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- only the plugin's own table names, integers or placeholders it builds itself; no user input.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status = 'pending'", $t ) );
	}

	/* ------------------------------ actions ------------------------------ */

	public static function reject( string $id ) {
		if ( ! self::transition( $id, 'pending', 'rejected', array( 'approved_by' => get_current_user_id() ) ) ) {
			return new WP_Error( 'brightfix_state', __( 'This proposal is no longer pending.', 'brightfix' ), array( 'status' => 409 ) );
		}
		return self::view( self::get( $id ) );
	}

	public static function apply( string $id, bool $force = false, array $opts = array() ) {
		// Applying an AI-prepared change is part of the AI features: it needs the current Terms of
		// Use (like every AI request). Reject, undo, delete and the rest stay available.
		if ( ! Brightfix_Consent::has( Brightfix_Consent::PLUGIN ) ) {
			return new WP_Error( 'brightfix_consent', __( 'Nothing was changed. The Brightfix Terms of Use were updated or not accepted yet: accept them in Brightfix → Settings → Agreement, then approve again.', 'brightfix' ), array( 'status' => 403 ) );
		}
		$p = self::get( $id );
		if ( ! $p ) {
			return new WP_Error( 'brightfix_404', __( 'Proposal not found.', 'brightfix' ), array( 'status' => 404 ) );
		}
		if ( 'pending' !== $p['status'] ) {
			return new WP_Error( 'brightfix_state', __( 'This proposal is no longer pending.', 'brightfix' ), array( 'status' => 409 ) );
		}
		// Items already removed by hand are skipped; the rest is still checked for edits.
		if ( 'trash_posts' === $p['type'] ) {
			$p = self::without_gone( $p );
			if ( ! $p['args']['post_ids'] ) {
				return new WP_Error( 'brightfix_gone', __( 'All of these items are already in the Trash or deleted. Nothing to do.', 'brightfix' ), array( 'status' => 409 ) );
			}
		}
		if ( 'comment_status' === $p['type'] ) {
			$p = self::without_gone_comments( $p );
			if ( ! $p['args']['comment_ids'] ) {
				return new WP_Error( 'brightfix_gone', __( 'These comments were deleted. Nothing to do.', 'brightfix' ), array( 'status' => 409 ) );
			}
		}
		if ( 'seo_meta' === $p['type'] && ( $p['args']['keys']['plugin'] ?? '' ) !== Brightfix_Util::seo_keys()['plugin'] ) {
			return new WP_Error( 'brightfix_seo_changed', __( 'The SEO plugin changed since this was proposed. Ask the AI to propose it again.', 'brightfix' ), array( 'status' => 409 ) );
		}
		$cap = self::check_cap( $p );
		if ( is_wp_error( $cap ) ) {
			return $cap;
		}
		// Comment clean-ups run in batches (and may keep their rule): handled by the rules engine.
		if ( 'comment_cleanup' === $p['type'] ) {
			return Brightfix_Comment_Rules::start( $p, $opts );
		}

		// Never overwrite a field that holds several languages (checked again at apply time:
		// a multilingual plugin may have been switched on since the proposal was made).
		if ( in_array( $p['type'], array( 'post_update', 'seo_meta', 'image_alt', 'site_option' ), true ) && 'post_name' !== ( $p['args']['field'] ?? '' ) ) {
			$ml  = Brightfix_Lang::multilingual();
			$now = self::current_value( $p );
			if ( ( $ml && 'inline' === $ml['model'] ) || Brightfix_Lang::is_multi( $now ) || ( 'seo_meta' === $p['type'] && Brightfix_Lang::is_multi( (string) get_post_field( 'post_title', (int) ( $p['args']['post_id'] ?? 0 ), 'raw' ) ) ) ) {
				return new WP_Error( 'brightfix_multilang', Brightfix_Lang::multi_refusal(), array( 'status' => 409 ) );
			}
		}

		// Has the target changed since it was proposed?
		$current = self::current_value( $p );
		if ( null !== $current && Brightfix_Util::norm( $current ) !== Brightfix_Util::norm( $p['before'] ) ) {
			if ( ! $force ) {
				return new WP_Error(
					'brightfix_conflict',
					__( 'This item was changed after the edit was proposed. Applying now will overwrite those changes.', 'brightfix' ),
					array( 'status' => 409, 'current' => $current )
				);
			}
			$p['before'] = $current; // Undo must restore what was really there.
		}

		if ( ! self::transition( $id, 'pending', 'applying', array( 'approved_by' => get_current_user_id(), 'args' => (string) wp_json_encode( $p['args'] ), 'before_value' => (string) wp_json_encode( $p['before'] ), 'after_value' => (string) wp_json_encode( $p['after'] ), 'locked_at' => gmdate( 'Y-m-d H:i:s' ) ) ) ) {
			return new WP_Error( 'brightfix_state', __( 'This proposal is already being processed.', 'brightfix' ), array( 'status' => 409 ) );
		}
		try {
			$r = self::do_apply( $p );
		} catch ( \Throwable $e ) {
			$r = new WP_Error( 'brightfix_exception', $e->getMessage() );
		}
		if ( is_wp_error( $r ) ) {
			self::transition( $id, 'applying', 'failed', array( 'message' => $r->get_error_message() ) );
			return new WP_Error( $r->get_error_code(), $r->get_error_message(), array( 'status' => 400 ) );
		}
		self::transition( $id, 'applying', 'applied', array( 'applied_at' => gmdate( 'Y-m-d H:i:s' ), 'message' => (string) $r ) );
		return self::view( self::get( $id ) );
	}

	public static function undo( string $id, bool $force = false, array $opts = array() ) {
		$p = self::get( $id );
		if ( ! $p || 'applied' !== $p['status'] || ! $p['reversible'] ) {
			return new WP_Error( 'brightfix_state', __( 'This change cannot be undone.', 'brightfix' ), array( 'status' => 409 ) );
		}
		$cap = self::check_cap( $p );
		if ( is_wp_error( $cap ) ) {
			return $cap;
		}
		if ( 'comment_cleanup' === $p['type'] ) {
			return Brightfix_Comment_Rules::start_undo( $p, $opts );
		}
		$current = self::current_value( $p );
		if ( ! $force && null !== $current && Brightfix_Util::norm( $current ) !== Brightfix_Util::norm( $p['after'] ) ) {
			return new WP_Error( 'brightfix_conflict', __( 'This item was edited again after the change was applied. Undoing will overwrite those edits.', 'brightfix' ), array( 'status' => 409, 'current' => $current ) );
		}
		if ( ! self::transition( $id, 'applied', 'undoing', array( 'locked_at' => gmdate( 'Y-m-d H:i:s' ) ) ) ) {
			return new WP_Error( 'brightfix_state', __( 'This change is already being processed.', 'brightfix' ), array( 'status' => 409 ) );
		}
		try {
			$r = self::do_undo( $p );
		} catch ( \Throwable $e ) {
			$r = new WP_Error( 'brightfix_exception', $e->getMessage() );
		}
		if ( is_wp_error( $r ) ) {
			self::transition( $id, 'undoing', 'applied', array( 'message' => 'Undo failed: ' . $r->get_error_message() ) );
			return new WP_Error( $r->get_error_code(), $r->get_error_message(), array( 'status' => 400 ) );
		}
		self::transition( $id, 'undoing', 'undone', array( 'message' => 'Reverted.' ) );
		return self::view( self::get( $id ) );
	}

	/** Keep / hide a pending proposal in the chat ("Later"). It stays in the Approvals tab either way. */
	public static function snooze( string $id, bool $on ) {
		global $wpdb;
		$p = self::get( $id );
		if ( ! $p || 'pending' !== $p['status'] ) {
			return new WP_Error( 'brightfix_state', __( 'This proposal is no longer pending.', 'brightfix' ), array( 'status' => 409 ) );
		}
		$wpdb->update( self::table(), array( 'snoozed' => $on ? 1 : 0 ), array( 'id' => $id ) );
		return self::view( self::get( $id ) );
	}

	/** Drop trash targets that no longer exist or are already in the Trash. */
	private static function without_gone( array $p ): array {
		$keep   = array();
		$titles = array();
		$before = array();
		foreach ( array_values( (array) $p['args']['post_ids'] ) as $i => $pid ) {
			$st = (string) get_post_status( (int) $pid );
			if ( '' !== $st && 'trash' !== $st ) {
				$keep[]                   = (int) $pid;
				$titles[]                 = (string) ( $p['args']['titles'][ $i ] ?? '#' . $pid );
				$before[ (string) $pid ] = (string) ( ( (array) $p['before'] )[ (string) $pid ] ?? $st );
			}
		}
		$p['args']['post_ids'] = $keep;
		$p['args']['titles']   = $titles;
		$p['before']           = $before;
		$p['after']            = array_fill_keys( array_keys( $before ), 'trash' );
		return $p;
	}

	/**
	 * Re-check a proposal against the site as it is NOW, before applying it
	 * (proposals can wait for days). Read-only.
	 *
	 * @return array{ok:bool, checks:array, can_force:bool, current:mixed}|WP_Error
	 */
	public static function check( string $id ) {
		$p = self::get( $id );
		if ( ! $p ) {
			return new WP_Error( 'brightfix_404', __( 'Proposal not found.', 'brightfix' ), array( 'status' => 404 ) );
		}
		$checks = array();
		$add    = static function ( string $state, string $text ) use ( &$checks ) {
			$checks[] = array( 'state' => $state, 'text' => $text ); // ok | warn | bad
		};
		if ( 'pending' !== $p['status'] ) {
			/* translators: %s: status */
			$add( 'bad', sprintf( __( 'Already %s.', 'brightfix' ), $p['status'] ) );
			return array( 'ok' => false, 'checks' => $checks, 'can_force' => false, 'current' => null );
		}
		$all = count( (array) ( $p['args']['post_ids'] ?? $p['args']['comment_ids'] ?? array() ) );
		if ( 'trash_posts' === $p['type'] ) {
			$p = self::without_gone( $p );
		}
		if ( 'comment_status' === $p['type'] ) {
			$p = self::without_gone_comments( $p );
		}
		$age = time() - (int) strtotime( $p['created_at'] . ' UTC' );
		/* translators: %s: time, e.g. "2 days" */
		$add( 'ok', sprintf( __( 'Proposed %s ago.', 'brightfix' ), human_time_diff( time() - max( 1, $age ) ) ) );

		$cap = self::check_cap( $p );
		if ( is_wp_error( $cap ) ) {
			$add( 'bad', $cap->get_error_message() );
			return array( 'ok' => false, 'checks' => $checks, 'can_force' => false, 'current' => null );
		}

		$a       = $p['args'];
		$blocked = false;
		switch ( $p['type'] ) {
			case 'post_update':
			case 'seo_meta':
				$post = get_post( (int) $a['post_id'] );
				if ( ! $post || 'trash' === $post->post_status ) {
					$add( 'bad', __( 'The page/post no longer exists (or is in the Trash).', 'brightfix' ) );
					$blocked = true;
				} else {
					/* translators: 1: title, 2: ID */
					$add( 'ok', sprintf( __( '“%1$s” (#%2$d) still exists.', 'brightfix' ), Brightfix_Util::trunc( $post->post_title, 60 ), $post->ID ) );
				}
				if ( 'seo_meta' === $p['type'] ) {
					$was = (string) ( $a['keys']['plugin'] ?? '' );
					$now = Brightfix_Util::seo_keys();
					if ( $was !== $now['plugin'] || ! $now['writable'] ) {
						$add( 'bad', __( 'The SEO plugin changed since this was proposed. Ask the AI to propose it again.', 'brightfix' ) );
						$blocked = true;
					} else {
						/* translators: %s: SEO plugin */
						$add( 'ok', sprintf( __( 'Will be saved in %s.', 'brightfix' ), self::seo_label( $now['plugin'] ) ) );
					}
				}
				break;
			case 'image_alt':
				if ( ! get_post( (int) $a['attachment_id'] ) ) {
					$add( 'bad', __( 'The image no longer exists.', 'brightfix' ) );
					$blocked = true;
				}
				break;
			case 'trash_posts':
				$left = count( $p['args']['post_ids'] );
				if ( 0 === $left ) {
					$add( 'bad', __( 'All of these items are already in the Trash or deleted. Nothing to do.', 'brightfix' ) );
					$blocked = true;
				} elseif ( $left < $all ) {
					/* translators: 1: remaining, 2: total, 3: skipped */
					$add( 'warn', sprintf( __( '%1$d of %2$d items are still there; %3$d already removed will be skipped.', 'brightfix' ), $left, $all, $all - $left ) );
				} else {
					/* translators: %d: count */
					$add( 'ok', sprintf( __( 'All %d items are still there.', 'brightfix' ), $all ) );
				}
				break;
			case 'db_cleanup':
				$add( 'ok', __( 'Runs on the database as it is now.', 'brightfix' ) );
				break;
			case 'comment_cleanup':
				$blocked = ! Brightfix_Comment_Rules::check( $p, $add );
				break;
			case 'comment_status':
				$left = count( $p['args']['comment_ids'] );
				if ( 0 === $left ) {
					$add( 'bad', __( 'These comments were deleted. Nothing to do.', 'brightfix' ) );
					$blocked = true;
				} elseif ( $left < $all ) {
					/* translators: 1: remaining, 2: total, 3: skipped */
					$add( 'warn', sprintf( __( '%1$d of %2$d comments are still there; %3$d deleted since will be skipped.', 'brightfix' ), $left, $all, $all - $left ) );
				} else {
					/* translators: %d: count */
					$add( 'ok', sprintf( __( 'All %d comments are still there.', 'brightfix' ), $all ) );
				}
				break;
		}

		$current = null;
		if ( ! $blocked ) {
			$current = self::current_value( $p );
			if ( null === $current ) {
				// Nothing to compare (e.g. clean-up).
			} elseif ( Brightfix_Util::norm( $current ) === Brightfix_Util::norm( $p['before'] ) ) {
				$add( 'ok', __( 'Not edited since it was proposed.', 'brightfix' ) );
			} else {
				$add( 'bad', __( 'Edited since it was proposed: applying would overwrite the newer value.', 'brightfix' ) );
				return array( 'ok' => false, 'checks' => $checks, 'can_force' => true, 'current' => $current );
			}
		}
		return array( 'ok' => ! $blocked, 'checks' => $checks, 'can_force' => false, 'current' => $current );
	}

	private static function seo_label( string $plugin ): string {
		return match ( $plugin ) {
			'yoast'    => 'Yoast SEO',
			'aioseo'   => 'All in One SEO',
			'rankmath' => 'Rank Math',
			'seopress' => 'SEOPress',
			'tsf'      => 'The SEO Framework',
			default    => __( 'this plugin\'s own SEO fields', 'brightfix' ),
		};
	}

	/* ------------------------------ internals ------------------------------ */

	private static function check_cap( array $p ) {
		$a  = $p['args'];
		$ok = match ( $p['type'] ) {
			'post_update', 'seo_meta' => current_user_can( 'edit_post', (int) ( $a['post_id'] ?? 0 ) ),
			'trash_posts'             => (bool) array_product( array_map( static fn( $id ) => current_user_can( 'delete_post', (int) $id ) ? 1 : 0, (array) ( $a['post_ids'] ?? array( 0 ) ) ) ),
			'image_alt'               => current_user_can( 'edit_post', (int) ( $a['attachment_id'] ?? 0 ) ),
			'comment_cleanup'         => current_user_can( 'moderate_comments' ),
			'comment_status'          => current_user_can( 'moderate_comments' ) && (bool) array_product( array_map( static fn( $id ) => ( ! get_comment( (int) $id ) || current_user_can( 'edit_comment', (int) $id ) ) ? 1 : 0, (array) ( $a['comment_ids'] ?? array( 0 ) ) ) ),
			default                   => current_user_can( 'manage_options' ),
		};
		return $ok ? true : new WP_Error( 'brightfix_cap', __( 'You are not allowed to make this change.', 'brightfix' ), array( 'status' => 403 ) );
	}

	/** Current live value of the target, in the same shape as before/after. Null = not comparable. */
	private static function current_value( array $p ) {
		$a = $p['args'];
		switch ( $p['type'] ) {
			case 'post_update':
				$post = get_post( (int) $a['post_id'] );
				return $post ? (string) $post->{$a['field']} : '';
			case 'seo_meta':
				$now = Brightfix_SEO_Store::get( (int) $a['post_id'], $a['keys'] );
				return array_intersect_key( $now, array_filter( array( 'seo_title' => isset( $a['seo_title'] ), 'meta_description' => isset( $a['meta_description'] ) ) ) );
			case 'image_alt':
				return (string) get_post_meta( (int) $a['attachment_id'], '_wp_attachment_image_alt', true );
			case 'site_option':
				return (string) get_option( $a['option'] );
			case 'trash_posts':
				$out = array();
				foreach ( (array) $a['post_ids'] as $id ) {
					$out[ (string) $id ] = (string) get_post_status( (int) $id );
				}
				return $out;
			case 'comment_status':
				$out = array();
				foreach ( (array) $a['comment_ids'] as $id ) {
					$out[ (string) $id ] = (string) wp_get_comment_status( (int) $id );
				}
				return $out;
		}
		return null;
	}

	private static function do_apply( array $p ) {
		$a = $p['args'];
		switch ( $p['type'] ) {
			case 'post_update':
				$id   = (int) $a['post_id'];
				$post = get_post( $id );
				if ( ! $post ) {
					return new WP_Error( 'brightfix_gone', 'The post no longer exists.' );
				}
				if ( 'post_name' === $a['field'] && is_post_type_hierarchical( $post->post_type ) ) {
					return new WP_Error( 'brightfix_slug', 'Slug changes are disabled for pages: WordPress does not redirect old page URLs.' );
				}
				$r = self::update_post_field( $id, (string) $a['field'], (string) $a['value'] );
				if ( is_wp_error( $r ) ) {
					return $r;
				}
				return 'post_name' === $a['field'] ? 'Slug updated. WordPress will redirect the old URL.' : 'Updated.';

			case 'seo_meta':
				if ( ! get_post( (int) $a['post_id'] ) ) {
					return new WP_Error( 'brightfix_gone', 'The post no longer exists.' );
				}
				$r = Brightfix_SEO_Store::set( (int) $a['post_id'], array_intersect_key( $a, array( 'seo_title' => 1, 'meta_description' => 1 ) ), $a['keys'] );
				return is_wp_error( $r ) ? $r : 'SEO meta saved.';

			case 'image_alt':
				update_post_meta( (int) $a['attachment_id'], '_wp_attachment_image_alt', wp_slash( $a['alt_text'] ) );
				return 'Alt text saved.';

			case 'site_option':
				if ( ! in_array( $a['option'], array( 'blogname', 'blogdescription' ), true ) ) {
					return new WP_Error( 'brightfix_opt', 'Option not allowed.' );
				}
				update_option( $a['option'], $a['value'] );
				return 'Option updated.';

			case 'db_cleanup':
				return self::cleanup( (string) $a['task'] );

			case 'trash_posts':
				$done = 0;
				foreach ( (array) $a['post_ids'] as $id ) {
					if ( wp_trash_post( (int) $id ) ) {
						$done++;
					}
				}
				return sprintf( 'Moved %d item(s) to the Trash. Undo restores them.', $done );

			case 'comment_status':
				$done = 0;
				foreach ( (array) $a['comment_ids'] as $id ) {
					if ( self::set_comment_status( (int) $id, (string) ( Brightfix_Tools::COMMENT_ACTIONS[ $a['action'] ] ?? '' ) ) ) {
						$done++;
					}
				}
				$what = array( 'spam' => 'Marked %d comment(s) as spam.', 'trash' => 'Moved %d comment(s) to the Trash.', 'unapprove' => 'Unapproved %d comment(s).', 'approve' => 'Approved %d comment(s).' )[ $a['action'] ] ?? 'Updated %d comment(s).';
				return sprintf( $what, $done ) . ' Undo puts them back.';
		}
		return new WP_Error( 'brightfix_type', 'Unknown proposal type.' );
	}

	private static function do_undo( array $p ) {
		$a = $p['args'];
		$b = $p['before'];
		switch ( $p['type'] ) {
			case 'post_update':
				$r = self::update_post_field( (int) $a['post_id'], (string) $a['field'], (string) $b );
				return is_wp_error( $r ) ? $r : true;

			case 'seo_meta':
				$old = array();
				foreach ( array( 'seo_title', 'meta_description' ) as $f ) {
					if ( isset( $a[ $f ] ) ) {
						$old[ $f ] = (string) ( $b[ $f ] ?? '' );
					}
				}
				return Brightfix_SEO_Store::set( (int) $a['post_id'], $old, $a['keys'] );

			case 'image_alt':
				$id = (int) $a['attachment_id'];
				if ( '' === (string) $b ) {
					delete_post_meta( $id, '_wp_attachment_image_alt' );
				} else {
					update_post_meta( $id, '_wp_attachment_image_alt', wp_slash( (string) $b ) );
				}
				return true;

			case 'site_option':
				update_option( $a['option'], (string) $b );
				return true;

			case 'trash_posts':
				// Restore each post with the status it had before (WordPress would default to draft).
				foreach ( (array) $a['post_ids'] as $id ) {
					$prev = (string) ( $b[ (string) $id ] ?? 'draft' );
					$keep = static fn() => $prev;
					add_filter( 'wp_untrash_post_status', $keep, 99 );
					wp_untrash_post( (int) $id );
					remove_filter( 'wp_untrash_post_status', $keep, 99 );
				}
				return true;

			case 'comment_status':
				foreach ( (array) $a['comment_ids'] as $id ) {
					if ( get_comment( (int) $id ) ) {
						self::set_comment_status( (int) $id, (string) ( $b[ (string) $id ] ?? 'unapproved' ) );
					}
				}
				return true;
		}
		return new WP_Error( 'brightfix_type', 'This change type cannot be undone.' );
	}

	/**
	 * Move a comment to a status (approved | unapproved | spam | trash) through WordPress's own
	 * functions, so anti-spam plugins (Akismet, Antispam Bee) learn from it and counts stay right.
	 */
	public static function set_comment_status( int $id, string $to ): bool {
		$c = get_comment( $id );
		if ( ! $c ) {
			return false;
		}
		$now = (string) wp_get_comment_status( $c );
		if ( $now === $to ) {
			return true;
		}
		// Leave spam / trash first, the way WordPress does it (restores its own bookkeeping).
		if ( 'spam' === $now && 'trash' !== $to ) {
			wp_unspam_comment( $id );
		} elseif ( 'trash' === $now && 'spam' !== $to ) {
			wp_untrash_comment( $id );
		}
		switch ( $to ) {
			case 'spam':
				return (bool) wp_spam_comment( $id );
			case 'trash':
				return (bool) wp_trash_comment( $id );
			case 'approved':
				return (string) wp_get_comment_status( $id ) === 'approved' || (bool) wp_set_comment_status( $id, 'approve' );
			case 'unapproved':
				return (string) wp_get_comment_status( $id ) === 'unapproved' || (bool) wp_set_comment_status( $id, 'hold' );
		}
		return false;
	}

	/** Comments deleted since the proposal are left out. */
	private static function without_gone_comments( array $p ): array {
		$keep                     = array_values( array_filter( (array) ( $p['args']['comment_ids'] ?? array() ), static fn( $id ) => (bool) get_comment( (int) $id ) ) );
		$p['args']['comment_ids'] = $keep;
		$p['before']              = array_intersect_key( (array) $p['before'], array_flip( array_map( 'strval', $keep ) ) );
		$p['after']               = array_intersect_key( (array) $p['after'], array_flip( array_map( 'strval', $keep ) ) );
		return $p;
	}

	/**
	 * Update one field through wp_update_post (so caches, SEO plugins and page-cache
	 * purges see the change) WITHOUT re-filtering the untouched post_content: when the
	 * approver lacks unfiltered_html (e.g. multisite admins), kses would otherwise strip
	 * iframes/embeds/scripts from the body. The changed field is already sanitised.
	 */
	private static function update_post_field( int $id, string $field, string $value ) {
		if ( ! in_array( $field, array( 'post_title', 'post_excerpt', 'post_name' ), true ) ) {
			return new WP_Error( 'brightfix_field', 'Field not allowed.' );
		}
		$kses = false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		if ( $kses ) {
			kses_remove_filters();
		}
		try {
			$r = wp_update_post( wp_slash( array( 'ID' => $id, $field => $value ) ), true );
		} finally {
			if ( $kses ) {
				kses_init_filters();
			}
		}
		return $r;
	}

	/* ------------------------------ DB cleanup ------------------------------ */

	public static function cleanup_tasks(): array {
		return array(
			'expired_transients' => 'Delete expired transients',
			'post_revisions'     => 'Delete post revisions older than 30 days',
			'auto_drafts'        => 'Delete auto-drafts older than 7 days',
			'trashed_posts'      => 'Permanently delete posts in the trash older than 30 days',
			'spam_comments'      => 'Permanently delete spam comments',
			'orphaned_postmeta'  => 'Delete orphaned postmeta rows',
		);
	}

	/**
	 * Plain-language explanation of each clean-up, and how careful to be:
	 * 'low' = safe leftovers (nothing you'd miss), 'check' = removes something you might want back.
	 */
	public static function cleanup_info( string $task ): array {
		$info = array(
			'expired_transients' => array( 'low', __( 'Transients are temporary copies of data that plugins keep in the database so pages load faster, like a cache, each with an expiry date. Expired ones are leftovers WordPress no longer uses. Deleting them is safe: anything still needed is simply rebuilt. It just can\'t be undone.', 'brightfix' ) ),
			'post_revisions'     => array( 'check', __( 'Revisions are the older saved versions of your posts and pages. This deletes versions older than 30 days. Your current content stays exactly as it is, but you can no longer go back to those older versions.', 'brightfix' ) ),
			'auto_drafts'        => array( 'low', __( 'Auto-drafts are empty drafts WordPress creates when someone starts a new post and leaves without saving. Only ones older than 7 days are deleted. Nothing you wrote is affected.', 'brightfix' ) ),
			'trashed_posts'      => array( 'check', __( 'Posts and pages that have been in the Trash for more than 30 days are deleted for good. After this they can\'t be restored from the Trash.', 'brightfix' ) ),
			'spam_comments'      => array( 'low', __( 'Comments already marked as spam are deleted for good. Approved and pending comments are not touched.', 'brightfix' ) ),
			'orphaned_postmeta'  => array( 'low', __( 'Leftover data rows that belonged to posts which no longer exist. Nothing on your site uses them.', 'brightfix' ) ),
		);
		$i = $info[ $task ] ?? array( 'check', '' );
		return array( 'risk' => $i[0], 'explain' => $i[1] );
	}

	private static function cleanup( string $task ) {
		global $wpdb;
		@set_time_limit( 120 ); // phpcs:ignore
		$deadline = microtime( true ) + 20; // Keep each run short; it can be re-run.
		$n        = 0;
		$cut      = static fn( int $days ) => gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );

		switch ( $task ) {
			case 'expired_transients':
				$n = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value < %d", $wpdb->esc_like( '_transient_timeout_' ) . '%', time() ) );
				delete_expired_transients( true );
				break;

			case 'post_revisions':
				$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'revision' AND post_modified_gmt < %s LIMIT 2000", $cut( 30 ) ) );
				foreach ( $ids as $rid ) {
					if ( microtime( true ) > $deadline ) {
						break;
					}
					if ( wp_delete_post_revision( (int) $rid ) ) {
						$n++;
					}
				}
				break;

			case 'auto_drafts':
				$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'auto-draft' AND post_modified_gmt < %s LIMIT 2000", $cut( 7 ) ) );
				foreach ( $ids as $rid ) {
					if ( microtime( true ) > $deadline ) {
						break;
					}
					if ( wp_delete_post( (int) $rid, true ) ) {
						$n++;
					}
				}
				break;

			case 'trashed_posts':
				$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'trash' AND post_modified_gmt < %s LIMIT 1000", $cut( 30 ) ) );
				foreach ( $ids as $rid ) {
					if ( microtime( true ) > $deadline ) {
						break;
					}
					if ( wp_delete_post( (int) $rid, true ) ) {
						$n++;
					}
				}
				break;

			case 'spam_comments':
				$ids = $wpdb->get_col( "SELECT comment_ID FROM {$wpdb->comments} WHERE comment_approved = 'spam' LIMIT 2000" );
				foreach ( $ids as $cid ) {
					if ( microtime( true ) > $deadline ) {
						break;
					}
					if ( wp_delete_comment( (int) $cid, true ) ) {
						$n++;
					}
				}
				break;

			case 'orphaned_postmeta':
				do {
					$ids = array_map( 'intval', (array) $wpdb->get_col( "SELECT pm.meta_id FROM {$wpdb->postmeta} pm LEFT JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE p.ID IS NULL LIMIT 2000" ) );
					if ( $ids ) {
						$ph = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
						// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $ph is only "%d,%d,…" built just above.
						$n += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE meta_id IN ($ph)", array_merge( array( $wpdb->postmeta ), $ids ) ) );
					}
				} while ( $ids && microtime( true ) < $deadline );
				// No cache flush needed: orphaned rows belong to posts that no longer exist.
				break;

			default:
				return new WP_Error( 'brightfix_task', 'Unknown cleanup task.' );
		}
		delete_transient( 'brightfix_db_stats' );
		delete_transient( Brightfix_Audit::CACHE_KEY );
		return sprintf( 'Cleanup done (%d items removed). Run it again if more remain.', $n );
	}
}
