<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Brightfix_REST {

	const NS = 'brightfix/v1';

	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function permission() {
		return Brightfix_Util::can() ? true : new WP_Error( 'rest_forbidden', __( 'You are not allowed to use Brightfix.', 'brightfix' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/** Wrap a callback so an unexpected exception becomes a JSON error, never a fatal. */
	private static function guard( callable $fn ): callable {
		return static function ( WP_REST_Request $req ) use ( $fn ) {
			try {
				return $fn( $req );
			} catch ( \Throwable $e ) {
				Brightfix_Util::log( 'Brightfix REST error: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() );
				return new WP_Error( 'brightfix_internal', __( 'Internal error: ', 'brightfix' ) . $e->getMessage(), array( 'status' => 500 ) );
			}
		};
	}

	private static function err( WP_Error $e, int $status ) {
		$data = $e->get_error_data();
		$data = is_array( $data ) ? $data : array();
		if ( ! isset( $data['status'] ) ) {
			$data['status'] = $status;
		}
		return new WP_Error( $e->get_error_code(), $e->get_error_message(), $data );
	}

	public static function routes(): void {
		$perm = array( __CLASS__, 'permission' );

		// Donation prompt choice (per administrator): later / done / clicked.
		register_rest_route(
			self::NS,
			'/donate',
			array(
				'methods'             => 'POST',
				'permission_callback' => $perm,
				'callback'            => self::guard( array( 'Brightfix_Donate', 'rest' ) ),
				'args'                => array(
					'action' => array( 'type' => 'string', 'required' => true, 'enum' => Brightfix_Donate::ACTIONS ),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/chat',
			array(
				'methods'             => 'POST',
				'permission_callback' => $perm,
				'callback'            => self::guard( array( __CLASS__, 'chat' ) ),
				'args'                => array(
					'messages' => array( 'type' => 'array', 'required' => true ),
					'step'     => array( 'type' => 'integer', 'default' => 0, 'minimum' => 0 ),
					'effort'    => array( 'type' => 'string', 'enum' => array( '', 'default', 'low', 'medium', 'high', 'xhigh', 'max' ), 'default' => '' ),
					'thread_id' => array( 'type' => 'string', 'default' => '', 'pattern' => '^(t[a-f0-9]{12})?$' ),
					'retry'     => array( 'type' => 'boolean', 'default' => false ),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/audit',
			array(
				array(
					'methods'             => 'POST',
					'permission_callback' => $perm,
					'callback'            => self::guard( array( __CLASS__, 'audit' ) ),
					'args'                => array( 'force' => array( 'type' => 'boolean', 'default' => false ) ),
				),
				// The last audit, as shown on screen (kept until the next run).
				array( 'methods' => 'GET', 'permission_callback' => $perm, 'callback' => self::guard( array( __CLASS__, 'audit_last' ) ) ),
			)
		);
		register_rest_route(
			self::NS,
			'/audit/sent',
			array(
				'methods'             => 'POST',
				'permission_callback' => $perm,
				'callback'            => self::guard( array( __CLASS__, 'audit_sent' ) ),
				'args'                => array(
					'keys'      => array( 'type' => 'array', 'required' => true, 'items' => array( 'type' => 'string' ), 'maxItems' => 200 ),
					'thread_id' => array( 'type' => 'string', 'default' => '' ),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/test',
			array(
				'methods'             => 'POST',
				'permission_callback' => $perm,
				'callback'            => self::guard( array( __CLASS__, 'test' ) ),
				'args'                => array(
					'form'  => array( 'type' => 'object', 'default' => array() ),
					'stage' => array( 'type' => 'string', 'enum' => array( 'all', 'prepare', 'call' ), 'default' => 'all' ),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/models',
			array(
				'methods'             => 'POST',
				'permission_callback' => $perm,
				'callback'            => self::guard( array( __CLASS__, 'models' ) ),
				'args'                => array(
					'form'    => array( 'type' => 'object', 'default' => array() ),
					'refresh' => array( 'type' => 'boolean', 'default' => false ),
				),
			)
		);
		register_rest_route( self::NS, '/consent', array( 'methods' => 'GET', 'permission_callback' => $perm, 'callback' => self::guard( array( __CLASS__, 'consent' ) ) ) );
		register_rest_route(
			self::NS,
			'/consent/withdraw',
			array(
				'methods'             => 'POST',
				'permission_callback' => $perm,
				'callback'            => self::guard( array( __CLASS__, 'consent_withdraw' ) ),
				'args'                => array( 'provider' => array( 'type' => 'string', 'enum' => array( 'anthropic', 'gemini', 'plugin' ), 'required' => true ) ),
			)
		);
		register_rest_route(
			self::NS,
			'/consent/email',
			array(
				'methods'             => 'POST',
				'permission_callback' => $perm,
				'callback'            => self::guard( array( __CLASS__, 'consent_email' ) ),
				'args'                => array( 'provider' => array( 'type' => 'string', 'enum' => array( 'anthropic', 'gemini' ), 'required' => true ) ),
			)
		);
		register_rest_route( self::NS, '/proposals', array( 'methods' => 'GET', 'permission_callback' => $perm, 'callback' => self::guard( array( __CLASS__, 'proposals' ) ) ) );
		register_rest_route(
			self::NS,
			'/proposals/(?P<id>p[a-z0-9]{6,20})/(?P<action>approve|reject|undo|check|snooze|restore|delete|block|unblock|continue|keep-rule|suggest-rule)',
			array(
				'methods'             => 'POST',
				'permission_callback' => $perm,
				'callback'            => self::guard( array( __CLASS__, 'proposal_action' ) ),
				'args'                => array(
					'force'       => array( 'type' => 'boolean', 'default' => false ),
					'snoozed'     => array( 'type' => 'boolean', 'default' => true ),
					'keep_rule'   => array( 'type' => 'boolean', 'default' => false ),
					'rule_action' => array( 'type' => 'string', 'enum' => array( 'hold', 'spam' ), 'default' => 'hold' ),
					'pause_rule'  => array( 'type' => 'boolean', 'default' => false ),
					'size'        => array( 'type' => 'integer', 'default' => 0, 'minimum' => 0, 'maximum' => 500 ),
				),
			)
		);

		// Saved comment rules (2.7.0): list, change, pause, delete, test, re-check approved, caught, release.
		register_rest_route(
			self::NS,
			'/rules',
			array(
				array( 'methods' => 'GET', 'permission_callback' => $perm, 'callback' => self::guard( array( __CLASS__, 'rules' ) ) ),
				array(
					'methods'             => 'POST',
					'permission_callback' => $perm,
					'callback'            => self::guard( array( __CLASS__, 'rule_create' ) ),
					'args'                => array(
						'name'     => array( 'type' => 'string', 'required' => true ),
						'action'   => array( 'type' => 'string', 'enum' => array( 'hold', 'spam' ), 'default' => 'hold' ),
						'criteria' => array( 'type' => 'object', 'required' => true ),
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/rules/(?P<id>r[a-f0-9]{10})',
			array(
				array(
					'methods'             => 'POST',
					'permission_callback' => $perm,
					'callback'            => self::guard( array( __CLASS__, 'rule_update' ) ),
					'args'                => array(
						'name'     => array( 'type' => 'string' ),
						'action'   => array( 'type' => 'string', 'enum' => array( 'hold', 'spam' ) ),
						'status'   => array( 'type' => 'string', 'enum' => array( 'on', 'paused' ) ),
						'criteria' => array( 'type' => 'object' ),
					),
				),
				array( 'methods' => 'DELETE', 'permission_callback' => $perm, 'callback' => self::guard( array( __CLASS__, 'rule_delete' ) ) ),
			)
		);
		register_rest_route( self::NS, '/rules/(?P<id>r[a-f0-9]{10})/(?P<action>test|check-approved|caught|release|cleanup)', array( 'methods' => 'POST', 'permission_callback' => $perm, 'callback' => self::guard( array( __CLASS__, 'rule_action' ) ) ) );

		// Many at once (Approve / Reject / Restore / Delete / Block / Unblock selected).
		register_rest_route(
			self::NS,
			'/proposals/bulk',
			array(
				'methods'             => 'POST',
				'permission_callback' => $perm,
				'callback'            => self::guard( array( __CLASS__, 'proposals_bulk' ) ),
				'args'                => array(
					'action' => array( 'type' => 'string', 'required' => true, 'enum' => Brightfix_Proposals::BULK_ACTIONS ),
					'ids'    => array( 'type' => 'array', 'required' => true, 'items' => array( 'type' => 'string' ), 'maxItems' => 50 ),
				),
			)
		);

		// Danger zone: clear the assistant's data only (settings and keys stay).
		register_rest_route(
			self::NS,
			'/clear',
			array(
				'methods'             => 'POST',
				'permission_callback' => $perm,
				'callback'            => self::guard( array( __CLASS__, 'clear' ) ),
				'args'                => array(
					'parts' => array( 'type' => 'array', 'required' => true, 'items' => array( 'type' => 'string', 'enum' => Brightfix_Install::CLEAR_PARTS ), 'minItems' => 1 ),
				),
			)
		);

		// Settings: remove one saved secret now; reset the whole plugin.
		register_rest_route(
			self::NS,
			'/settings/remove-secret',
			array(
				'methods'             => 'POST',
				'permission_callback' => $perm,
				'callback'            => self::guard( array( __CLASS__, 'remove_secret' ) ),
				'args'                => array( 'secret' => array( 'type' => 'string', 'required' => true, 'enum' => array( 'api_key', 'gemini_key', 'proxy_token' ) ) ),
			)
		);
		register_rest_route(
			self::NS,
			'/reset',
			array(
				'methods'             => 'POST',
				'permission_callback' => $perm,
				'callback'            => self::guard( array( __CLASS__, 'reset' ) ),
				'args'                => array( 'confirm' => array( 'type' => 'string', 'required' => true ) ),
			)
		);

		// Saved chats.
		register_rest_route(
			self::NS,
			'/threads',
			array(
				array( 'methods' => 'GET', 'permission_callback' => $perm, 'callback' => self::guard( array( __CLASS__, 'threads' ) ), 'args' => array( 'q' => array( 'type' => 'string', 'default' => '' ) ) ),
				array(
					'methods'             => 'DELETE',
					'permission_callback' => $perm,
					'callback'            => self::guard( array( __CLASS__, 'threads_delete_all' ) ),
					'args'                => array( 'everyone' => array( 'type' => 'boolean', 'default' => false ) ),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/threads/(?P<id>t[a-f0-9]{12})',
			array(
				array( 'methods' => 'GET', 'permission_callback' => $perm, 'callback' => self::guard( array( __CLASS__, 'thread' ) ) ),
				array( 'methods' => 'DELETE', 'permission_callback' => $perm, 'callback' => self::guard( array( __CLASS__, 'thread_delete' ) ) ),
			)
		);

		// Switch model after a "busy" suggestion (Apply).
		register_rest_route(
			self::NS,
			'/model',
			array(
				'methods'             => 'POST',
				'permission_callback' => $perm,
				'callback'            => self::guard( array( __CLASS__, 'model_switch' ) ),
				'args'                => array(
					'model'     => array( 'type' => 'string', 'required' => true ),
					'thread_id' => array( 'type' => 'string', 'default' => '' ),
				),
			)
		);

		// Suggestions: list, ⏱ Later on a next step, and Done / Dismiss / Reopen / "Ask AI to fix" clicked.
		register_rest_route( self::NS, '/suggestions', array(
			array( 'methods' => 'GET', 'permission_callback' => $perm, 'callback' => self::guard( array( __CLASS__, 'suggestions' ) ) ),
			array(
				'methods'             => 'POST',
				'permission_callback' => $perm,
				'callback'            => self::guard( array( __CLASS__, 'suggestion_add' ) ),
				'args'                => array(
					'label'     => array( 'type' => 'string', 'required' => true ),
					'prompt'    => array( 'type' => 'string', 'required' => true ),
					'thread_id' => array( 'type' => 'string', 'default' => '' ),
				),
			),
		) );
		register_rest_route( self::NS, '/suggestions/(?P<id>s[a-f0-9]{10})/(?P<action>done|dismiss|reopen|asked)', array( 'methods' => 'POST', 'permission_callback' => $perm, 'callback' => self::guard( array( __CLASS__, 'suggestion_action' ) ) ) );
	}

	/** Text of the last user message (the one just sent). */
	private static function last_user_text( array $msgs ): string {
		$m = end( $msgs );
		if ( ! is_array( $m ) || 'user' !== ( $m['role'] ?? '' ) ) {
			return '';
		}
		$c = $m['content'] ?? '';
		if ( is_string( $c ) ) {
			return $c;
		}
		$t = '';
		foreach ( (array) $c as $b ) {
			if ( is_array( $b ) && 'text' === ( $b['type'] ?? '' ) ) {
				$t .= (string) ( $b['text'] ?? '' );
			}
		}
		return $t;
	}

	public static function chat( WP_REST_Request $req ) {
		$msgs = $req->get_param( 'messages' );
		if ( ! is_array( $msgs ) || ! $msgs ) {
			return new WP_Error( 'brightfix_bad', __( 'No messages.', 'brightfix' ), array( 'status' => 400 ) );
		}
		@set_time_limit( max( 60, (int) Brightfix_Settings::get( 'request_timeout' ) + 30 ) ); // phpcs:ignore
		$step = (int) $req->get_param( 'step' );
		$eff  = (string) $req->get_param( 'effort' );

		// Saved chat: continue it, or start one with the first message.
		$tid    = (string) $req->get_param( 'thread_id' );
		$events = array();
		if ( Brightfix_Threads::enabled() ) {
			if ( '' !== $tid && ! Brightfix_Threads::owns( $tid ) ) {
				$tid = ''; // Deleted or expired meanwhile: start a new saved chat.
			}
			$text = 0 === $step ? self::last_user_text( $msgs ) : '';
			if ( '' === $tid && '' !== $text ) {
				$tid = Brightfix_Threads::create( $text );
			}
			// A retry (e.g. after switching model) re-sends the same message: show it once.
			if ( '' !== $text && ! $req->get_param( 'retry' ) ) {
				$events[] = array( 'k' => 'user', 'text' => $text );
			}
		} else {
			$tid = '';
		}

		Brightfix_Proposals::$thread     = $tid;
		Brightfix_Proposals::$superseded = array();
		$out                             = Brightfix_Chat::step( $msgs, $step, '' === $eff ? null : $eff );
		Brightfix_Proposals::$thread     = '';

		if ( is_wp_error( $out ) ) {
			if ( '' !== $tid ) {
				$events[] = array( 'k' => 'error', 'text' => $out->get_error_message() );
				Brightfix_Threads::save_step( $tid, null, $events );
			}
			$e    = self::err( $out, in_array( $out->get_error_code(), array( 'brightfix_bad', 'brightfix_long' ), true ) ? 400 : 502 );
			$data = (array) $e->get_error_data();
			$data['thread_id'] = $tid;
			// Busy / over its limit: suggest other models (the user decides: Apply or Decline).
			$why = Brightfix_API::busy_reason( $out );
			if ( '' !== $why ) {
				$cur = Brightfix_Settings::active_model();
				Brightfix_API::mark_busy( $cur );
				$alt = Brightfix_API::alternatives( $cur );
				if ( $alt ) {
					$data['suggest'] = array( 'reason' => $why, 'current' => $cur, 'models' => $alt );
				}
			}
			return new WP_Error( $e->get_error_code(), $e->get_error_message(), $data );
		}
		// Waiting proposals this step replaced with a newer version (same page/field): never show
		// them as new cards, and tell the chat so it marks older cards as replaced.
		$sup              = Brightfix_Proposals::$superseded;
		$out['proposals'] = array_values( array_filter( $out['proposals'], static fn( $p ) => ! in_array( $p['id'], $sup, true ) ) );
		$out['superseded'] = $sup;
		if ( '' !== $tid ) {
			$events[] = array( 'k' => 'ai', 'turns' => $out['turns'], 'proposals' => array_column( $out['proposals'], 'id' ) );
			Brightfix_Threads::save_step( $tid, $out['messages'], $events );
		}
		$out['thread_id']   = $tid;
		$out['usage_today'] = Brightfix_Usage::summary();
		return rest_ensure_response( $out );
	}

	/** Audit for the screen: each finding also says how it gets fixed. */
	private static function audit_view( array $audit ): array {
		$audit['findings'] = Brightfix_Audit::with_fix_info( (array) ( $audit['findings'] ?? array() ) );
		return $audit;
	}

	const LAST_AUDIT = 'brightfix_last_audit';
	const AUDIT_SENT = 'brightfix_audit_sent';
	const AUDIT_SEEN = 'brightfix_audit_seen';

	/** When each finding was first noticed (kept across runs; forgotten 90 days after it was last seen). */
	private static function stamp_seen( array $audit, int $now ): array {
		$seen = get_option( self::AUDIT_SEEN, array() );
		$seen = is_array( $seen ) ? $seen : array();
		foreach ( $audit['findings'] as &$f ) {
			$k               = $f['key'];
			$first           = (int) ( $seen[ $k ]['first'] ?? $now );
			$seen[ $k ]      = array( 'first' => $first, 'last' => $now );
			$f['first_seen'] = $first;
		}
		unset( $f );
		$seen = array_filter( $seen, static fn( $v ) => (int) ( $v['last'] ?? 0 ) > $now - 90 * DAY_IN_SECONDS );
		update_option( self::AUDIT_SEEN, $seen, false );
		return $audit;
	}

	private static function with_seen( array $audit ): array {
		$seen = get_option( self::AUDIT_SEEN, array() );
		foreach ( $audit['findings'] as &$f ) {
			$f['first_seen'] = (int) ( ( is_array( $seen ) ? $seen : array() )[ $f['key'] ]['first'] ?? ( $f['first_seen'] ?? 0 ) );
		}
		unset( $f );
		return $audit;
	}

	/** Same key for the same finding on screen and on the server. */
	public static function finding_key( array $f ): string {
		return substr( md5( ( $f['severity'] ?? '' ) . '|' . ( $f['area'] ?? '' ) . '|' . ( $f['message'] ?? '' ) ), 0, 16 );
	}

	private static function with_keys( array $audit ): array {
		foreach ( $audit['findings'] as &$f ) {
			$f['key'] = self::finding_key( $f );
		}
		unset( $f );
		return $audit;
	}

	public static function audit( WP_REST_Request $req ) {
		$now = time();
		$out = array(
			'audit'  => self::stamp_seen( self::with_keys( self::audit_view( Brightfix_Audit::run( array( 'all' ), (bool) $req->get_param( 'force' ) ) ) ), $now ),
			'site'   => Brightfix_Audit::site_info(),
			'ran_at' => $now,
		);
		// Keep it, so the results (and what you already sent to the AI) are still there next time.
		update_option( self::LAST_AUDIT, $out, false );
		$out['sent'] = (object) self::sent_map();
		return rest_ensure_response( $out );
	}

	public static function audit_last() {
		$last = get_option( self::LAST_AUDIT );
		if ( ! is_array( $last ) || empty( $last['audit'] ) ) {
			return rest_ensure_response( array( 'none' => true ) );
		}
		// Re-apply the fix wording (follows the AI you selected now).
		$last['audit']['findings'] = Brightfix_Audit::with_fix_info( (array) $last['audit']['findings'] );
		$last['audit']             = self::with_seen( self::with_keys( $last['audit'] ) );
		$last['sent']              = (object) self::sent_map();
		return rest_ensure_response( $last );
	}

	private static function sent_map(): array {
		$v = get_option( self::AUDIT_SENT, array() );
		return is_array( $v ) ? $v : array();
	}

	/** Remember which findings were sent to the AI ("Fix" / "Fix all"), and in which chat. */
	public static function audit_sent( WP_REST_Request $req ) {
		$map = self::sent_map();
		$tid = (string) $req->get_param( 'thread_id' );
		$tid = Brightfix_Threads::valid_id( $tid ) ? $tid : '';
		foreach ( (array) $req->get_param( 'keys' ) as $k ) {
			$k = preg_replace( '/[^a-f0-9]/', '', (string) $k );
			if ( 16 !== strlen( $k ) ) {
				continue;
			}
			$map[ $k ] = array( 'at' => time(), 'thread_id' => '' !== $tid ? $tid : (string) ( $map[ $k ]['thread_id'] ?? '' ) );
		}
		if ( count( $map ) > 500 ) {
			uasort( $map, static fn( $a, $b ) => $b['at'] <=> $a['at'] );
			$map = array_slice( $map, 0, 500, true );
		}
		update_option( self::AUDIT_SENT, $map, false );
		return rest_ensure_response( array( 'sent' => (object) $map ) );
	}

	/**
	 * Tests the connection with the values currently in the settings form (unsaved),
	 * falling back to saved values for blank secret fields. Always 200 with a
	 * step-by-step report so the screen can show exactly what failed.
	 */
	/**
	 * Ticking every agreement box and clicking Test / loading models is an explicit
	 * agreement, so it is recorded (server-side, for this logged-in admin) right away.
	 */
	private static function consent_from_form( $form, array $conn ): void {
		if ( is_array( $form ) ) {
			Brightfix_Consent::accept( $form, (string) $conn['provider'], 'form' );
		}
	}

	public static function consent() {
		return rest_ensure_response( array( 'consent' => Brightfix_Consent::view(), 'version' => Brightfix_Consent::VERSION ) );
	}

	/** E-mails the logged-in admin their own copy of the agreement (never anyone else). */
	public static function consent_email( WP_REST_Request $req ) {
		$r = Brightfix_Consent::email( (string) $req->get_param( 'provider' ) );
		if ( is_wp_error( $r ) ) {
			return self::err( $r, 400 );
		}
		return rest_ensure_response( array( 'sent' => true, 'to' => $r ) );
	}

	public static function consent_withdraw( WP_REST_Request $req ) {
		$p = (string) $req->get_param( 'provider' );
		return rest_ensure_response( array( 'withdrawn' => Brightfix_Consent::withdraw( $p ), 'consent' => Brightfix_Consent::view() ) );
	}

	public static function test( WP_REST_Request $req ) {
		$form = $req->get_param( 'form' );
		$conn = is_array( $form ) && $form ? Brightfix_Settings::connection_from_form( $form ) : Brightfix_API::connection();
		self::consent_from_form( $form, $conn );
		@set_time_limit( max( 60, (int) $conn['timeout'] + 30 ) ); // phpcs:ignore
		$out           = Brightfix_API::diagnose( $conn, (string) $req->get_param( 'stage' ) );
		$out['source'] = ( is_array( $form ) && $form ) ? 'form' : 'saved';
		return rest_ensure_response( $out );
	}

	/** Live list of models for the dropdown, using the (unsaved) form's connection. */
	public static function models( WP_REST_Request $req ) {
		$form = $req->get_param( 'form' );
		$conn = is_array( $form ) && $form ? Brightfix_Settings::connection_from_form( $form ) : Brightfix_API::connection();
		self::consent_from_form( $form, $conn );
		$r    = Brightfix_API::fetch_models( $conn, (bool) $req->get_param( 'refresh' ) );
		if ( is_wp_error( $r ) ) {
			return rest_ensure_response( array( 'ok' => false, 'error' => $r->get_error_message(), 'code' => $r->get_error_code(), 'saved' => (string) Brightfix_Settings::get( 'model' ) ) );
		}
		return rest_ensure_response(
			array(
				'ok'         => true,
				'models'     => $r['models'],
				'fetched_at' => $r['fetched_at'],
				'cached'     => $r['cached'],
				'saved'      => (string) Brightfix_Settings::get( 'model' ),
			)
		);
	}

	public static function proposals() {
		return rest_ensure_response(
			array(
				'proposals' => Brightfix_Proposals::list_views(),
				'suggestions' => Brightfix_Suggestions::list_views(),
				'threads'   => Brightfix_Threads::enabled() ? Brightfix_Threads::list() : array(),
			)
		);
	}

	public static function threads( WP_REST_Request $req ) {
		$q = trim( sanitize_text_field( (string) $req->get_param( 'q' ) ) );
		return rest_ensure_response(
			array(
				'enabled' => Brightfix_Threads::enabled(),
				'days'    => Brightfix_Threads::days(),
				'q'       => $q,
				'threads' => Brightfix_Threads::enabled() ? ( '' !== $q ? Brightfix_Threads::search( $q ) : Brightfix_Threads::list() ) : array(),
			)
		);
	}

	public static function thread( WP_REST_Request $req ) {
		$t = Brightfix_Threads::get( (string) $req['id'] );
		return $t ? rest_ensure_response( $t ) : new WP_Error( 'brightfix_404', __( 'This chat no longer exists (it may have expired).', 'brightfix' ), array( 'status' => 404 ) );
	}

	public static function thread_delete( WP_REST_Request $req ) {
		return rest_ensure_response( array( 'deleted' => Brightfix_Threads::delete( (string) $req['id'] ) ) );
	}

	public static function threads_delete_all( WP_REST_Request $req ) {
		return rest_ensure_response( array( 'deleted' => Brightfix_Threads::delete_all( (bool) $req->get_param( 'everyone' ) ) ) );
	}

	public static function proposals_bulk( WP_REST_Request $req ) {
		return rest_ensure_response( array( 'results' => Brightfix_Proposals::bulk( (string) $req->get_param( 'action' ), (array) $req->get_param( 'ids' ) ) ) );
	}

	public static function remove_secret( WP_REST_Request $req ) {
		$which = (string) $req->get_param( 'secret' );
		return rest_ensure_response( array( 'removed' => Brightfix_Settings::remove_secret( $which ), 'secret' => $which ) );
	}

	public static function clear( WP_REST_Request $req ) {
		return rest_ensure_response( array( 'cleared' => Brightfix_Install::clear_data( (array) $req->get_param( 'parts' ) ) ) );
	}

	public static function reset( WP_REST_Request $req ) {
		if ( 'RESET' !== (string) $req->get_param( 'confirm' ) ) {
			return new WP_Error( 'brightfix_confirm', __( 'Reset was not confirmed.', 'brightfix' ), array( 'status' => 400 ) );
		}
		Brightfix_Install::reset();
		return rest_ensure_response( array( 'reset' => true ) );
	}

	public static function model_switch( WP_REST_Request $req ) {
		$old = Brightfix_Settings::active_model();
		$r   = Brightfix_API::switch_model( (string) $req->get_param( 'model' ) );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$tid = (string) $req->get_param( 'thread_id' );
		if ( '' !== $tid && Brightfix_Threads::owns( $tid ) ) {
			/* translators: 1: old model, 2: new model */
			Brightfix_Threads::save_step( $tid, null, array( array( 'k' => 'notice', 'text' => sprintf( __( 'Switched model: %1$s → %2$s', 'brightfix' ), $old, $r ) ) ) );
		}
		return rest_ensure_response(
			array(
				'model'        => $r,
				'previous'     => $old,
				'effortLevels' => Brightfix_API::effort_levels( $r ),
			)
		);
	}

	public static function suggestions() {
		return rest_ensure_response( array( 'suggestions' => Brightfix_Suggestions::list_views() ) );
	}

	public static function suggestion_add( WP_REST_Request $req ) {
		$r = Brightfix_Suggestions::add_step( (string) $req->get_param( 'label' ), (string) $req->get_param( 'prompt' ), (string) $req->get_param( 'thread_id' ) );
		return is_wp_error( $r ) ? $r : rest_ensure_response( array( 'item' => $r, 'suggestions' => Brightfix_Suggestions::list_views() ) );
	}

	public static function suggestion_action( WP_REST_Request $req ) {
		$r = Brightfix_Suggestions::action( (string) $req['id'], (string) $req['action'] );
		return is_wp_error( $r ) ? $r : rest_ensure_response( $r );
	}

	public static function rules() {
		if ( ! current_user_can( 'moderate_comments' ) ) {
			return self::err( new WP_Error( 'brightfix_cap', __( 'You are not allowed to moderate comments.', 'brightfix' ) ), 403 );
		}
		return rest_ensure_response( array( 'rules' => Brightfix_Comment_Rules::views() ) );
	}

	/** "+ New rule" in the Rules tab (no AI). */
	public static function rule_create( WP_REST_Request $req ) {
		if ( ! current_user_can( 'moderate_comments' ) ) {
			return self::err( new WP_Error( 'brightfix_cap', __( 'You are not allowed to moderate comments.', 'brightfix' ) ), 403 );
		}
		$id = Brightfix_Comment_Rules::save_rule( array( 'name' => (string) $req->get_param( 'name' ), 'action' => (string) $req->get_param( 'action' ), 'criteria' => (array) $req->get_param( 'criteria' ) ) );
		return is_wp_error( $id ) ? self::err( $id, 400 ) : rest_ensure_response( Brightfix_Comment_Rules::rule_view( Brightfix_Comment_Rules::get( $id ) ) );
	}

	public static function rule_update( WP_REST_Request $req ) {
		if ( ! current_user_can( 'moderate_comments' ) ) {
			return self::err( new WP_Error( 'brightfix_cap', __( 'You are not allowed to moderate comments.', 'brightfix' ) ), 403 );
		}
		$in = array_filter( array( 'name' => $req->get_param( 'name' ), 'action' => $req->get_param( 'action' ), 'status' => $req->get_param( 'status' ), 'criteria' => $req->get_param( 'criteria' ) ), static fn( $v ) => null !== $v );
		$r  = Brightfix_Comment_Rules::update_rule( (string) $req['id'], $in );
		return is_wp_error( $r ) ? self::err( $r, 400 ) : rest_ensure_response( $r );
	}

	public static function rule_delete( WP_REST_Request $req ) {
		if ( ! current_user_can( 'moderate_comments' ) ) {
			return self::err( new WP_Error( 'brightfix_cap', __( 'You are not allowed to moderate comments.', 'brightfix' ) ), 403 );
		}
		return Brightfix_Comment_Rules::delete_rule( (string) $req['id'] )
			? rest_ensure_response( array( 'deleted' => true ) )
			: self::err( new WP_Error( 'brightfix_404', __( 'Rule not found.', 'brightfix' ) ), 404 );
	}

	public static function rule_action( WP_REST_Request $req ) {
		if ( ! current_user_can( 'moderate_comments' ) ) {
			return self::err( new WP_Error( 'brightfix_cap', __( 'You are not allowed to moderate comments.', 'brightfix' ) ), 403 );
		}
		$id = (string) $req['id'];
		$r  = Brightfix_Comment_Rules::get( $id );
		if ( ! $r ) {
			return self::err( new WP_Error( 'brightfix_404', __( 'Rule not found.', 'brightfix' ) ), 404 );
		}
		switch ( (string) $req['action'] ) {
			case 'test':
				return rest_ensure_response( Brightfix_Comment_Rules::test( $id ) );
			case 'caught':
				return rest_ensure_response( array( 'items' => Brightfix_Comment_Rules::caught( $id ) ) );
			case 'release':
				return rest_ensure_response( Brightfix_Comment_Rules::release( $id ) );
			case 'cleanup':
				$cp = Brightfix_Comment_Rules::cleanup_from_rule( $id );
				if ( is_wp_error( $cp ) ) {
					return self::err( $cp, 'brightfix_noop' === $cp->get_error_code() ? 409 : 400 );
				}
				return rest_ensure_response( Brightfix_Proposals::view( Brightfix_Proposals::get( $cp ) ) );
		}
		// Re-check APPROVED comments with this rule: a separate card in Approvals, nothing changes yet.
		$pid = Brightfix_Comment_Rules::propose( (array) $r['criteria'], 'spam' === $r['action'] ? 'spam' : 'unapprove', 'approved', $r['name'], __( 'Re-check of approved comments, asked from the Rules tab.', 'brightfix' ), $id );
		if ( is_wp_error( $pid ) ) {
			return self::err( $pid, 'brightfix_noop' === $pid->get_error_code() ? 409 : 400 );
		}
		return rest_ensure_response( Brightfix_Proposals::view( Brightfix_Proposals::get( $pid ) ) );
	}

	/** "Make a rule from these" on a "Mark N comments as spam / Trash" card. */
	private static function suggest_rule( string $id ) {
		$p = Brightfix_Proposals::get( $id );
		if ( ! $p || 'comment_status' !== $p['type'] || ! in_array( $p['args']['action'] ?? '', array( 'spam', 'trash' ), true ) ) {
			return new WP_Error( 'brightfix_state', __( 'Only a card that marks comments as spam or moves them to the Trash can become a rule.', 'brightfix' ), array( 'status' => 409 ) );
		}
		$s         = Brightfix_Comment_Rules::suggest_from( (array) ( $p['args']['comment_ids'] ?? array() ) );
		$s['name'] = mb_substr( (string) ( $p['reason'] ?: $p['label'] ), 0, 60 );
		return $s;
	}

	public static function proposal_action( WP_REST_Request $req ) {
		$id    = (string) $req['id'];
		$force = (bool) $req->get_param( 'force' );
		$opts  = array( 'keep_rule' => (bool) $req->get_param( 'keep_rule' ), 'rule_action' => (string) $req->get_param( 'rule_action' ), 'pause_rule' => (bool) $req->get_param( 'pause_rule' ) );
		$r     = match ( (string) $req['action'] ) {
			'continue'  => Brightfix_Comment_Rules::step( $id, (int) $req->get_param( 'size' ) ),
			'suggest-rule' => current_user_can( 'moderate_comments' ) ? self::suggest_rule( $id ) : new WP_Error( 'brightfix_cap', __( 'You are not allowed to moderate comments.', 'brightfix' ), array( 'status' => 403 ) ),
			'keep-rule' => current_user_can( 'moderate_comments' ) ? Brightfix_Comment_Rules::keep_rule( $id, (string) $req->get_param( 'rule_action' ) ) : new WP_Error( 'brightfix_cap', __( 'You are not allowed to moderate comments.', 'brightfix' ), array( 'status' => 403 ) ),
			'approve'  => Brightfix_Proposals::apply( $id, $force, $opts ),
			'reject'  => Brightfix_Proposals::reject( $id ),
			'check'   => Brightfix_Proposals::check( $id ),
			'snooze'  => Brightfix_Proposals::snooze( $id, (bool) $req->get_param( 'snoozed' ) ),
			'restore' => Brightfix_Proposals::restore( $id ),
			'delete'  => Brightfix_Proposals::remove( $id ),
			'block'   => Brightfix_Proposals::block( $id ),
			'unblock' => Brightfix_Proposals::unblock( $id ),
			default   => Brightfix_Proposals::undo( $id, $force, $opts ),
		};
		return is_wp_error( $r ) ? self::err( $r, 400 ) : rest_ensure_response( $r );
	}
}
