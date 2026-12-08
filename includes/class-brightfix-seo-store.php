<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- SEO plugin storage (All in One SEO's table, post meta) for lookups WordPress has no API for; admin-only.

/**
 * Reads and writes the SEO title / meta description wherever the active SEO plugin keeps them:
 * - Yoast, Rank Math, SEOPress, The SEO Framework, or none: post meta.
 * - All in One SEO (AIOSEO): its own {prefix}aioseo_posts table, written through AIOSEO's
 *   own API (so its sanitising, hooks and caches run), verified, with a direct-table fallback.
 */
final class Brightfix_SEO_Store {

	const AIOSEO_MODEL = '\AIOSEO\Plugin\Common\Models\Post';

	public static function aioseo_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'aioseo_posts';
	}

	/** AIOSEO is active and its posts table exists. */
	public static function aioseo_ready(): bool {
		static $ok = null;
		if ( null !== $ok ) {
			return $ok;
		}
		if ( ! defined( 'AIOSEO_VERSION' ) ) {
			return $ok = false;
		}
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		$exists   = null !== $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', self::aioseo_table() ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$wpdb->suppress_errors( $suppress );
		return $ok = $exists;
	}

	private static function plugin_of( ?array $keys ): string {
		$keys = $keys ?: Brightfix_Util::seo_keys();
		return (string) ( $keys['plugin'] ?? '' );
	}

	/** @return array{seo_title:string, meta_description:string} */
	public static function get( int $post_id, ?array $keys = null ): array {
		$keys = $keys ?: Brightfix_Util::seo_keys();
		if ( 'aioseo' === self::plugin_of( $keys ) && self::aioseo_ready() ) {
			global $wpdb;
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT title, description FROM %i WHERE post_id = %d', self::aioseo_table(), $post_id ), ARRAY_A );
			return array(
				'seo_title'        => (string) ( $row['title'] ?? '' ),
				'meta_description' => (string) ( $row['description'] ?? '' ),
			);
		}
		return array(
			'seo_title'        => (string) get_post_meta( $post_id, $keys['title'], true ),
			'meta_description' => (string) get_post_meta( $post_id, $keys['desc'], true ),
		);
	}

	/**
	 * Write the given fields ('seo_title' / 'meta_description'). An empty string clears the
	 * field (the SEO plugin then falls back to its template).
	 *
	 * @return true|WP_Error
	 */
	public static function set( int $post_id, array $vals, ?array $keys = null ) {
		$keys = $keys ?: Brightfix_Util::seo_keys();
		$vals = array_intersect_key( $vals, array( 'seo_title' => 1, 'meta_description' => 1 ) );
		if ( ! $vals ) {
			return true;
		}
		$r = 'aioseo' === self::plugin_of( $keys ) ? self::set_aioseo( $post_id, $vals ) : self::set_meta( $post_id, $vals, $keys );
		if ( ! is_wp_error( $r ) ) {
			self::refresh( $post_id, self::plugin_of( $keys ) );
		}
		return $r;
	}

	private static function set_meta( int $post_id, array $vals, array $keys ) {
		foreach ( array( 'seo_title' => 'title', 'meta_description' => 'desc' ) as $field => $slot ) {
			if ( ! array_key_exists( $field, $vals ) ) {
				continue;
			}
			$v = (string) $vals[ $field ];
			if ( '' === $v ) {
				delete_post_meta( $post_id, $keys[ $slot ] );
			} else {
				update_post_meta( $post_id, $keys[ $slot ], wp_slash( $v ) );
			}
		}
		return true;
	}

	private static function set_aioseo( int $post_id, array $vals ) {
		if ( ! self::aioseo_ready() ) {
			return new WP_Error( 'brightfix_aioseo', 'All in One SEO is not active or its data table is missing.' );
		}
		$data = array();
		if ( array_key_exists( 'seo_title', $vals ) ) {
			$data['title'] = (string) $vals['seo_title'];
		}
		if ( array_key_exists( 'meta_description', $vals ) ) {
			$data['description'] = (string) $vals['meta_description'];
		}

		// 1) AIOSEO's own API: runs its sanitising, post-meta sync and "aioseo_insert_post" hooks.
		$model = self::AIOSEO_MODEL;
		if ( function_exists( 'aioseo' ) && class_exists( $model ) && method_exists( $model, 'savePost' ) ) {
			ob_start(); // A DB error inside AIOSEO may print HTML when WP_DEBUG is on.
			try {
				$model::savePost( $post_id, $data );
			} catch ( \Throwable $e ) {
				Brightfix_Util::log( 'Brightfix: AIOSEO savePost failed: ' . $e->getMessage() );
			}
			ob_end_clean();
			if ( self::matches( $post_id, $vals ) ) {
				return true;
			}
		}

		// 2) Fallback (AIOSEO internals changed, or its save failed): write the row directly.
		global $wpdb;
		$t   = self::aioseo_table();
		$now = gmdate( 'Y-m-d H:i:s' );
		$row = array_map( static fn( $v ) => '' === $v ? null : $v, $data );
		$row['updated'] = $now;
		$exists = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE post_id = %d", $t, $post_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$ok     = $exists
			? false !== $wpdb->update( $t, $row, array( 'post_id' => $post_id ) )
			: (bool) $wpdb->insert( $t, $row + array( 'post_id' => $post_id, 'created' => $now ) );
		// AIOSEO mirrors these to post meta (used by multilingual plugins).
		if ( isset( $data['title'] ) ) {
			update_post_meta( $post_id, '_aioseo_title', wp_slash( $data['title'] ) );
		}
		if ( isset( $data['description'] ) ) {
			update_post_meta( $post_id, '_aioseo_description', wp_slash( $data['description'] ) );
		}
		if ( ! $ok || ! self::matches( $post_id, $vals ) ) {
			return new WP_Error( 'brightfix_aioseo', 'All in One SEO did not save the change' . ( $wpdb->last_error ? ': ' . $wpdb->last_error : '.' ) );
		}
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- fires a hook owned by WordPress core or another plugin, on purpose.
		do_action( 'aioseo_insert_post', $post_id );
		return true;
	}

	private static function matches( int $post_id, array $vals ): bool {
		$now = self::get( $post_id, array( 'plugin' => 'aioseo' ) );
		foreach ( $vals as $k => $v ) {
			if ( Brightfix_Util::norm( $now[ $k ] ?? '' ) !== Brightfix_Util::norm( $v ) ) {
				return false;
			}
		}
		return true;
	}

	/** Make the change visible: plugin indexes and page caches (meta-only edits don't purge them). */
	public static function refresh( int $post_id, string $plugin ): void {
		clean_post_cache( $post_id );
		if ( 'yoast' === $plugin && function_exists( 'YoastSEO' ) ) {
			try {
				$watcher = YoastSEO()->classes->get( 'Yoast\WP\SEO\Integrations\Watchers\Indexable_Post_Watcher' );
				if ( is_object( $watcher ) && method_exists( $watcher, 'build_indexable' ) ) {
					$watcher->build_indexable( $post_id );
				}
			} catch ( \Throwable $e ) {
				Brightfix_Util::log( 'Brightfix: could not refresh Yoast indexable: ' . $e->getMessage() );
			}
		}
		self::purge_page_cache( $post_id );
	}

	public static function purge_page_cache( int $post_id ): void {
		try {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- fires a hook owned by WordPress core or another plugin, on purpose.
			do_action( 'litespeed_purge_post', $post_id );           // LiteSpeed Cache.
			if ( function_exists( 'rocket_clean_post' ) ) {
				rocket_clean_post( $post_id );                         // WP Rocket.
			}
			if ( function_exists( 'w3tc_flush_post' ) ) {
				w3tc_flush_post( $post_id );                           // W3 Total Cache.
			}
			if ( function_exists( 'wp_cache_post_change' ) ) {
				wp_cache_post_change( $post_id );                      // WP Super Cache.
			}
			do_action( 'brightfix_purge_post_cache', $post_id );
		} catch ( \Throwable $e ) {
			Brightfix_Util::log( 'Brightfix: cache purge failed: ' . $e->getMessage() );
		}
	}

	/** IDs of published items of $types without a custom meta description. */
	public static function missing_desc_ids( array $types, int $max = 2000 ): array {
		return array_map( 'intval', (array) self::missing_desc_query( 'p.ID', $types, max( 1, $max ) ) );
	}

	/** How many published items of $types have no custom meta description. */
	public static function missing_desc_count( array $types ): int {
		return (int) ( self::missing_desc_query( 'COUNT(*)', $types, 0 )[0] ?? 0 );
	}

	/**
	 * Published items without a custom meta description, from the active SEO plugin's storage
	 * (All in One SEO's table, or a post-meta key). Fully prepared: table names via %i, the post
	 * types as one %s each. $what is 'p.ID' or 'COUNT(*)' (never user input); $limit 0 = none.
	 */
	private static function missing_desc_query( string $what, array $types, int $limit ): array {
		global $wpdb;
		$types = array_values( array_filter( array_map( 'strval', $types ) ) );
		if ( ! $types ) {
			return array();
		}
		$ph   = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$keys = Brightfix_Util::seo_keys();
		$aio  = 'aioseo' === $keys['plugin'] && self::aioseo_ready();
		$sel  = 'COUNT(*)' === $what ? 'COUNT(*)' : 'p.ID';
		$lim  = $limit > 0 ? ' LIMIT ' . (int) $limit : '';
		if ( $aio ) {
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the values come as one array (one %s per post type).
			$sql = $wpdb->prepare(
				"SELECT {$sel} FROM %i p LEFT JOIN %i sx ON sx.post_id = p.ID WHERE p.post_status = 'publish' AND p.post_type IN ({$ph}) AND (sx.post_id IS NULL OR sx.description IS NULL OR sx.description = ''){$lim}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $sel/$lim/$ph are fixed SQL built just above.
				array_merge( array( $wpdb->posts, self::aioseo_table() ), $types )
			);
		} else {
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the values come as one array (one %s per post type).
			$sql = $wpdb->prepare(
				"SELECT {$sel} FROM %i p LEFT JOIN %i sx ON sx.post_id = p.ID AND sx.meta_key = %s WHERE p.post_status = 'publish' AND p.post_type IN ({$ph}) AND (sx.meta_id IS NULL OR sx.meta_value = ''){$lim}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $sel/$lim/$ph are fixed SQL built just above.
				array_merge( array( $wpdb->posts, $wpdb->postmeta, $keys['desc'] ), $types )
			);
		}
		return (array) $wpdb->get_col( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared just above.
	}
}
