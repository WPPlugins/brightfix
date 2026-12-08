<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables (create, upgrade, import, clear); admin-only and must always be fresh, so no object cache.

/**
 * Creates / upgrades the proposals table. Runs on activation, when a new multisite
 * site is created, and lazily when an authorised user opens wp-admin (covers sites
 * that existed before a network activation, and manual file uploads).
 */
final class Brightfix_Install {

	const DB_VERSION = '5';
	const DB_OPT     = 'brightfix_db_version';

	/** Set once the data of a previous name was imported (value: time; see LEGACY_FROM_OPT for which). */
	const LEGACY_OPT      = 'brightfix_legacy_imported';
	const LEGACY_FROM_OPT = 'brightfix_legacy_from';

	/**
	 * The plugin's previous names, newest first: option/table prefix => name.
	 * "OkayAgent" (2.0–2.4) and "AI Site Assistant" (1.x). Only the newest one found is imported.
	 */
	const LEGACY_PREFIXES = array(
		'okayagent' => 'OkayAgent',
		'csa'       => 'AI Site Assistant',
	);

	/** Option names (after the prefix) copied from a previous name. Old data is copied, never deleted. */
	const LEGACY_OPTIONS = array( 'settings', 'usage', 'proposals', 'models_last', 'models_last_gemini', 'gemini_unavailable', 'busy_models', 'last_audit', 'audit_sent', 'audit_seen', 'consent' );

	/** Table names (after the prefix) copied from a previous name. */
	const LEGACY_TABLES = array( 'proposals', 'threads', 'suggestions' );

	/** The previous name whose data waits to be imported (its prefix), or '' if none / already done. */
	public static function legacy_source(): string {
		if ( false !== get_option( self::LEGACY_OPT, false ) ) {
			return '';
		}
		foreach ( array_keys( self::LEGACY_PREFIXES ) as $p ) {
			if ( false !== get_option( $p . '_settings', false ) ) {
				return $p;
			}
		}
		return '';
	}

