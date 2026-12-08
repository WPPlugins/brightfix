<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- read-only site statistics (row counts, sizes, duplicates) that WordPress has no API for; results are cached in a transient.

/**
 * Read-only diagnostics. Nothing in this class changes the site.
 */
final class Brightfix_Audit {

	const CACHE_KEY = 'brightfix_audit_all';
	const CACHE_TTL = 600;

	private static ?array $site_info = null;
	private static float $deadline   = 0.0;

	/** Audit time budget so one request never runs into host timeouts. */
	private static function out_of_time(): bool {
		return self::$deadline > 0 && microtime( true ) > self::$deadline;
	}

	/* ------------------------------------------------------------------ */
	/* Site info (memoised per request)                                    */
	/* ------------------------------------------------------------------ */

	public static function site_info(): array {
		if ( null !== self::$site_info ) {
			return self::$site_info;
		}
		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		$all    = get_plugins();
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_values( array_unique( array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) ) ) );
		}
		$upd    = get_site_transient( 'update_plugins' );
		$resp   = ( is_object( $upd ) && ! empty( $upd->response ) ) ? (array) $upd->response : array();

		$plugins = array();
		foreach ( $active as $file ) {
			if ( isset( $all[ $file ] ) ) {
				$plugins[] = array(
					'file'             => $file,
					'name'             => $all[ $file ]['Name'],
					'version'          => $all[ $file ]['Version'],
					'update_available' => isset( $resp[ $file ] ),
				);
			}
		}

		$theme       = wp_get_theme();
		$core        = get_site_transient( 'update_core' );
		$core_update = ( is_object( $core ) && ! empty( $core->updates[0]->response ) && 'upgrade' === $core->updates[0]->response );

		$counts = array();
		foreach ( Brightfix_Util::public_types() as $t ) {
			$c            = wp_count_posts( $t );
			$counts[ $t ] = isset( $c->publish ) ? (int) $c->publish : 0;
		}

		self::$site_info = array(
			'site_name'                  => get_bloginfo( 'name' ),
			'tagline'                    => get_bloginfo( 'description' ),
			'home_url'                   => home_url( '/' ),
			'language'                   => get_locale(),
			'wp_version'                 => get_bloginfo( 'version' ),
			'core_update_available'      => $core_update,
			'php_version'                => PHP_VERSION,
			'memory_limit'               => WP_MEMORY_LIMIT,
			'https'                      => 0 === strpos( home_url(), 'https://' ),
			'permalink_structure'        => get_option( 'permalink_structure' ) ?: '(plain)',
			'search_engines_discouraged' => ! (int) get_option( 'blog_public', 1 ),
			'theme'                      => array( 'name' => (string) $theme->get( 'Name' ), 'version' => (string) $theme->get( 'Version' ), 'block_theme' => $theme->is_block_theme() ),
			'seo_plugin'                 => Brightfix_Util::seo_plugin() ?: 'none',
			'cache_plugin_detected'      => self::detect_cache_plugin( $active ) ?: 'none',
			'persistent_object_cache'    => (bool) wp_using_ext_object_cache(),
			'wp_debug'                   => defined( 'WP_DEBUG' ) && WP_DEBUG,
			'wp_debug_log'               => defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG,
			'multisite'                  => is_multisite(),
			'published_counts'           => $counts,
			'active_plugin_count'        => count( $plugins ),
			'active_plugins'             => $plugins,
		);
		return self::$site_info;
	}

	private static function detect_cache_plugin( array $active ): string {
		$needles = array( 'wp-rocket', 'w3-total-cache', 'wp-super-cache', 'litespeed-cache', 'wp-fastest-cache', 'sg-cachepress', 'cache-enabler', 'breeze', 'hummingbird', 'nginx-helper', 'comet-cache', 'flying-press', 'swift-performance', 'wp-optimize', 'powered-cache', 'surge' );
		foreach ( $active as $file ) {
			foreach ( $needles as $n ) {
				if ( str_starts_with( (string) $file, $n . '/' ) ) {
					return $n;
				}
			}
		}
		return '';
	}

	/* ------------------------------------------------------------------ */
	/* Fetch + parse a page on this site                                   */
	/* ------------------------------------------------------------------ */

	public static function fetch_page( string $url = '' ): array {
		if ( ! Brightfix_Settings::get( 'allow_fetch' ) ) {
			return array( 'error' => 'Page fetching is disabled in plugin settings.' );
		}
		$home = home_url( '/' );
		if ( '' === $url ) {
			$url = $home;
		} elseif ( str_starts_with( $url, '/' ) && ! str_starts_with( $url, '//' ) ) {
			$url = home_url( $url );
		}

		// Follow redirects manually so every hop stays on this site.
		$redirects = array();
		$res       = null;
		$ms        = 0;
		for ( $hop = 0; $hop <= 3; $hop++ ) {
			if ( ! Brightfix_Util::is_own_url( $url ) ) {
				return array( 'error' => 'Only URLs on this site (same host and port) are allowed.', 'redirects' => $redirects );
			}
			$t   = microtime( true );
			$res = wp_remote_get(
				$url,
				array(
					'timeout'             => 15,
					'redirection'         => 0,
					'limit_response_size' => 2 * MB_IN_BYTES,
					'user-agent'          => 'Brightfix/' . BRIGHTFIX_VERSION . ' (site audit; ' . $home . ')',
					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- fires a hook owned by WordPress core or another plugin, on purpose.
					'sslverify'           => apply_filters( 'https_local_ssl_verify', false ),
				)
			);
			$ms = (int) round( ( microtime( true ) - $t ) * 1000 );
			if ( is_wp_error( $res ) ) {
				return array( 'error' => $res->get_error_message() );
			}
			$code = (int) wp_remote_retrieve_response_code( $res );
			$loc  = wp_remote_retrieve_header( $res, 'location' );
			$loc  = is_array( $loc ) ? (string) reset( $loc ) : (string) $loc;
			if ( $code >= 300 && $code < 400 && '' !== $loc ) {
				$next        = WP_Http::make_absolute_url( $loc, $url );
				$redirects[] = array( 'status' => $code, 'from' => $url, 'to' => $next );
				if ( ! Brightfix_Util::is_own_url( $next ) ) {
					return array( 'url' => $url, 'status' => $code, 'redirects' => $redirects, 'note' => 'Redirects off-site; not followed.' );
				}
				$url = $next;
				continue;
			}
			break;
		}

		$body  = (string) wp_remote_retrieve_body( $res );
		$hdrs  = self::headers( $res );
		$keep  = array( 'content-type', 'content-encoding', 'cache-control', 'expires', 'etag', 'last-modified', 'server', 'x-powered-by', 'x-robots-tag', 'link', 'vary', 'age' );
		$h_out = array_intersect_key( $hdrs, array_flip( $keep ) );

		$out = array(
			'url'             => $url,
			'status'          => (int) wp_remote_retrieve_response_code( $res ),
			'server_fetch_ms' => $ms,
			'timing_note'     => 'Measured by the server requesting itself; reflects page generation time, not real-user TTFB.',
			'html_bytes'      => strlen( $body ),
			'headers'         => $h_out,
			'page_cache'      => self::cache_signals( $hdrs, $body ),
			'issues'          => array(),
		);
		if ( $redirects ) {
			$out['redirects'] = $redirects;
		}
		if ( '' !== $body && class_exists( 'DOMDocument' ) ) {
			$out += self::parse_html( $body, $out['issues'] );
		}
		return $out;
	}

	private static function headers( $res ): array {
		$h   = wp_remote_retrieve_headers( $res );
		$all = is_object( $h ) && method_exists( $h, 'getAll' ) ? $h->getAll() : (array) $h;
		$out = array();
		foreach ( $all as $k => $v ) {
			$out[ strtolower( (string) $k ) ] = is_array( $v ) ? implode( ', ', $v ) : (string) $v;
		}
		return $out;
	}

	/** Evidence that a page cache / CDN cache sits in front of the site. */
	private static function cache_signals( array $h, string $body ): array {
		$sig     = array();
		$headers = array( 'x-litespeed-cache', 'cf-cache-status', 'x-cache', 'x-proxy-cache', 'x-varnish', 'x-sucuri-cache', 'x-nginx-cache', 'x-kinsta-cache', 'x-sg-cache', 'x-cache-enabled', 'x-fastcgi-cache', 'x-wpe-cached', 'x-hcdn-cache-status', 'x-srcache-fetch-status', 'x-cache-status', 'x-ac', 'x-rocket-nginx-serving-static', 'x-wp-super-cache', 'age' );
		foreach ( $headers as $name ) {
			if ( isset( $h[ $name ] ) ) {
				$sig[] = $name . ': ' . $h[ $name ];
			}
		}
		$tail    = substr( $body, -4000 );
		$markers = array( 'WP Super Cache', 'W3 Total Cache', 'WP Rocket', 'LiteSpeed Cache', 'WP Fastest Cache', 'Cache Enabler', 'Hummingbird', 'Breeze', 'Cached page generated', 'FlyingPress', 'WP-Optimize' );
		foreach ( $markers as $m ) {
			if ( false !== stripos( $tail, $m ) ) {
				$sig[] = 'HTML marker: ' . $m;
			}
		}
		return array( 'detected' => (bool) $sig, 'signals' => $sig );
	}

	private static function parse_html( string $html, array &$issues ): array {
		$prev = libxml_use_internal_errors( true );
		$d    = new DOMDocument();
		$d->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_NONET | LIBXML_COMPACT );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		$xp = new DOMXPath( $d );

		$first = static function ( string $q ) use ( $xp ): string {
			$n = $xp->query( $q );
			return ( $n && $n->length ) ? trim( (string) $n->item( 0 )->textContent ) : '';
		};
		$meta = static function ( string $attr, string $val ) use ( $xp ): string {
			$n = $xp->query( sprintf( '//meta[translate(@%s,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")="%s"]', $attr, $val ) );
			return ( $n && $n->length ) ? trim( (string) $n->item( 0 )->getAttribute( 'content' ) ) : '';
		};
		$rel = static function ( string $val ) use ( $xp ) {
			return $xp->query( sprintf( '//link[contains(concat(" ",normalize-space(translate(@rel,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz"))," ")," %s ")]', $val ) );
		};

		$title    = $first( '//title' );
		$desc     = $meta( 'name', 'description' );
		$robots   = $meta( 'name', 'robots' );
		$canon_n  = $rel( 'canonical' );
		$canon    = ( $canon_n && $canon_n->length ) ? (string) $canon_n->item( 0 )->getAttribute( 'href' ) : '';
		$viewport = $meta( 'name', 'viewport' );
		$html_n   = $xp->query( '//html' );
		$lang     = ( $html_n && $html_n->length ) ? (string) $html_n->item( 0 )->getAttribute( 'lang' ) : '';

		$h1 = array();
		foreach ( $xp->query( '//h1' ) as $n ) {
			$h1[] = Brightfix_Util::trunc( trim( (string) $n->textContent ), 120 );
		}
		$h2 = $xp->query( '//h2' )->length;

		$ld = array();
		foreach ( $xp->query( '//script[@type="application/ld+json"]' ) as $n ) {
			$j = json_decode( (string) $n->textContent, true );
			if ( is_array( $j ) ) {
				$nodes = isset( $j['@graph'] ) && is_array( $j['@graph'] ) ? $j['@graph'] : ( array_is_list( $j ) ? $j : array( $j ) );
				foreach ( $nodes as $node ) {
					if ( is_array( $node ) && isset( $node['@type'] ) ) {
						$ld[] = is_array( $node['@type'] ) ? implode( '/', $node['@type'] ) : (string) $node['@type'];
					}
				}
			}
		}

		$imgs      = $xp->query( '//img' );
		$img_total = $imgs->length;
		$no_alt    = 0;
		$no_dim    = 0;
		$no_lazy   = 0;
		$first_img_lazy = false;
		$i = 0;
		foreach ( $imgs as $img ) {
			if ( ! $img->hasAttribute( 'alt' ) ) {
				$no_alt++;
			}
			if ( ! $img->getAttribute( 'width' ) || ! $img->getAttribute( 'height' ) ) {
				$no_dim++;
			}
			$lazy = 'lazy' === strtolower( (string) $img->getAttribute( 'loading' ) );
			if ( 0 === $i && $lazy ) {
				$first_img_lazy = true;
			}
			// The first images are usually above the fold (LCP candidates) and should NOT be lazy.
			if ( $i >= 2 && ! $lazy ) {
				$no_lazy++;
			}
			$i++;
		}

		$scripts  = $xp->query( '//script[@src]' );
		$blocking = 0;
		foreach ( $scripts as $s ) {
			if ( ! $s->hasAttribute( 'async' ) && ! $s->hasAttribute( 'defer' ) && 'module' !== strtolower( (string) $s->getAttribute( 'type' ) ) ) {
				$p = $s->parentNode;
				if ( $p && 'head' === strtolower( (string) $p->nodeName ) ) {
					$blocking++;
				}
			}
		}
		$styles     = $rel( 'stylesheet' )->length;
		$inline_css = 0;
		foreach ( $xp->query( '//style' ) as $s ) {
			$inline_css += strlen( (string) $s->textContent );
		}

		$og       = array(
			'title'       => $meta( 'property', 'og:title' ),
			'description' => $meta( 'property', 'og:description' ),
			'image'       => $meta( 'property', 'og:image' ),
		);
		$twitter  = $meta( 'name', 'twitter:card' );
		$hreflang = $xp->query( '//link[@hreflang]' )->length;

		$tlen = Brightfix_Util::len( $title );
		$dlen = Brightfix_Util::len( $desc );
		if ( '' === $title ) {
			$issues[] = 'Missing <title>';
		} elseif ( $tlen > 65 ) {
			$issues[] = "Title is {$tlen} characters (aim for ≤ 60)";
		}
		if ( '' === $desc ) {
			$issues[] = 'Missing meta description';
		} elseif ( $dlen > 165 ) {
			$issues[] = "Meta description is {$dlen} characters (aim for ≤ 160)";
		}
		if ( 0 === count( $h1 ) ) {
			$issues[] = 'No <h1>';
		} elseif ( count( $h1 ) > 1 ) {
			$issues[] = 'Multiple <h1> tags';
		}
		if ( '' === $canon ) {
			$issues[] = 'No canonical link';
		}
		if ( '' === $viewport ) {
			$issues[] = 'No viewport meta (mobile)';
		}
		if ( '' === $lang ) {
			$issues[] = 'No lang attribute on <html>';
		}
		if ( false !== stripos( $robots, 'noindex' ) ) {
			$issues[] = 'Page has noindex';
		}
		if ( '' === $og['title'] || '' === $og['image'] ) {
			$issues[] = 'Incomplete Open Graph tags (og:title / og:image)';
		}
		if ( ! $ld ) {
			$issues[] = 'No JSON-LD structured data';
		}

		return array(
			'seo'    => array(
				'title'            => $title,
				'title_length'     => $tlen,
				'meta_description' => $desc,
				'description_length' => $dlen,
				'robots_meta'      => $robots,
				'canonical'        => $canon,
				'lang'             => $lang,
				'viewport'         => $viewport,
				'h1'               => $h1,
				'h2_count'         => $h2,
				'open_graph'       => $og,
				'twitter_card'     => $twitter,
				'json_ld_types'    => array_values( array_unique( $ld ) ),
				'hreflang_count'   => $hreflang,
			),
			'assets' => array(
				'images'                       => $img_total,
				'images_missing_alt_attr'      => $no_alt,
				'images_without_dimensions'    => $no_dim,
				'below_fold_images_not_lazy'   => $no_lazy,
				'first_image_lazy_loaded'      => $first_img_lazy,
				'scripts'                      => $scripts->length,
				'render_blocking_head_scripts' => $blocking,
				'stylesheets'                  => $styles,
				'inline_css_bytes'             => $inline_css,
			),
		);
	}

	/* ------------------------------------------------------------------ */
	/* robots.txt                                                          */
	/* ------------------------------------------------------------------ */

	/** Parse robots.txt into user-agent groups (RFC 9309). */
	public static function parse_robots( string $txt ): array {
		$groups   = array();
		$cur      = -1;
		$in_ua    = false;
		$sitemaps = array();
		foreach ( preg_split( '/\r\n|\r|\n/', $txt ) as $line ) {
			$line = trim( (string) preg_replace( '/#.*$/', '', $line ) );
			if ( '' === $line || ! preg_match( '/^([A-Za-z-]+)\s*:\s*(.*)$/', $line, $m ) ) {
				continue;
			}
			$k = strtolower( $m[1] );
			$v = trim( $m[2] );
			if ( 'user-agent' === $k ) {
				if ( ! $in_ua ) {
					$groups[] = array( 'agents' => array(), 'allow' => array(), 'disallow' => array() );
					$cur      = count( $groups ) - 1;
				}
				$groups[ $cur ]['agents'][] = strtolower( $v );
				$in_ua                      = true;
				continue;
			}
			$in_ua = false;
			if ( 'sitemap' === $k ) {
				$sitemaps[] = $v;
			} elseif ( $cur >= 0 && ( 'allow' === $k || 'disallow' === $k ) ) {
				$groups[ $cur ][ $k ][] = $v;
			}
		}
		return array( 'groups' => $groups, 'sitemaps' => $sitemaps );
	}

	/** Is the whole site (path "/") blocked for this crawler? */
	public static function robots_blocks_root( array $parsed, string $agent ): bool {
		$agent   = strtolower( $agent );
		$matched = array();
		foreach ( $parsed['groups'] as $g ) {
			if ( in_array( $agent, $g['agents'], true ) ) {
				$matched[] = $g;
			}
		}
		if ( ! $matched ) {
			foreach ( $parsed['groups'] as $g ) {
				if ( in_array( '*', $g['agents'], true ) ) {
					$matched[] = $g;
				}
			}
		}
		$disallow = false;
		$allow    = false;
		foreach ( $matched as $g ) {
			foreach ( $g['disallow'] as $p ) {
				if ( '/' === $p || '/*' === $p ) {
					$disallow = true;
				}
			}
			foreach ( $g['allow'] as $p ) {
				if ( '/' === $p || '/*' === $p || '/$' === $p ) {
					$allow = true;
				}
			}
		}
		return $disallow && ! $allow; // Equal-length match: Allow wins.
	}

	/* ------------------------------------------------------------------ */
	/* Database stats                                                      */
	/* ------------------------------------------------------------------ */

	/** Orphaned post meta, counted only up to $cap so it can't run for minutes on huge tables. */
	private static function orphan_meta_count( int $cap = 10000 ): array {
		global $wpdb;
		$n = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ( SELECT pm.meta_id FROM %i pm LEFT JOIN %i p ON p.ID = pm.post_id WHERE p.ID IS NULL LIMIT %d ) brightfix_t', $wpdb->postmeta, $wpdb->posts, $cap + 1 ) );
		return array( 'count' => min( $n, $cap ), 'capped' => $n > $cap );
	}

	/** Approximate row count from table statistics (cheap). Null if unavailable. */
	private static function estimated_rows( string $table ): ?int {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		$row      = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $table ), ARRAY_A );
		$wpdb->suppress_errors( $suppress );
		return ( is_array( $row ) && isset( $row['Rows'] ) && is_numeric( $row['Rows'] ) ) ? (int) $row['Rows'] : null;
	}

	/** Cached for 10 minutes: these queries scan large tables on big sites. */
	public static function db_stats( bool $force = false ): array {
		if ( ! $force ) {
			$cached = get_transient( 'brightfix_db_stats' );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}
		$out = self::db_stats_uncached();
		set_transient( 'brightfix_db_stats', $out, self::CACHE_TTL );
		return $out;
	}

	private static function db_stats_uncached(): array {
		global $wpdb;

		$vals = function_exists( 'wp_autoload_values_to_autoload' ) ? wp_autoload_values_to_autoload() : array( 'yes' );
		$vals = array_values( array_map( 'strval', (array) $vals ) );
		$ph   = implode( ',', array_fill( 0, max( 1, count( $vals ) ), '%s' ) );
		$vals = $vals ? $vals : array( 'yes' );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $ph is only "%s,%s,…" built just above.
		$autoload_bytes = (int) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(LENGTH(option_value)) FROM %i WHERE autoload IN ($ph)", array_merge( array( $wpdb->options ), $vals ) ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $ph is only "%s,%s,…" built just above.
		$top            = (array) $wpdb->get_results( $wpdb->prepare( "SELECT option_name, LENGTH(option_value) AS bytes FROM %i WHERE autoload IN ($ph) ORDER BY bytes DESC LIMIT 15", array_merge( array( $wpdb->options ), $vals ) ), ARRAY_A );

		$expired = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value < %d",
				$wpdb->esc_like( '_transient_timeout_' ) . '%',
				time()
			)
		);
		$cut30 = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
		// The orphan check scans all of postmeta; skip it on very large tables.
		$pm_rows = self::estimated_rows( $wpdb->postmeta );
		$orphan  = ( null !== $pm_rows && $pm_rows > 2000000 )
			? array( 'count' => 'skipped (postmeta has ~' . number_format( $pm_rows ) . ' rows)', 'capped' => false )
			: self::orphan_meta_count();

		$out = array(
			'autoload_total_bytes' => $autoload_bytes,
			'top_autoload_options' => $top,
			'expired_transients'   => $expired,
			'revisions'            => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'revision'" ),
			'revisions_older_30d'  => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'revision' AND post_modified_gmt < %s", $cut30 ) ),
			'auto_drafts'          => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'auto-draft'" ),
			'trashed_posts'        => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'trash'" ),
			'spam_comments'        => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_approved = 'spam'" ),
			'orphaned_postmeta'    => $orphan['capped'] ? $orphan['count'] . '+' : $orphan['count'],
		);

		$suppress = $wpdb->suppress_errors( true );
		// Only this site's tables (not other sites / apps sharing the database).
		$tables = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT table_name AS name, ROUND((data_length+index_length)/1048576,2) AS mb FROM information_schema.TABLES WHERE table_schema = DATABASE() AND table_name LIKE %s ORDER BY (data_length+index_length) DESC LIMIT 10',
				$wpdb->esc_like( $wpdb->prefix ) . '%'
			),
			ARRAY_A
		);
		$wpdb->suppress_errors( $suppress );
		if ( is_array( $tables ) && $tables ) {
			$out['largest_tables_mb'] = $tables;
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Debug log                                                           */
	/* ------------------------------------------------------------------ */

	public static function debug_log_path(): string {
		return ( defined( 'WP_DEBUG_LOG' ) && is_string( WP_DEBUG_LOG ) && '' !== WP_DEBUG_LOG && ! in_array( strtolower( WP_DEBUG_LOG ), array( '1', 'true' ), true ) )
			? WP_DEBUG_LOG
			: WP_CONTENT_DIR . '/debug.log';
	}

	public static function debug_log( int $lines = 200 ): array {
		if ( ! Brightfix_Settings::get( 'allow_debug_log' ) ) {
			return array( 'error' => 'Debug log access is disabled in plugin settings.' );
		}
		$path = self::debug_log_path();
		if ( ! is_readable( $path ) || ! is_file( $path ) ) {
			return array(
				'error' => "No readable debug log found. To enable it add to wp-config.php: define('WP_DEBUG', true); define('WP_DEBUG_LOG', true); define('WP_DEBUG_DISPLAY', false);",
			);
		}
		$lines = max( 20, min( 500, $lines ) );
		$size  = (int) filesize( $path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- reads only the end of a possibly huge log file; WP_Filesystem cannot seek.
		$fh    = fopen( $path, 'rb' );
		if ( ! $fh ) {
			return array( 'error' => 'Could not open the debug log.' );
		}
		$chunk = min( $size, 300000 );
		if ( $chunk > 0 ) {
			fseek( $fh, -$chunk, SEEK_END );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- reads only the end of a possibly huge log file; WP_Filesystem cannot seek.
		$data = $chunk > 0 ? (string) fread( $fh, $chunk ) : '';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- reads only the end of a possibly huge log file; WP_Filesystem cannot seek.
		fclose( $fh );

		$rows  = array_slice( preg_split( '/\r?\n/', trim( $data ) ) ?: array(), -$lines );
		$group = array();
		foreach ( $rows as $line ) {
			if ( '' === trim( $line ) ) {
				continue;
			}
			$ts  = '';
			$msg = $line;
			if ( preg_match( '/^\[([^\]]+)\]\s*(.*)$/', $line, $m ) ) {
				$ts  = $m[1];
				$msg = $m[2];
			}
			$msg = Brightfix_Util::mask( $msg );
			$key = (string) preg_replace( '/\d+/', '#', $msg );
			if ( ! isset( $group[ $key ] ) ) {
				$group[ $key ] = array( 'message' => Brightfix_Util::trunc( $msg, 400 ), 'count' => 0, 'last_seen' => '' );
			}
			$group[ $key ]['count']++;
			if ( $ts ) {
				$group[ $key ]['last_seen'] = $ts;
			}
		}
		$group = array_values( $group );
		usort( $group, static fn( $a, $b ) => $b['count'] <=> $a['count'] );

		return array(
			'file_size_kb'    => (int) round( $size / 1024 ),
			'lines_analyzed'  => count( $rows ),
			'unique_messages' => array_slice( $group, 0, 40 ),
			'note'            => 'Emails, IPs, paths and secrets are masked.',
		);
	}

	/* ------------------------------------------------------------------ */
	/* Images missing alt text                                             */
	/* ------------------------------------------------------------------ */

	public static function images_missing_alt( int $limit = 25 ): array {
		global $wpdb;
		$limit = max( 1, min( 100, $limit ) );
		$like  = $wpdb->esc_like( 'image/' ) . '%';

		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i p LEFT JOIN %i m ON m.post_id = p.ID AND m.meta_key = '_wp_attachment_image_alt' WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE %s AND (m.meta_id IS NULL OR m.meta_value = '')", $wpdb->posts, $wpdb->postmeta, $like ) );
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT p.ID, p.post_title, p.post_parent FROM %i p LEFT JOIN %i m ON m.post_id = p.ID AND m.meta_key = '_wp_attachment_image_alt' WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE %s AND (m.meta_id IS NULL OR m.meta_value = '') ORDER BY p.ID DESC LIMIT %d", $wpdb->posts, $wpdb->postmeta, $like, $limit ), ARRAY_A );

		$items = array();
		foreach ( $rows as $r ) {
			$file = get_attached_file( (int) $r['ID'] );
			$item = array(
				'attachment_id' => (int) $r['ID'],
				'title'         => (string) $r['post_title'],
				'file'          => $file ? wp_basename( $file ) : '',
			);
			if ( (int) $r['post_parent'] ) {
				$item['used_in_post_id'] = (int) $r['post_parent'];
				$item['used_in_title']   = get_the_title( (int) $r['post_parent'] );
			}
			$items[] = $item;
		}
		return array( 'total_missing_alt' => $total, 'items' => $items );
	}

	/* ------------------------------------------------------------------ */
	/* Full audit                                                          */
	/* ------------------------------------------------------------------ */

	public static function run( array $sections = array( 'all' ), bool $force = false ): array {
		$sections = array_values( array_intersect( $sections, array( 'all', 'seo', 'performance', 'security' ) ) ) ?: array( 'all' );
		$all      = in_array( 'all', $sections, true );

		if ( $all && ! $force ) {
			$cached = get_transient( self::CACHE_KEY );
			if ( is_array( $cached ) ) {
				$cached['cached'] = true;
				return $cached;
			}
		}
		@set_time_limit( 120 ); // phpcs:ignore
		self::$deadline = microtime( true ) + (float) apply_filters( 'brightfix_audit_time_budget', 40 );

		$out  = array( 'generated' => gmdate( 'c' ), 'findings' => array() );
		$home = null;
		if ( $all || in_array( 'seo', $sections, true ) || in_array( 'performance', $sections, true ) ) {
			$home = self::fetch_page();
		}
		foreach ( array( 'seo' => 'seo_findings', 'performance' => 'perf_findings', 'security' => 'security_findings' ) as $sec => $fn ) {
			if ( $all || in_array( $sec, $sections, true ) ) {
				try {
					$out['findings'] = array_merge( $out['findings'], 'security' === $sec ? self::$fn() : self::$fn( $home ) );
				} catch ( \Throwable $e ) {
					$out['findings'][] = Brightfix_Util::finding( 'info', $sec, 'This check could not complete: ' . $e->getMessage() );
				}
			}
		}

		$order = array( 'high' => 0, 'medium' => 1, 'low' => 2, 'info' => 3 );
		usort( $out['findings'], static fn( $a, $b ) => ( $order[ $a['severity'] ] ?? 9 ) <=> ( $order[ $b['severity'] ] ?? 9 ) );
		$timed_out      = self::out_of_time();
		self::$deadline = 0.0;
		if ( $timed_out ) {
			$out['partial'] = true;
			$out['findings'][] = Brightfix_Util::finding( 'info', 'audit', 'Some checks were skipped to stay within the time budget. Run the audit again to complete them.' );
			return $out; // Don't cache a partial result.
		}

		if ( $all ) {
			set_transient( self::CACHE_KEY, $out, self::CACHE_TTL );
		}
		return $out;
	}

	/**
	 * For the Audit screen: how each finding gets fixed, in one or two short sentences.
	 * by = ai (the AI prepares changes for your approval), manual (needs you or your host;
	 * the AI gives the steps), mixed, or none (informational).
	 */
	public static function with_fix_info( array $findings ): array {
		$ai    = Brightfix_Settings::ai_name();
		$rules = array(
			// pattern => [ by, how ]
			'/Search engines are blocked — expected/'           => array( 'none', '' ),
			'/Search engines are discouraged/'                  => array( 'manual', 'Manual: Settings → Reading → untick "Discourage search engines". %s gives the steps; it does not change this setting itself.' ),
			'/Plain permalinks/'                                => array( 'manual', 'Manual: Settings → Permalinks → "Post name". Not done automatically because every URL changes.' ),
			'/No SEO plugin detected/'                          => array( 'none', '' ),
			'/^Homepage: /'                                     => array( 'ai', '%s reads the homepage and proposes a better SEO title / description. Theme changes come as steps. You approve each change.' ),
			'/no custom meta description/'                      => array( 'ai', '%s reads each page and writes an SEO title + meta description in the page\'s language, saved in your SEO plugin. You approve each one; Undo is available.' ),
			'/duplicate post\/page title/'                      => array( 'ai', '%s proposes a distinct title for each duplicate. You approve each one; Undo is available.' ),
			'/in the media library have no alt text/'           => array( 'ai', '%s writes short, descriptive alt text from the image and the page it is on. You approve each one; Undo is available.' ),
			'/homepage images have no alt attribute/'           => array( 'ai', '%s proposes alt text for those images in the media library. You approve each one.' ),
			'/thin content/'                                    => array( 'manual', '%s suggests what to add to each short post (saved to Suggestions). It does not rewrite your content.' ),
			'/robots\.txt blocks/'                              => array( 'manual', 'Manual: edit robots.txt (file or SEO plugin). %s gives the exact lines.' ),
			'/robots\.txt fully blocks these crawlers/'         => array( 'none', '' ),
			'/robots\.txt does not reference a sitemap/'        => array( 'manual', 'Manual: add one "Sitemap:" line to robots.txt. %s gives the exact line.' ),
			'/No XML sitemap found/'                            => array( 'manual', 'Manual: turn on the sitemap in your SEO plugin. %s gives the steps.' ),
			'/Homepage took .* ms/'                             => array( 'mixed', '%s looks for the cause (plugins, caching, database). Safe clean-ups are proposed for approval; the rest is saved as steps.' ),
			'/Homepage HTML is/'                                => array( 'manual', '%s finds what makes the page heavy and saves steps (theme / page-builder changes).' ),
			'/Page caching detected/'                           => array( 'none', '' ),
			'/No page cache detected/'                          => array( 'manual', 'Manual: enable your host\'s cache or a caching plugin. %s gives the steps.' ),
			'/render-blocking|separate stylesheets|lack width\/height|not lazy-loaded|is lazy-loaded/' => array( 'manual', 'A theme or plugin setting. %s saves step-by-step instructions to Suggestions.' ),
			'/^PHP .* end-of-life/'                             => array( 'manual', 'Manual: upgrade PHP in your hosting panel, after testing on staging. %s gives the steps.' ),
			'/active plugins\. Audit/'                          => array( 'manual', '%s reviews the list and suggests plugins you may not need. Nothing is deactivated automatically.' ),
			'/plugin\(s\) have updates available/'              => array( 'manual', 'Manual: Dashboard → Updates, after a backup. %s does not update plugins.' ),
			'/Autoloaded options total/'                        => array( 'mixed', '%s finds the biggest options and which plugin owns them. Safe clean-ups are proposed for approval; the rest is explained.' ),
			'/post revisions older than 30 days/'               => array( 'ai', 'Proposes a database clean-up that deletes revisions older than 30 days. Needs your approval and cannot be undone: back up first.' ),
			'/expired transients/'                              => array( 'ai', 'Proposes deleting expired temporary cache entries. Safe; needs your approval.' ),
			'/orphaned postmeta/'                               => array( 'ai', 'Proposes deleting data left behind by deleted posts. Needs your approval and cannot be undone: back up first.' ),
			'/No persistent object cache/'                      => array( 'none', '' ),
			'/not HTTPS/'                                       => array( 'manual', 'Manual: install an SSL certificate in your hosting panel and switch the site address to https. %s gives the steps.' ),
			'/core update is available/'                        => array( 'manual', 'Manual: Dashboard → Updates, after a backup.' ),
			'/user named "admin"/'                              => array( 'manual', 'Manual: create a new admin user, then delete "admin" and give its content to the new user.' ),
			'/WP_DEBUG is on with display/'                     => array( 'manual', 'Manual: set WP_DEBUG_DISPLAY to false in wp-config.php. %s gives the exact line.' ),
			'/file editor is enabled/'                          => array( 'manual', 'Manual: add define( \'DISALLOW_FILE_EDIT\', true ); to wp-config.php.' ),
			'/debug log is publicly downloadable/'              => array( 'manual', 'Manual: block debug.log in .htaccess (or move it). %s gives the exact lines.' ),
			'/could not complete|were skipped|Could not fetch/' => array( 'none', '' ),
		);
		foreach ( $findings as &$f ) {
			$fix = array( 'mixed', '%s checks this on your site and proposes the changes it can make (you approve each). Anything else is saved to Suggestions with steps.' );
			foreach ( $rules as $re => $r ) {
				if ( preg_match( $re, (string) ( $f['message'] ?? '' ) ) ) {
					$fix = $r;
					break;
				}
			}
			if ( 'info' === ( $f['severity'] ?? '' ) && 'none' !== $fix[0] && ! preg_match( '/^Manual/', $fix[1] ) ) {
				$fix = array( 'none', '' );
			}
			$f['fix'] = array( 'by' => $fix[0], 'how' => '' === $fix[1] ? '' : sprintf( $fix[1], $ai ) );
		}
		unset( $f );
		return $findings;
	}

	private static function seo_findings( $home ): array {
		global $wpdb;
		$f = array();

		if ( ! (int) get_option( 'blog_public', 1 ) ) {
			$env = function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'production';
			$f[] = 'production' === $env
				? Brightfix_Util::finding( 'high', 'seo', 'Search engines are discouraged from indexing the site (Settings → Reading).' )
				: Brightfix_Util::finding( 'info', 'seo', 'Search engines are blocked — expected on this ' . $env . ' copy. Make sure the live site is indexable.' );
		}
		if ( ! get_option( 'permalink_structure' ) ) {
			$f[] = Brightfix_Util::finding( 'medium', 'seo', 'Plain permalinks (?p=123) are in use. Switch to a post-name structure.' );
		}
		if ( ! Brightfix_Util::seo_plugin() ) {
			$f[] = Brightfix_Util::finding( 'info', 'seo', 'No SEO plugin detected. The assistant can still store SEO titles/descriptions and output them.' );
		}
		if ( is_array( $home ) && ! isset( $home['error'] ) ) {
			foreach ( $home['issues'] as $i ) {
				$sev = ( false !== stripos( $i, 'noindex' ) ) ? 'high' : 'medium';
				$f[] = Brightfix_Util::finding( $sev, 'seo', 'Homepage: ' . $i );
			}
		}

		$types = array_values( Brightfix_Util::public_types() );
		$keys  = Brightfix_Util::seo_keys();

		$missing = Brightfix_SEO_Store::missing_desc_count( $types );
		if ( $missing ) {
			$note = in_array( $keys['plugin'], array( 'yoast', 'rankmath', 'seopress', 'aioseo' ), true ) ? ' (your SEO plugin may auto-generate one from a template, but hand-written ones usually perform better)' : '';
			$f[] = Brightfix_Util::finding( $missing > 10 ? 'high' : 'medium', 'seo', "{$missing} published item(s) have no custom meta description{$note}." );
		}

		$ph   = implode( ',', array_fill( 0, max( 1, count( $types ) ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $ph is only "%s,%s,…" built just above.
		$dups = (array) $wpdb->get_results( $wpdb->prepare( "SELECT post_title, COUNT(*) AS c FROM %i WHERE post_status = 'publish' AND post_type IN ($ph) AND post_title <> '' GROUP BY post_title HAVING COUNT(*) > 1 ORDER BY c DESC LIMIT 10", array_merge( array( $wpdb->posts ), $types ? $types : array( '' ) ) ), ARRAY_A );
		if ( $dups ) {
			$f[] = Brightfix_Util::finding( 'medium', 'seo', count( $dups ) . ' duplicate post/page title(s).', $dups );
		}

		$alt = self::images_missing_alt( 1 );
		if ( $alt['total_missing_alt'] ) {
			$f[] = Brightfix_Util::finding( $alt['total_missing_alt'] > 20 ? 'medium' : 'low', 'seo', $alt['total_missing_alt'] . ' image(s) in the media library have no alt text.' );
		}

		$recent = get_posts( array( 'post_type' => 'post', 'post_status' => 'publish', 'numberposts' => 50, 'no_found_rows' => true ) ); // get_posts() suppresses filters by default.
		$thin   = array();
		foreach ( $recent as $p ) {
			$w = Brightfix_Util::word_count( $p->post_content );
			if ( $w < 300 ) {
				$thin[] = array( 'post_id' => $p->ID, 'title' => $p->post_title, 'words' => $w );
			}
		}
		if ( $thin ) {
			$f[] = Brightfix_Util::finding( 'low', 'seo', count( $thin ) . ' of the latest ' . count( $recent ) . ' posts are under 300 words (thin content).', array_slice( $thin, 0, 10 ) );
		}

		if ( self::out_of_time() ) {
			return $f;
		}
		// robots.txt — parsed per user-agent group.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- fires a hook owned by WordPress core or another plugin, on purpose.
		$r = wp_remote_get( home_url( '/robots.txt' ), array( 'timeout' => 8, 'limit_response_size' => 512 * KB_IN_BYTES, 'sslverify' => apply_filters( 'https_local_ssl_verify', false ) ) );
		if ( ! is_wp_error( $r ) && 200 === (int) wp_remote_retrieve_response_code( $r ) ) {
			$parsed = self::parse_robots( (string) wp_remote_retrieve_body( $r ) );
			if ( self::robots_blocks_root( $parsed, 'googlebot' ) ) {
				$f[] = Brightfix_Util::finding( 'high', 'seo', 'robots.txt blocks Googlebot from the whole site (Disallow: /).' );
			}
			if ( self::robots_blocks_root( $parsed, 'bingbot' ) ) {
				$f[] = Brightfix_Util::finding( 'medium', 'seo', 'robots.txt blocks Bingbot from the whole site.' );
			}
			$blocked_bots = array();
			foreach ( $parsed['groups'] as $g ) {
				foreach ( $g['agents'] as $a ) {
					if ( '*' !== $a && ! in_array( $a, array( 'googlebot', 'bingbot' ), true ) && self::robots_blocks_root( $parsed, $a ) ) {
						$blocked_bots[] = $a;
					}
				}
			}
			if ( $blocked_bots ) {
				$f[] = Brightfix_Util::finding( 'info', 'seo', 'robots.txt fully blocks these crawlers (fine if intentional, e.g. AI bots): ' . implode( ', ', array_unique( $blocked_bots ) ) . '.' );
			}
			if ( ! $parsed['sitemaps'] ) {
				$f[] = Brightfix_Util::finding( 'low', 'seo', 'robots.txt does not reference a sitemap.' );
			}
		}
		if ( self::out_of_time() ) {
			return $f;
		}
		$found = false;
		foreach ( array( '/wp-sitemap.xml', '/sitemap_index.xml', '/sitemap.xml' ) as $path ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- fires a hook owned by WordPress core or another plugin, on purpose.
			$s = wp_remote_get( home_url( $path ), array( 'timeout' => 8, 'limit_response_size' => 4096, 'sslverify' => apply_filters( 'https_local_ssl_verify', false ) ) );
			if ( ! is_wp_error( $s ) && 200 === (int) wp_remote_retrieve_response_code( $s ) ) {
				$found = true;
				break;
			}
		}
		if ( ! $found ) {
			$f[] = Brightfix_Util::finding( 'medium', 'seo', 'No XML sitemap found at wp-sitemap.xml, sitemap_index.xml or sitemap.xml.' );
		}
		return $f;
	}

	private static function perf_findings( $home ): array {
		$f    = array();
		$info = self::site_info();

		if ( is_array( $home ) && ! isset( $home['error'] ) && isset( $home['server_fetch_ms'] ) ) {
			$ms = (int) $home['server_fetch_ms'];
			if ( $ms > 1500 ) {
				$f[] = Brightfix_Util::finding( 'high', 'performance', "Homepage took {$ms} ms to generate (server-side measurement; aim for < 600 ms)." );
			} elseif ( $ms > 800 ) {
				$f[] = Brightfix_Util::finding( 'medium', 'performance', "Homepage took {$ms} ms to generate (server-side measurement; aim for < 600 ms)." );
			}
			if ( $home['html_bytes'] > 300000 ) {
				$f[] = Brightfix_Util::finding( 'medium', 'performance', 'Homepage HTML is ' . (int) round( $home['html_bytes'] / 1024 ) . ' KB (large DOM or inline content).' );
			}

			$cache = $home['page_cache'] ?? array( 'detected' => false, 'signals' => array() );
			if ( $cache['detected'] ) {
				$f[] = Brightfix_Util::finding( 'info', 'performance', 'Page caching detected.', $cache['signals'] );
			} elseif ( 'none' === $info['cache_plugin_detected'] ) {
				$f[] = Brightfix_Util::finding( 'medium', 'performance', 'No page cache detected (no caching plugin and no cache headers). If your host or CDN caches pages, you can ignore this.' );
			}

			if ( isset( $home['assets'] ) ) {
				$a = $home['assets'];
				if ( $a['render_blocking_head_scripts'] > 3 ) {
					$f[] = Brightfix_Util::finding( 'medium', 'performance', $a['render_blocking_head_scripts'] . ' render-blocking scripts in <head>. Add defer/async or move them to the footer.' );
				}
				if ( $a['stylesheets'] > 10 ) {
					$f[] = Brightfix_Util::finding( 'low', 'performance', $a['stylesheets'] . ' separate stylesheets. Consider removing unused CSS.' );
				}
				if ( $a['images_without_dimensions'] > 2 ) {
					$f[] = Brightfix_Util::finding( 'medium', 'performance', $a['images_without_dimensions'] . ' homepage images lack width/height (layout shift / CLS).' );
				}
				if ( $a['below_fold_images_not_lazy'] > 3 ) {
					$f[] = Brightfix_Util::finding( 'low', 'performance', $a['below_fold_images_not_lazy'] . ' below-the-fold homepage images are not lazy-loaded.' );
				}
				if ( $a['first_image_lazy_loaded'] ) {
					$f[] = Brightfix_Util::finding( 'low', 'performance', 'The first homepage image is lazy-loaded. If it is the main (LCP) image, remove loading="lazy" from it.' );
				}
				if ( $a['images_missing_alt_attr'] ) {
					$f[] = Brightfix_Util::finding( 'low', 'seo', $a['images_missing_alt_attr'] . ' homepage images have no alt attribute.' );
				}
			}
		} elseif ( is_array( $home ) && isset( $home['error'] ) ) {
			$f[] = Brightfix_Util::finding( 'info', 'performance', 'Could not fetch the homepage from the server: ' . $home['error'] );
		}

		if ( version_compare( PHP_VERSION, '8.1', '<' ) ) {
			$f[] = Brightfix_Util::finding( 'high', 'performance', 'PHP ' . PHP_VERSION . ' is end-of-life. Upgrade to PHP 8.4 or 8.5.' );
		} elseif ( version_compare( PHP_VERSION, '8.3', '<' ) ) {
			$f[] = Brightfix_Util::finding( 'medium', 'performance', 'PHP ' . PHP_VERSION . ' is at or near end-of-life. Upgrade to PHP 8.4 or 8.5.' );
		}
		if ( $info['active_plugin_count'] > 30 ) {
			$f[] = Brightfix_Util::finding( 'medium', 'performance', $info['active_plugin_count'] . ' active plugins. Audit and remove unneeded ones.' );
		}
		$outdated = array_filter( $info['active_plugins'], static fn( $p ) => $p['update_available'] );
		if ( $outdated ) {
			$f[] = Brightfix_Util::finding( 'medium', 'performance', count( $outdated ) . ' active plugin(s) have updates available.', array_column( $outdated, 'name' ) );
		}

		if ( self::out_of_time() ) {
			return $f;
		}
		$db = self::db_stats();
		$mb = round( $db['autoload_total_bytes'] / 1048576, 2 );
		if ( $db['autoload_total_bytes'] > 3 * 1048576 ) {
			$f[] = Brightfix_Util::finding( 'high', 'performance', "Autoloaded options total {$mb} MB (should be < 1 MB). This slows every request.", $db['top_autoload_options'] );
		} elseif ( $db['autoload_total_bytes'] > 1048576 ) {
			$f[] = Brightfix_Util::finding( 'medium', 'performance', "Autoloaded options total {$mb} MB (should be < 1 MB).", $db['top_autoload_options'] );
		}
		if ( $db['revisions_older_30d'] > 500 ) {
			$f[] = Brightfix_Util::finding( 'low', 'performance', $db['revisions_older_30d'] . ' post revisions older than 30 days can be cleaned.' );
		}
		if ( $db['expired_transients'] > 200 ) {
			$f[] = Brightfix_Util::finding( 'low', 'performance', $db['expired_transients'] . ' expired transients are sitting in wp_options.' );
		}
		if ( (int) $db['orphaned_postmeta'] > 500 ) {
			$f[] = Brightfix_Util::finding( 'low', 'performance', $db['orphaned_postmeta'] . ' orphaned postmeta rows.' );
		}
		if ( ! $info['persistent_object_cache'] && $db['autoload_total_bytes'] > 1048576 ) {
			$f[] = Brightfix_Util::finding( 'info', 'performance', 'No persistent object cache (Redis/Memcached). Worth enabling if your host supports it.' );
		}
		return $f;
	}

	private static function security_findings(): array {
		$f    = array();
		$info = self::site_info();
		if ( ! $info['https'] ) {
			$f[] = Brightfix_Util::finding( 'high', 'security', 'Site URL is not HTTPS (also a ranking signal).' );
		}
		if ( $info['core_update_available'] ) {
			$f[] = Brightfix_Util::finding( 'high', 'security', 'A WordPress core update is available.' );
		}
		if ( get_user_by( 'login', 'admin' ) ) {
			$f[] = Brightfix_Util::finding( 'medium', 'security', 'A user named "admin" exists (common brute-force target).' );
		}
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG && ( ! defined( 'WP_DEBUG_DISPLAY' ) || WP_DEBUG_DISPLAY ) ) {
			$f[] = Brightfix_Util::finding( 'medium', 'security', 'WP_DEBUG is on with display enabled; errors may be shown to visitors.' );
		}
		if ( ! defined( 'DISALLOW_FILE_EDIT' ) || ! DISALLOW_FILE_EDIT ) {
			$f[] = Brightfix_Util::finding( 'low', 'security', 'Dashboard file editor is enabled. Set DISALLOW_FILE_EDIT to true in wp-config.php.' );
		}
		$log  = wp_normalize_path( self::debug_log_path() );
		$root = wp_normalize_path( ABSPATH );
		if ( ! self::out_of_time() && str_starts_with( $log, $root ) && is_file( $log ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- fires a hook owned by WordPress core or another plugin, on purpose.
			$r = wp_remote_get( site_url( '/' . ltrim( substr( $log, strlen( $root ) ), '/' ) ), array( 'timeout' => 6, 'limit_response_size' => 512, 'redirection' => 0, 'sslverify' => apply_filters( 'https_local_ssl_verify', false ) ) );
			if ( ! is_wp_error( $r ) && 200 === (int) wp_remote_retrieve_response_code( $r ) && '' !== (string) wp_remote_retrieve_body( $r ) ) {
				$f[] = Brightfix_Util::finding( 'high', 'security', 'The debug log is publicly downloadable. Block access to it or move it outside the web root.' );
			}
		}
		return $f;
	}
}