	public static function init(): void {
		add_action( 'admin_init', array( __CLASS__, 'maybe_upgrade_admin' ) );
		add_action( 'wp_initialize_site', array( __CLASS__, 'on_new_site' ), 20 );
		add_action( 'brightfix_daily', array( 'Brightfix_Threads', 'purge_expired' ) );
		// Retention shortened (or "Don't save chats"): apply it right away.
		add_action( 'update_option_' . Brightfix_Settings::OPT, static fn() => Brightfix_Threads::purge_expired() );
	}

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'brightfix_proposals';
	}

	public static function threads_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'brightfix_threads';
	}

	const CLEAR_PARTS = array( 'chats', 'approvals', 'suggestions', 'audit', 'rules' );

	/**
	 * Settings → Danger zone → "Clear assistant data": empties the chosen tabs and keeps the
	 * settings, API keys and usage. Changes already applied to the site stay.
	 *
	 * @return array<string,int> rows removed per part
	 */
	public static function clear_data( array $parts ): array {
		global $wpdb;
		$parts = array_values( array_intersect( self::CLEAR_PARTS, $parts ) );
		$out   = array();
		$sup   = $wpdb->suppress_errors( true );
		foreach ( $parts as $p ) {
			switch ( $p ) {
				case 'chats':
					$out[ $p ] = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i', self::threads_table() ) ); // phpcs:ignore WordPress.DB.PreparedSQL
					break;
				case 'approvals':
					$out[ $p ] = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i', self::table() ) ); // phpcs:ignore WordPress.DB.PreparedSQL
					delete_option( 'brightfix_proposals' );
					// Clean-ups can't be undone without their approval: drop their notes on comments.
					delete_metadata( 'comment', 0, Brightfix_Comment_Rules::META_CLEANUP, '', true );
					delete_metadata( 'comment', 0, Brightfix_Comment_Rules::META_PREV, '', true );
					break;
				case 'rules':
					// Saved comment rules. Comments they caught stay where they are.
					$out[ $p ] = count( Brightfix_Comment_Rules::all() );
					delete_option( Brightfix_Comment_Rules::OPT );
					delete_metadata( 'comment', 0, Brightfix_Comment_Rules::META_RULE, '', true );
					delete_metadata( 'comment', 0, Brightfix_Comment_Rules::META_RPREV, '', true );
					break;
				case 'suggestions':
					$out[ $p ] = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Brightfix_Suggestions::table() ) ); // phpcs:ignore WordPress.DB.PreparedSQL
					delete_metadata( 'user', 0, 'brightfix_later', '', true );
					break;
				case 'audit':
					$out[ $p ] = (int) ( false !== get_option( Brightfix_REST::LAST_AUDIT ) );
					foreach ( array( Brightfix_REST::LAST_AUDIT, Brightfix_REST::AUDIT_SENT, Brightfix_REST::AUDIT_SEEN ) as $o ) {
						delete_option( $o );
					}
					delete_transient( Brightfix_Audit::CACHE_KEY );
					delete_transient( 'brightfix_db_stats' );
					break;
			}
		}
		$wpdb->suppress_errors( $sup );
		return $out;
	}

	/**
	 * Settings → Danger zone → "Reset plugin": back to a fresh install. Deletes the plugin's
	 * tables, options, transients and per-user data, then installs again. Content the user
	 * approved on the site (SEO meta, alt text, trashed posts…) is not touched.
	 */
	public static function reset(): void {
		global $wpdb;
		foreach ( array( self::table(), self::threads_table(), Brightfix_Suggestions::table() ) as $t ) {
			$wpdb->query( $wpdb->prepare( "DROP TABLE IF EXISTS %i", $t ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery -- Reset drops the plugin's own tables.
		}
		foreach ( array( Brightfix_Settings::OPT, 'brightfix_usage', self::DB_OPT, 'brightfix_proposals', Brightfix_API::MODELS_OPT, Brightfix_API::MODELS_OPT . '_gemini', 'brightfix_gemini_unavailable', Brightfix_API::BUSY_OPT, Brightfix_REST::LAST_AUDIT, Brightfix_REST::AUDIT_SENT, Brightfix_REST::AUDIT_SEEN, Brightfix_Consent::OPT ) as $opt ) {
			delete_option( $opt );
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_brightfix_' ) . '%', $wpdb->esc_like( '_transient_timeout_brightfix_' ) . '%' ) );
		delete_metadata( 'user', 0, 'brightfix_later', '', true );
		delete_metadata( 'user', 0, Brightfix_Donate::META, '', true );
		delete_option( Brightfix_Donate::INSTALLED_OPT );
		Brightfix_Comment_Rules::remove_all();
		wp_cache_flush();
		wp_clear_scheduled_hook( 'brightfix_daily' );
		self::install();
	}

	/** Network activation does NOT loop over every site (that can time out); sites install lazily. */
	public static function activate( $network_wide = false ): void {
		self::install();
	}

	public static function on_new_site( $site ): void {
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( ! is_object( $site ) || empty( $site->blog_id ) || ! is_plugin_active_for_network( plugin_basename( BRIGHTFIX_FILE ) ) ) {
			return;
		}
		switch_to_blog( (int) $site->blog_id );
		self::install();
		restore_current_blog();
	}

	/** Cheap: brightfix_db_version is autoloaded, so this is a cache hit on normal requests. */
	public static function maybe_upgrade_admin(): void {
		if ( wp_doing_ajax() || wp_doing_cron() || ! Brightfix_Util::can() ) {
			return;
		}
		self::maybe_upgrade();
	}

	public static function maybe_upgrade(): void {
		if ( self::DB_VERSION !== get_option( self::DB_OPT ) ) {
			self::install();
		}
	}

	/**
	 * One-time import from a previous name: settings (encrypted keys stay valid: the key
	 * derivation never changed), usage, audit, agreement records. Only into empty new options.
	 */
	private static function import_legacy_options( string $from ): void {
		foreach ( self::LEGACY_OPTIONS as $suffix ) {
			$old = $from . '_' . $suffix;
			$new = 'brightfix_' . $suffix;
			$v   = get_option( $old, null );
			if ( null === $v || false !== get_option( $new, false ) ) {
				continue;
			}
			if ( Brightfix_Settings::OPT === $new && is_array( $v ) ) {
				Brightfix_Settings::import( $v );
			} else {
				add_option( $new, $v, '', false );
			}
		}
	}

	/** Copies rows of the old tables into the new (still empty) ones. */
	private static function import_legacy_tables( string $from ): int {
		global $wpdb;
		$n   = 0;
		$sup = $wpdb->suppress_errors( true );
		foreach ( self::LEGACY_TABLES as $suffix ) {
			$src = $wpdb->prefix . $from . '_' . $suffix;
			$to  = $wpdb->prefix . 'brightfix_' . $suffix;
			if ( null === $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i", $src ) ) || 0 < (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i", $to ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL
				continue;
			}
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i", $src ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL
				$n += (int) $wpdb->insert( $to, $row );
			}
		}
		if ( 'okayagent' === $from ) {
			// Proposals remember where SEO values are stored ("okayagent" / _okayagent_seo_*).
			// Both names have 9 letters, so this is safe inside serialized data.
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET args = REPLACE(args, %s, %s), before_value = REPLACE(before_value, %s, %s), after_value = REPLACE(after_value, %s, %s)', self::table(), 'okayagent', 'brightfix', '_okayagent_seo_', '_brightfix_seo_', '_okayagent_seo_', '_brightfix_seo_' ) );
			// SEO titles/descriptions approved on sites without an SEO plugin: keep them on the public site.
			foreach ( array( 'title', 'desc' ) as $k ) {
				$n += (int) $wpdb->query(
					$wpdb->prepare(
						"INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) SELECT o.post_id, %s, o.meta_value FROM {$wpdb->postmeta} o WHERE o.meta_key = %s AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} n WHERE n.post_id = o.post_id AND n.meta_key = %s)", // phpcs:ignore WordPress.DB.PreparedSQL
						'_brightfix_seo_' . $k,
						'_okayagent_seo_' . $k,
						'_brightfix_seo_' . $k
					)
				);
			}
		}
		$wpdb->suppress_errors( $sup );
		return $n;
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$legacy = self::legacy_source();
		if ( '' !== $legacy ) {
			self::import_legacy_options( $legacy );
		}

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$table} (
  id varchar(20) NOT NULL,
  type varchar(32) NOT NULL,
  target_key varchar(191) NOT NULL,
  status varchar(16) NOT NULL DEFAULT 'pending',
  args longtext NOT NULL,
  label text NOT NULL,
  reason text NOT NULL,
  before_value longtext NOT NULL,
  after_value longtext NOT NULL,
  reversible tinyint(1) NOT NULL DEFAULT 1,
  message text NOT NULL,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  approved_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  applied_at datetime NULL DEFAULT NULL,
  locked_at datetime NULL DEFAULT NULL,
  thread_id varchar(20) NOT NULL DEFAULT '',
  snoozed tinyint(1) NOT NULL DEFAULT 0,
  history longtext NULL,
  PRIMARY KEY  (id),
  KEY status (status),
  KEY target_key (target_key)
) {$charset};"
		);
		$threads = self::threads_table();
		dbDelta(
			"CREATE TABLE {$threads} (
  id varchar(20) NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  title varchar(191) NOT NULL DEFAULT '',
  messages longtext NOT NULL,
  display longtext NOT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY user_updated (user_id,updated_at)
) {$charset};"
		);
		$sugg = Brightfix_Suggestions::table();
		dbDelta(
			"CREATE TABLE {$sugg} (
  id varchar(20) NOT NULL,
  skey varchar(64) NOT NULL DEFAULT '',
  kind varchar(10) NOT NULL DEFAULT 'manual',
  priority varchar(10) NOT NULL DEFAULT 'medium',
  title varchar(255) NOT NULL DEFAULT '',
  detail longtext NOT NULL,
  post_ids text NOT NULL,
  fix_prompt text NOT NULL,
  steps longtext NOT NULL,
  status varchar(12) NOT NULL DEFAULT 'open',
  thread_id varchar(20) NOT NULL DEFAULT '',
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  seen int(11) NOT NULL DEFAULT 1,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  asked_at datetime NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY status (status),
  KEY skey (skey)
) {$charset};"
		);
		if ( ! wp_next_scheduled( 'brightfix_daily' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'brightfix_daily' );
		}

		// Pre-create the settings option (not autoloaded: it's never needed on the front end)
		// so the first Settings save is an update, not an add.
		if ( false === get_option( Brightfix_Settings::OPT, false ) ) {
			add_option( Brightfix_Settings::OPT, Brightfix_Settings::defaults(), '', false );
		}

		// Only record the version if the table really exists, so a failed install is retried.
		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- only the plugin's own table names, integers or placeholders it builds itself; no user input.
		$ok       = null !== $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i", $table ) ) && null !== $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i", $threads ) ) && null !== $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(thread_id) FROM %i", $table ) ) && null !== $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i", $sugg ) );
		$wpdb->suppress_errors( $suppress );
		if ( $ok ) {
			update_option( self::DB_OPT, self::DB_VERSION, true );
			if ( '' !== $legacy ) {
				self::import_legacy_tables( $legacy );
				update_option( self::LEGACY_OPT, time(), false ); // Never again (not even after Reset).
				update_option( self::LEGACY_FROM_OPT, $legacy, false );
			}
			Brightfix_Suggestions::migrate_later(); // ⏱ Later steps from v1.6–1.7 (user meta) → Suggestions.
		} else {
			Brightfix_Util::log( 'Brightfix: could not create table ' . $table . ': ' . $wpdb->last_error );
		}
	}
}
