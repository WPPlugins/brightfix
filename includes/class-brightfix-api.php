<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Talks to the Anthropic Messages API, either directly or through a proxy/gateway
 * that accepts the same request body. Also produces step-by-step diagnostics for
 * the "Test connection" button, using unsaved form values if given.
 */
final class Brightfix_API {

	// phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration -- the site owner's own Anthropic key or proxy/gateway; also runs on WordPress 6.5+ (the WordPress AI Client needs 7.0).
	const ENDPOINT = 'https://api.anthropic.com/v1/messages';

	/* ------------------------------------------------------------------ */
	/* Connection config                                                   */
	/* ------------------------------------------------------------------ */

	/** Connection settings from the saved options (constants win). */
	public static function connection( array $override = array() ): array {
		$s    = Brightfix_Settings::all();
		$conn = array(
			'provider'      => Brightfix_Settings::provider(),
			'gemini_key'    => Brightfix_Settings::gemini_key(),
			'gemini_model'  => (string) $s['gemini_model'],
			'mode'          => $s['auth_mode'],
			'api_key'       => Brightfix_Settings::api_key(),
			'workspace_id'  => Brightfix_Settings::workspace_id(),
			'proxy_url'     => Brightfix_Settings::proxy_url(),
			'proxy_token'   => Brightfix_Settings::proxy_token(),
			'auth_header'   => $s['proxy_auth_header'],
			'custom_header' => $s['proxy_custom_header'],
			'allow_private' => (bool) $s['proxy_allow_private'] || ( defined( 'BRIGHTFIX_PROXY_URL' ) && BRIGHTFIX_PROXY_URL ) || (bool) apply_filters( 'brightfix_allow_internal_proxy', false ),
			'timeout'       => (int) $s['request_timeout'],
			'model'         => (string) $s['model'],
			'effort'        => (string) $s['effort'],
		);
		foreach ( $override as $k => $v ) {
			if ( array_key_exists( $k, $conn ) && null !== $v ) {
				$conn[ $k ] = $v;
			}
		}
		return $conn;
	}

	/**
	 * People often paste the gateway's base URL. Accept https://gw/ and https://gw/v1
	 * and turn them into https://gw/v1/messages. Any other path is used as typed.
	 */
	public static function normalize_url( string $url ): string {
		$url = trim( $url );
		if ( '' === $url ) {
			return '';
		}
		$p    = wp_parse_url( $url );
		$path = rtrim( (string) ( $p['path'] ?? '' ), '/' );
		if ( '' === $path ) {
			$new = '/v1/messages';
		} elseif ( preg_match( '#/v1$#', $path ) ) {
			$new = $path . '/messages';
		} else {
			return $url;
		}
		$base = ( $p['scheme'] ?? 'https' ) . '://' . ( $p['host'] ?? '' ) . ( isset( $p['port'] ) ? ':' . $p['port'] : '' );
		return $base . $new . ( isset( $p['query'] ) ? '?' . $p['query'] : '' );
	}

	/** @return array{url:string,headers:array}|WP_Error */
	private static function endpoint( array $c ) {
		$headers = array(
			'Content-Type'      => 'application/json',
			'anthropic-version' => '2023-06-01',
		);
		if ( 'proxy' === $c['mode'] ) {
			$url = self::normalize_url( (string) $c['proxy_url'] );
			if ( '' === $url ) {
				return new WP_Error( 'brightfix_config', __( 'Proxy URL is empty. Enter it in Brightfix → Settings.', 'brightfix' ) );
			}
			$token = (string) $c['proxy_token'];
			if ( '' !== $token ) {
				switch ( $c['auth_header'] ) {
					case 'x-api-key':
						$headers['x-api-key'] = $token;
						break;
					case 'custom':
						if ( '' !== $c['custom_header'] ) {
							$headers[ $c['custom_header'] ] = $token;
						}
						break;
					default:
						$headers['Authorization'] = 'Bearer ' . $token;
				}
			}
			if ( '' !== (string) $c['api_key'] && ! isset( $headers['x-api-key'] ) ) {
				$headers['x-api-key'] = (string) $c['api_key']; // For gateways that pass the key through.
			}
		} else {
			$url = self::ENDPOINT;
			if ( '' === (string) $c['api_key'] ) {
				return new WP_Error( 'brightfix_config', __( 'No API key entered. Paste your Anthropic API key in Brightfix → Settings.', 'brightfix' ) );
			}
			$headers['x-api-key'] = (string) $c['api_key'];
		}
		// Keys that span several workspaces must say which one to act in.
		if ( '' !== (string) ( $c['workspace_id'] ?? '' ) ) {
			$headers['anthropic-workspace-id'] = (string) $c['workspace_id'];
		}
		return array( 'url' => $url, 'headers' => $headers );
	}

	/** Raw HTTP call. Returns the WP HTTP response or WP_Error. */
	private static function http( string $method, string $url, array $headers, ?array $body, array $c ) {
		// Last line of defence: every call to Anthropic or the proxy passes here.
		if ( ! Brightfix_Consent::has( 'anthropic' ) ) {
			return Brightfix_Consent::error( 'anthropic' );
		}
		$args = array(
			'method'  => $method,
			'timeout' => max( 5, (int) $c['timeout'] ),
			'headers' => $headers,
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}
		// "Safe" mode refuses private/internal addresses (SSRF guard) unless the admin
		// said the proxy is on an internal network.
		$safe = 'proxy' === $c['mode'] && ! $c['allow_private'];
		return $safe ? wp_safe_remote_request( $url, $args ) : wp_remote_request( $url, $args );
	}

	/* ------------------------------------------------------------------ */
	/* Main request                                                        */
	/* ------------------------------------------------------------------ */

	/**
	 * @param array      $body     Messages API request body.
	 * @param array|null $conn     Connection override (used by Test connection).
	 * @return array|WP_Error Decoded response body.
	 */
	public static function request( array $body, ?array $conn = null, bool $enforce_budget = true ) {
		if ( $enforce_budget && Brightfix_Usage::over_budget() ) {
			return new WP_Error( 'brightfix_budget', __( 'Daily token budget reached. Raise it in Brightfix → Settings or try again tomorrow (UTC).', 'brightfix' ) );
		}

		// Nothing leaves the site without the admin's recorded agreement for this provider.
		$who = 'gemini' === ( $conn['provider'] ?? Brightfix_Settings::provider() ) ? 'gemini' : 'anthropic';
		if ( ! Brightfix_Consent::has( $who ) ) {
			return Brightfix_Consent::error( $who );
		}

		// Lets tests (or a custom transport) short-circuit the HTTP call.
		$pre = apply_filters( 'brightfix_pre_api_request', null, $body );
		if ( null !== $pre ) {
			if ( is_array( $pre ) ) {
				Brightfix_Usage::add( $pre['usage'] ?? array() );
			}
			return $pre;
		}

		$c = $conn ?? self::connection();

		if ( 'gemini' === ( $c['provider'] ?? 'anthropic' ) ) {
			$out = Brightfix_Gemini::request( $body, $c );
			if ( ! is_wp_error( $out ) ) {
				Brightfix_Usage::add( $out['usage'] ?? array() );
			}
			return $out;
		}

		// Anthropic: drop fields that only the Gemini adapter uses.
		if ( isset( $body['messages'] ) && is_array( $body['messages'] ) ) {
			foreach ( $body['messages'] as &$m ) {
				unset( $m['_gemini_parts'], $m['_gemini_model'] );
				if ( isset( $m['content'] ) && is_array( $m['content'] ) ) {
					foreach ( $m['content'] as &$blk ) {
						if ( is_array( $blk ) ) {
							unset( $blk['_gemini_id'] );
						}
					}
					unset( $blk );
				}
			}
			unset( $m );
		}

		$ep = self::endpoint( $c );
		if ( is_wp_error( $ep ) ) {
			return $ep;
		}
		$res = self::http( 'POST', $ep['url'], $ep['headers'], $body, $c );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'brightfix_http', self::explain_transport( $res, $ep['url'], $c ), array( 'url' => $ep['url'] ) );
		}

		$code = (int) wp_remote_retrieve_response_code( $res );
		$raw  = (string) wp_remote_retrieve_body( $res );
		$data = json_decode( $raw, true );

		// The endpoint doesn't accept effort for this model (e.g. older model or a gateway
		// that strips unknown fields strictly): remember that and retry once without it.
		if ( 400 === $code && isset( $body['output_config']['effort'] ) && is_array( $data ) && preg_match( '/effort|output_config/i', (string) ( $data['error']['message'] ?? '' ) ) ) {
			set_transient( self::no_effort_key( (string) ( $body['model'] ?? '' ) ), 1, DAY_IN_SECONDS );
			unset( $body['output_config']['effort'] );
			if ( ! $body['output_config'] ) {
				unset( $body['output_config'] );
			}
			$res = self::http( 'POST', $ep['url'], $ep['headers'], $body, $c );
			if ( is_wp_error( $res ) ) {
				return new WP_Error( 'brightfix_http', self::explain_transport( $res, $ep['url'], $c ), array( 'url' => $ep['url'] ) );
			}
			$code = (int) wp_remote_retrieve_response_code( $res );
			$raw  = (string) wp_remote_retrieve_body( $res );
			$data = json_decode( $raw, true );
		}

		if ( $code >= 200 && $code < 300 && is_array( $data ) && isset( $data['content'] ) ) {
			Brightfix_Usage::add( is_array( $data['usage'] ?? null ) ? $data['usage'] : array() );
			return $data;
		}
		return new WP_Error( 'brightfix_api', self::explain_response( $code, $raw, $data, $ep['url'], $c ), array( 'status_code' => $code, 'url' => $ep['url'] ) );
	}

	/* ------------------------------------------------------------------ */
	/* Human-readable explanations                                         */
	/* ------------------------------------------------------------------ */

	private static function is_private_host( string $host ): ?bool {
		if ( '' === $host ) {
			return null;
		}
		$ip = filter_var( $host, FILTER_VALIDATE_IP ) ? $host : (string) apply_filters( 'brightfix_resolve_host', gethostbyname( $host ), $host );
		if ( $ip === $host && ! filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return null; // Could not resolve.
		}
		return ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}

	public static function explain_transport( WP_Error $e, string $url, array $c ): string {
		$msg  = $e->get_error_message();
		if ( 'brightfix_consent' === $e->get_error_code() ) {
			return $msg;
		}
		$host = Brightfix_Util::host( $url );

		if ( str_contains( $msg, 'A valid URL was not provided' ) ) {
			if ( 'proxy' === $c['mode'] && ! $c['allow_private'] && true === self::is_private_host( $host ) ) {
				return sprintf( /* translators: %s: proxy URL */ __( 'The proxy "%s" is on a private/internal network address, which is blocked by default. If this is your company gateway, tick "My proxy is on an internal network" in Settings.', 'brightfix' ), $host );
			}
			return sprintf( /* translators: %s: URL */ __( 'WordPress rejected the URL "%s". Check it is a full https:// URL (and, for internal gateways, tick "My proxy is on an internal network").', 'brightfix' ), $url );
		}
		if ( str_contains( $msg, 'blocked requests through HTTP' ) ) {
			return sprintf( /* translators: %s: host name */ __( 'Outgoing requests are blocked by WP_HTTP_BLOCK_EXTERNAL in wp-config.php. Add: define( \'WP_ACCESSIBLE_HOSTS\', \'%s\' );', 'brightfix' ), $host );
		}
		if ( preg_match( '/cURL error 6\b|Could not resolve host/i', $msg ) ) {
			return sprintf( /* translators: 1: host name, 2: technical error message */ __( 'The server cannot resolve "%1$s" (DNS). Check the host name, or ask your host whether outbound DNS/Internet access is allowed. (%2$s)', 'brightfix' ), $host, $msg );
		}
		if ( preg_match( '/cURL error 28\b|timed out/i', $msg ) ) {
			return sprintf( /* translators: 1: host name, 2: timeout in seconds, 3: technical error message */ __( 'Timed out talking to "%1$s". Either outbound traffic is blocked by a firewall, or the reply took longer than the API timeout (%2$d s). (%3$s)', 'brightfix' ), $host, (int) $c['timeout'], $msg );
		}
		if ( preg_match( '/cURL error (7|56)\b|Failed to connect|Connection refused/i', $msg ) ) {
			return sprintf( /* translators: 1: host name, 2: technical error message */ __( 'Could not connect to "%1$s". The host or port is unreachable from this server (firewall, VPN-only gateway, or wrong port). (%2$s)', 'brightfix' ), $host, $msg );
		}
		if ( preg_match( '/cURL error (35|51|58|60|77)\b|SSL|certificate/i', $msg ) ) {
			return sprintf( /* translators: 1: host name, 2: technical error message */ __( 'TLS/SSL problem with "%1$s": the certificate is not trusted by this server (common with internal CAs). Install the CA on the server or use a publicly trusted certificate. (%2$s)', 'brightfix' ), $host, $msg );
		}
		return __( 'Request failed: ', 'brightfix' ) . $msg;
	}

	public static function explain_response( int $code, string $raw, $data, string $url, array $c ): string {
		$api_msg = is_array( $data ) && isset( $data['error']['message'] ) ? (string) $data['error']['message'] : '';
		$type    = is_array( $data ) && isset( $data['error']['type'] ) ? (string) $data['error']['type'] : '';
		$snippet = Brightfix_Util::trunc( trim( wp_strip_all_tags( $raw ) ), 160 );
		$detail  = $api_msg ?: $snippet;

		// Keys not scoped to one workspace (e.g. org-level / identity-linked keys) need anthropic-workspace-id.
		if ( $code >= 400 && false !== stripos( $api_msg, 'workspace' ) ) {
			if ( '' === (string) ( $c['workspace_id'] ?? '' ) ) {
				return __( 'Your API key is not tied to a single workspace, so Anthropic needs to know which workspace to use. Fix: copy the Workspace ID from the Claude Console (Settings → Workspaces) into the "Workspace ID" field and test again — or create a new API key inside a specific workspace and use that instead.', 'brightfix' ) . ' (' . $detail . ')';
			}
			return sprintf( /* translators: 1: workspace ID */ __( 'Anthropic did not accept Workspace ID "%1$s" for this key. Check you copied the full ID from the Claude Console and that this key has access to that workspace. (%2$s)', 'brightfix' ), $c['workspace_id'], $detail );
		}

		if ( $code >= 200 && $code < 300 ) {
			if ( is_array( $data ) && isset( $data['choices'] ) ) {
				return __( 'This endpoint answered in the OpenAI format, not the Anthropic Messages format. Use the gateway\'s Anthropic-compatible endpoint (usually …/v1/messages).', 'brightfix' );
			}
			return sprintf( /* translators: 1: HTTP status code, 2: URL, 3: response excerpt */ __( 'The endpoint answered (HTTP %1$d) but not with a Claude Messages response. Is "%2$s" the Messages endpoint? Response: %3$s', 'brightfix' ), $code, $url, $snippet );
		}
		if ( 401 === $code || 403 === $code || 'authentication_error' === $type || 'permission_error' === $type ) {
			if ( 'proxy' === $c['mode'] ) {
				$sent = '' === (string) $c['proxy_token'] ? __( 'no token', 'brightfix' ) : ( 'x-api-key' === $c['auth_header'] ? 'x-api-key' : ( 'custom' === $c['auth_header'] ? $c['custom_header'] : 'Authorization: Bearer' ) );
				return sprintf( /* translators: 1: HTTP status code, 2: how the token was sent */ __( 'The proxy rejected the credentials (HTTP %1$d). Sent: %2$s. Check the token, or change "Send token as" in Settings (Bearer / x-api-key / custom header). (%3$s)', 'brightfix' ), $code, $sent, $detail );
			}
			return sprintf( /* translators: 1: HTTP status code, 2: error details */ __( 'Anthropic rejected the API key (HTTP %1$d). Check it was copied completely (it starts with sk-ant-) and is active in the Claude Console. (%2$s)', 'brightfix' ), $code, $detail );
		}
		if ( 404 === $code ) {
			if ( 'not_found_error' === $type || false !== stripos( $api_msg, 'model' ) ) {
				return sprintf( /* translators: 1: AI model ID */ __( 'Model "%1$s" is not available on this endpoint. Pick another model in Settings (Test connection lists the available ones when the endpoint supports it). (%2$s)', 'brightfix' ), $c['model'], $detail );
			}
			return sprintf( /* translators: 1: URL, 2: error details */ __( 'Nothing found at "%1$s" (HTTP 404). The URL path is probably wrong; most gateways use …/v1/messages. (%2$s)', 'brightfix' ), $url, $detail );
		}
		if ( 400 === $code ) {
			if ( false !== stripos( $api_msg, 'model' ) ) {
				return sprintf( /* translators: 1: AI model ID, 2: error details */ __( 'The endpoint does not accept model "%1$s". (%2$s)', 'brightfix' ), $c['model'], $detail );
			}
			if ( false !== stripos( $api_msg, 'credit' ) ) {
				return __( 'Your Anthropic account has no credit left. Add credit in the Claude Console. ', 'brightfix' ) . '(' . $detail . ')';
			}
			return sprintf( /* translators: %s: error details */ __( 'The request was rejected (HTTP 400): %s', 'brightfix' ), $detail );
		}
		if ( 429 === $code || 529 === $code || 'overloaded_error' === $type || 'rate_limit_error' === $type ) {
			return __( 'Claude is rate-limited or overloaded right now. Wait a minute and try again.', 'brightfix' ) . ' (' . $detail . ')';
		}
		if ( 405 === $code ) {
			return sprintf( /* translators: %s: URL */ __( 'The URL "%s" does not accept POST requests (HTTP 405). It is probably not the Messages endpoint.', 'brightfix' ), $url );
		}
		if ( $code >= 500 ) {
			return sprintf( /* translators: 1: "proxy" or "API", 2: HTTP status code, 3: error details */ __( 'The %1$s returned a server error (HTTP %2$d). Try again; if it persists, check the gateway logs. (%3$s)', 'brightfix' ), 'proxy' === $c['mode'] ? __( 'proxy', 'brightfix' ) : 'API', $code, $detail );
		}
		return sprintf( /* translators: 1: HTTP status code, 2: error details */ __( 'Unexpected response (HTTP %1$d): %2$s', 'brightfix' ), $code, $detail );
	}

	/* ------------------------------------------------------------------ */
	/* Diagnostics for the Test connection button                          */
	/* ------------------------------------------------------------------ */

	/* ------------------------------------------------------------------ */
	/* Live model list (GET /v1/models)                                    */
	/* ------------------------------------------------------------------ */

	const MODELS_TTL = 6 * HOUR_IN_SECONDS;
	const MODELS_OPT = 'brightfix_models_last'; // Last successful list (for "your model was removed" notices).

	private static function models_cache_key( array $c ): string {
		if ( 'gemini' === ( $c['provider'] ?? '' ) ) {
			return 'brightfix_models_' . md5( 'gemini|' . md5( (string) $c['gemini_key'] ) );
		}
		$ep = self::endpoint( $c );
		$id = is_wp_error( $ep ) ? 'x' : $ep['url'] . '|' . md5( (string) $c['api_key'] . '|' . (string) $c['proxy_token'] ) . '|' . (string) ( $c['workspace_id'] ?? '' );
		return 'brightfix_models_' . md5( $id );
	}

	/** Option holding the last fetched list for a provider. */
	public static function models_opt( ?string $provider = null ): string {
		return 'gemini' === ( $provider ?? Brightfix_Settings::provider() ) ? self::MODELS_OPT . '_gemini' : self::MODELS_OPT;
	}

	/**
	 * Fetch every currently available model, newest first. Retired models are not
	 * listed by the API (by default), so they disappear here automatically; new
	 * models appear as soon as Anthropic (or your gateway) offers them.
	 *
	 * @return array{models:array,fetched_at:int,cached:bool}|WP_Error
	 */
	public static function fetch_models( array $c, bool $refresh = false ) {
		$who = 'gemini' === ( $c['provider'] ?? '' ) ? 'gemini' : 'anthropic';
		if ( ! Brightfix_Consent::has( $who ) ) {
			return Brightfix_Consent::error( $who );
		}
		$key = self::models_cache_key( $c );
		if ( ! $refresh ) {
			$hit = get_transient( $key );
			if ( is_array( $hit ) && ! empty( $hit['models'] ) ) {
				$hit['cached'] = true;
				return $hit;
			}
		}
		if ( 'gemini' === ( $c['provider'] ?? '' ) ) {
			$models = Brightfix_Gemini::list_models( $c );
			if ( is_wp_error( $models ) ) {
				return $models;
			}
			$out = array( 'models' => $models, 'fetched_at' => time(), 'cached' => false );
			set_transient( $key, $out, self::MODELS_TTL );
			update_option( self::models_opt( 'gemini' ), array( 'models' => $models, 'fetched_at' => time() ), false );
			return $out;
		}

		$pre = apply_filters( 'brightfix_pre_models_request', null, $c );
		if ( null !== $pre ) {
			$raw_list = $pre;
		} else {
			$ep = self::endpoint( $c );
			if ( is_wp_error( $ep ) ) {
				return $ep;
			}
			$base = preg_replace( '#/messages(\?.*)?$#', '/models', $ep['url'] );
			if ( ! $base || $base === $ep['url'] ) {
				return new WP_Error( 'brightfix_models', __( 'Cannot work out the models URL from this endpoint. Use "Other model ID…".', 'brightfix' ) );
			}
			$h = $ep['headers'];
			unset( $h['Content-Type'] );
			$raw_list = array();
			$after    = '';
			for ( $page = 0; $page < 5; $page++ ) {
				$url = add_query_arg( array_filter( array( 'limit' => 1000, 'after_id' => $after ) ), $base );
				$res = self::http( 'GET', $url, $h, null, array_merge( $c, array( 'timeout' => min( 20, max( 5, (int) $c['timeout'] ) ) ) ) );
				if ( is_wp_error( $res ) ) {
					return new WP_Error( 'brightfix_models', self::explain_transport( $res, $url, $c ) );
				}
				$code = (int) wp_remote_retrieve_response_code( $res );
				$body = (string) wp_remote_retrieve_body( $res );
				$data = json_decode( $body, true );
				if ( 200 !== $code || ! is_array( $data ) || ! isset( $data['data'] ) || ! is_array( $data['data'] ) ) {
					$why = ( 404 === $code || 405 === $code ) && 'proxy' === $c['mode']
						? __( 'This gateway does not offer a model list (no /v1/models). Choose "Other model ID…" and type the model your gateway expects.', 'brightfix' )
						: self::explain_response( $code, $body, $data, $url, $c );
					return new WP_Error( 'brightfix_models', $why );
				}
				$raw_list = array_merge( $raw_list, $data['data'] );
				if ( empty( $data['has_more'] ) || empty( $data['last_id'] ) ) {
					break;
				}
				$after = (string) $data['last_id'];
			}
		}

		$models = array();
		foreach ( (array) $raw_list as $m ) {
			if ( ! is_array( $m ) || empty( $m['id'] ) ) {
				continue;
			}
			$life = (string) ( $m['lifecycle'] ?? 'active' );
			if ( 'retired' === $life ) {
				continue; // Not callable any more.
			}
			// Supported effort levels from capabilities.effort: null = unknown, [] = not supported.
			$effort = null;
			if ( isset( $m['capabilities'] ) && is_array( $m['capabilities'] ) ) {
				$effort = array();
				$cap    = $m['capabilities']['effort'] ?? null;
				if ( is_array( $cap ) && ! empty( $cap['supported'] ) ) {
					foreach ( array( 'low', 'medium', 'high', 'xhigh', 'max' ) as $lvl ) {
						if ( ! empty( $cap[ $lvl ]['supported'] ) ) {
							$effort[] = $lvl;
						}
					}
				}
			}
			$models[] = array(
				'effort'     => $effort,
				'id'         => sanitize_text_field( (string) $m['id'] ),
				'name'       => sanitize_text_field( (string) ( $m['display_name'] ?? $m['id'] ) ),
				'lifecycle'  => in_array( $life, array( 'active', 'deprecated' ), true ) ? $life : 'active',
				'line'       => sanitize_key( (string) ( $m['line'] ?? '' ) ),
				'created_at' => sanitize_text_field( (string) ( $m['created_at'] ?? '' ) ),
				'retires_at' => sanitize_text_field( (string) ( $m['retires_at'] ?? '' ) ),
				'max_tokens' => isset( $m['max_tokens'] ) && is_numeric( $m['max_tokens'] ) ? (int) $m['max_tokens'] : 0,
			);
		}
		if ( ! $models ) {
			return new WP_Error( 'brightfix_models', __( 'The endpoint returned an empty model list.', 'brightfix' ) );
		}
		$out = array( 'models' => $models, 'fetched_at' => time(), 'cached' => false );
		set_transient( $key, $out, self::MODELS_TTL );
		update_option( self::MODELS_OPT, array( 'models' => $models, 'fetched_at' => time() ), false );
		return $out;
	}

	/** Info about a model from the last fetched list (null if unknown). */
	/* ------------------------------------------------------------------ */
	/* Busy model → suggest another one                                    */
	/* ------------------------------------------------------------------ */

	const BUSY_OPT = 'brightfix_busy_models';

	/** 'busy' (overloaded / high demand / server error), 'quota' (rate or quota limit) or '' . */
	public static function busy_reason( WP_Error $e ): string {
		$d    = $e->get_error_data();
		$code = is_array( $d ) ? (int) ( $d['status_code'] ?? 0 ) : 0;
		$msg  = $e->get_error_message();
		if ( 429 === $code || preg_match( '/quota|rate.?limit|RESOURCE_EXHAUSTED/i', $msg ) ) {
			return 'quota';
		}
		if ( in_array( $code, array( 500, 502, 503, 504, 529 ), true ) || preg_match( '/high demand|overloaded|is busy right now/i', $msg ) ) {
			return 'busy';
		}
		return '';
	}

	/** Remember that a model was busy, so it is not suggested as the alternative for 10 minutes. */
	public static function mark_busy( string $model ): void {
		$v = get_option( self::BUSY_OPT, array() );
		$v = is_array( $v ) ? array_filter( $v, static fn( $t ) => (int) $t > time() - 10 * MINUTE_IN_SECONDS ) : array();
		$v[ $model ] = time();
		update_option( self::BUSY_OPT, $v, false );
	}

	private static function busy_models(): array {
		$v = get_option( self::BUSY_OPT, array() );
		return is_array( $v ) ? array_keys( array_filter( $v, static fn( $t ) => (int) $t > time() - 10 * MINUTE_IN_SECONDS ) ) : array();
	}

	private static function family( string $id ): string {
		foreach ( array( 'flash-lite', 'flash', 'pro', 'haiku', 'sonnet', 'opus' ) as $f ) {
			if ( str_contains( strtolower( $id ), $f ) ) {
				return $f;
			}
		}
		return '';
	}

	/**
	 * Up to $n other models of the same provider to suggest when $current is busy:
	 * same family first (Flash → Flash), then fast/cheap ones, newest first. Skips
	 * models refused for this key, deprecated ones, and ones that were busy recently.
	 *
	 * @return array<int, array{id:string,name:string}>
	 */
	public static function alternatives( string $current, ?string $provider = null, int $n = 3 ): array {
		$provider = $provider ?? Brightfix_Settings::provider();
		$last     = get_option( self::models_opt( $provider ) );
		$models   = (array) ( $last['models'] ?? array() );
		if ( ! $models && $provider === Brightfix_Settings::provider() ) {
			$r      = self::fetch_models( self::connection() );
			$models = is_wp_error( $r ) ? array() : (array) $r['models'];
		}
		$skip  = array_merge( 'gemini' === $provider ? Brightfix_Gemini::unavailable() : array(), self::busy_models(), array( $current ) );
		$fam   = self::family( $current );
		$cands = array();
		foreach ( array_values( $models ) as $i => $m ) {
			$id = (string) ( $m['id'] ?? '' );
			if ( '' === $id || in_array( $id, $skip, true ) || 'deprecated' === ( $m['lifecycle'] ?? '' ) ) {
				continue;
			}
			$f       = self::family( $id );
			$rank    = $f === $fam && '' !== $fam ? 0 : ( in_array( $f, array( 'flash', 'flash-lite', 'haiku', 'sonnet' ), true ) ? 1 : 2 );
			$cands[] = array( 'id' => $id, 'name' => (string) ( $m['name'] ?? $id ), 'rank' => $rank * 1000 + $i );
		}
		usort( $cands, static fn( $a, $b ) => $a['rank'] <=> $b['rank'] );
		return array_map( static fn( $c ) => array( 'id' => $c['id'], 'name' => $c['name'] ), array_slice( $cands, 0, max( 1, $n ) ) );
	}

	/** Make $id the model of the active provider (validated against the live list). */
	public static function switch_model( string $id ) {
		$provider = Brightfix_Settings::provider();
		if ( null === self::model_info( $id, $provider ) ) {
			return new WP_Error( 'brightfix_model', __( 'That model is not in the current model list. Pick one in Settings.', 'brightfix' ), array( 'status' => 400 ) );
		}
		$key = 'gemini' === $provider ? 'gemini_model' : 'model';
		update_option( Brightfix_Settings::OPT, Brightfix_Settings::sanitize( array_merge( Brightfix_Settings::all(), array( $key => $id ) ) ) );
		return Brightfix_Settings::active_model();
	}

	public static function model_info( string $id, ?string $provider = null ): ?array {
		$last = get_option( self::models_opt( $provider ) );
		foreach ( (array) ( $last['models'] ?? array() ) as $m ) {
			if ( ( $m['id'] ?? '' ) === $id ) {
				return $m;
			}
		}
		return null;
	}

	/* ------------------------------------------------------------------ */
	/* Effort                                                              */
	/* ------------------------------------------------------------------ */

	const EFFORT_ORDER = array( 'low', 'medium', 'high', 'xhigh', 'max' );

	/** Extra room for thinking at higher effort (thinking counts toward max_tokens). */
	const EFFORT_MIN_TOKENS = array( 'high' => 8192, 'xhigh' => 16384, 'max' => 32768 );

	private static function no_effort_key( string $model ): string {
		return 'brightfix_noeffort_' . md5( $model );
	}

	/** Levels the model supports: null = unknown (custom/gateway model), [] = no effort support. */
	public static function effort_levels( string $model, ?string $provider = null ): ?array {
		if ( get_transient( self::no_effort_key( $model ) ) ) {
			return array();
		}
		$info = self::model_info( $model, $provider );
		return ( null === $info || ! array_key_exists( 'effort', $info ) ) ? null : $info['effort'];
	}

	/**
	 * The effort value to send for this model, or null to omit it (model default).
	 * If the exact level isn't offered by the model, use the nearest lower one
	 * (then the nearest higher one).
	 */
	public static function resolve_effort( string $model, string $wanted, ?string $provider = null ): ?string {
		if ( ! in_array( $wanted, self::EFFORT_ORDER, true ) ) {
			return null; // "default".
		}
		$levels = self::effort_levels( $model, $provider );
		if ( null === $levels ) {
			return $wanted; // Unknown model: send it; request() retries without if rejected.
		}
		if ( ! $levels ) {
			return null;
		}
		if ( in_array( $wanted, $levels, true ) ) {
			return $wanted;
		}
		$i = array_search( $wanted, self::EFFORT_ORDER, true );
		for ( $j = $i - 1; $j >= 0; $j-- ) {
			if ( in_array( self::EFFORT_ORDER[ $j ], $levels, true ) ) {
				return self::EFFORT_ORDER[ $j ];
			}
		}
		for ( $j = $i + 1; $j < count( self::EFFORT_ORDER ); $j++ ) {
			if ( in_array( self::EFFORT_ORDER[ $j ], $levels, true ) ) {
				return self::EFFORT_ORDER[ $j ];
			}
		}
		return null;
	}

	/** Output-token limit: raised for high effort, never above the model's maximum. */
	public static function max_tokens_for( string $model, int $wanted, ?string $effort = null, ?string $provider = null ): int {
		if ( null !== $effort && isset( self::EFFORT_MIN_TOKENS[ $effort ] ) ) {
			$wanted = max( $wanted, self::EFFORT_MIN_TOKENS[ $effort ] );
		}
		$info = self::model_info( $model, $provider );
		$cap  = (int) ( $info['max_tokens'] ?? 0 );
		return $cap > 0 ? min( $wanted, $cap ) : $wanted;
	}

	/** Add output_config.effort to a request body when appropriate. */
	public static function apply_effort( array $body, string $wanted, ?string $provider = null ): array {
		$effort = self::resolve_effort( (string) $body['model'], $wanted, $provider );
		if ( null !== $effort ) {
			$body['output_config']           = isset( $body['output_config'] ) && is_array( $body['output_config'] ) ? $body['output_config'] : array();
			$body['output_config']['effort'] = $effort;
		}
		return $body;
	}

	/** Is the saved model missing from (or deprecated in) the last fetched list? */
	public static function saved_model_status(): string {
		$last = get_option( self::models_opt() );
		if ( empty( $last['models'] ) ) {
			return 'unknown';
		}
		$info = self::model_info( Brightfix_Settings::active_model() );
		return null === $info ? 'missing' : $info['lifecycle'];
	}

	/** Ids for diagnostics (best effort). */
	private static function list_models( array $c, array $ep ): array {
		$r = self::fetch_models( $c, true );
		return is_wp_error( $r ) ? array() : array_slice( array_column( $r['models'], 'id' ), 0, 30 );
	}

	/**
	 * @return array{ok:bool,steps:array,reply?:string,model?:string,models?:array,ms?:int}
	 */
	/**
	 * $stage: 'all' (everything in one call), 'prepare' (settings checks only) or
	 * 'call' (one test request, no internal retry — the browser shows retries live).
	 */
	public static function diagnose( array $c, string $stage = 'all' ): array {
		if ( 'call' === $stage ) {
			$c['no_retry'] = true;
		}
		$steps = array();
		$add   = static function ( string $status, string $label, string $detail = '' ) use ( &$steps ) {
			$steps[] = array( 'status' => $status, 'label' => $label, 'detail' => $detail );
		};

		$gemini = 'gemini' === ( $c['provider'] ?? 'anthropic' );
		$model  = $gemini ? (string) $c['gemini_model'] : (string) $c['model'];
		$prov   = $gemini ? 'gemini' : 'anthropic';
		$label  = $gemini ? __( 'Gemini request', 'brightfix' ) : __( 'Claude request', 'brightfix' );

		// The agreement comes first: without it nothing is sent, not even a test message.
		if ( ! Brightfix_Consent::has( $prov ) ) {
			$add( 'fail', __( 'Agreement', 'brightfix' ), Brightfix_Consent::error( $prov )->get_error_message() );
			return array( 'ok' => false, 'steps' => $steps );
		}
		$add( 'ok', __( 'Agreement', 'brightfix' ), __( 'Accepted', 'brightfix' ) );

		if ( $gemini ) {
			$add( 'ok', __( 'Provider', 'brightfix' ), __( 'Google Gemini (Gemini API)', 'brightfix' ) );
			$gk = (string) $c['gemini_key'];
			if ( '' === $gk ) {
				$add( 'fail', __( 'API key', 'brightfix' ), __( 'No Gemini API key entered or saved. Create one (free) at aistudio.google.com/apikey.', 'brightfix' ) );
				return array( 'ok' => false, 'steps' => $steps );
			}
			$add( 'ok', __( 'API key', 'brightfix' ), '…' . substr( $gk, -4 ) );
		} else {
			$add( 'ok', __( 'Provider', 'brightfix' ), __( 'Anthropic Claude', 'brightfix' ) );
			$add( 'ok', __( 'Mode', 'brightfix' ), 'proxy' === $c['mode'] ? __( 'Proxy / gateway', 'brightfix' ) : __( 'Direct to Anthropic', 'brightfix' ) );

			if ( 'proxy' === $c['mode'] ) {
				$typed = trim( (string) $c['proxy_url'] );
				$norm  = self::normalize_url( $typed );
				if ( '' === $typed ) {
					$add( 'fail', __( 'Proxy URL', 'brightfix' ), __( 'Empty.', 'brightfix' ) );
					return array( 'ok' => false, 'steps' => $steps );
				}
				if ( ! wp_http_validate_url( $norm ) && ! preg_match( '#^https?://#i', $norm ) ) {
					$add( 'fail', __( 'Proxy URL', 'brightfix' ), __( 'Not a valid http(s) URL.', 'brightfix' ) );
					return array( 'ok' => false, 'steps' => $steps );
				}
				$add( $norm !== $typed ? 'warn' : 'ok', __( 'Proxy URL', 'brightfix' ), $norm !== $typed ? sprintf( /* translators: %s: full proxy URL */ __( 'Using %s (added the Messages path to the base URL you entered).', 'brightfix' ), $norm ) : $norm );
				if ( 0 === stripos( $norm, 'http://' ) ) {
					$add( 'warn', __( 'Encryption', 'brightfix' ), __( 'The proxy URL is plain http://, so credentials travel unencrypted. Use https:// if possible.', 'brightfix' ) );
				}
				$priv = self::is_private_host( Brightfix_Util::host( $norm ) );
				if ( null === $priv ) {
					$add( 'fail', __( 'DNS', 'brightfix' ), sprintf( /* translators: %s: host name */ __( 'This server cannot resolve "%s".', 'brightfix' ), Brightfix_Util::host( $norm ) ) );
				} elseif ( $priv && ! $c['allow_private'] ) {
					$add( 'fail', __( 'Network', 'brightfix' ), __( 'The proxy is on a private/internal address, which is blocked unless you tick "My proxy is on an internal network".', 'brightfix' ) );
					return array( 'ok' => false, 'steps' => $steps );
				} else {
					$add( 'ok', __( 'Network', 'brightfix' ), $priv ? __( 'Internal address (allowed).', 'brightfix' ) : __( 'Public address.', 'brightfix' ) );
				}
				$add( '' !== (string) $c['proxy_token'] || '' !== (string) $c['api_key'] ? 'ok' : 'warn', __( 'Credentials', 'brightfix' ), '' !== (string) $c['proxy_token'] ? __( 'Token will be sent.', 'brightfix' ) : ( '' !== (string) $c['api_key'] ? __( 'API key will be sent as x-api-key.', 'brightfix' ) : __( 'No token or key: fine only if your gateway needs none.', 'brightfix' ) ) );
			} else {
				$key = (string) $c['api_key'];
				if ( '' === $key ) {
					$add( 'fail', __( 'API key', 'brightfix' ), __( 'No key entered or saved.', 'brightfix' ) );
					return array( 'ok' => false, 'steps' => $steps );
				}
				$add( str_starts_with( $key, 'sk-ant-' ) ? 'ok' : 'warn', __( 'API key', 'brightfix' ), str_starts_with( $key, 'sk-ant-' ) ? Brightfix_Settings::hint( $key ) : __( 'Does not start with sk-ant- — double-check you copied an Anthropic API key.', 'brightfix' ) );
			}

		}

		if ( ! $gemini && '' !== (string) ( $c['workspace_id'] ?? '' ) ) {
			$add( 'ok', __( 'Workspace', 'brightfix' ), sprintf( /* translators: %s: workspace ID */ __( 'Sending anthropic-workspace-id: %s', 'brightfix' ), $c['workspace_id'] ) );
		}

		$effort = self::resolve_effort( $model, (string) ( $c['effort'] ?? 'default' ), $prov );
		$edesc  = null === $effort ? __( 'Model default', 'brightfix' ) : ( (string) ( $c['effort'] ?? '' ) !== $effort ? sprintf( /* translators: 1: effort level used, 2: effort level asked for */ __( '%1$s (this model does not offer %2$s)', 'brightfix' ), $effort, $c['effort'] ) : $effort );
		if ( $gemini && null !== $effort ) {
			$edesc .= ' → ' . sprintf( /* translators: %s: Gemini thinking level */ __( 'Gemini thinking level "%s"', 'brightfix' ), Brightfix_Gemini::THINKING[ $effort ] ?? $effort );
		}
		$add( 'ok', __( 'Effort', 'brightfix' ), $edesc );

		if ( 'prepare' === $stage ) {
			return array( 'ok' => true, 'ready' => true, 'steps' => $steps, 'label' => $label, 'model' => $model );
		}
		if ( 'call' === $stage ) {
			$steps = array(); // Settings checks were already shown by the 'prepare' stage.
		}

		$t   = microtime( true );
		$res = self::request(
			self::apply_effort(
				array(
					'model'      => $model,
					'max_tokens' => $gemini ? 1024 : 256,
					'messages'   => array( array( 'role' => 'user', 'content' => 'Reply with the single word: OK' ) ),
				),
				(string) ( $c['effort'] ?? 'default' ),
				$prov
			),
			$c,
			false
		);
		$ms = (int) round( ( microtime( true ) - $t ) * 1000 );

		if ( is_wp_error( $res ) ) {
			$add( 'fail', $label, $res->get_error_message() );
			$data = $res->get_error_data();
			$http = is_array( $data ) ? (int) ( $data['status_code'] ?? 0 ) : 0;
			$out  = array(
				'ok'        => false,
				'steps'     => $steps,
				'ms'        => $ms,
				// Temporary problems worth retrying (overloaded / server error / timeout).
				'retryable' => in_array( $http, array( 500, 502, 503, 504, 529 ), true ) || ( 'brightfix_http' === $res->get_error_code() && false !== stripos( $res->get_error_message(), 'Timed out' ) ),
			);
			// Suggest models only when the model itself is the problem.
			if ( 'brightfix_api' === $res->get_error_code() && preg_match( '/model "[^"]+" is not available|does not accept model/i', $res->get_error_message() ) ) {
				// Never suggest the model that just failed.
				$models = array_values( array_diff( self::list_models( $c, array() ), array( $model ) ) );
				if ( $models ) {
					$out['models'] = $models;
					$add( 'warn', __( 'Models available here', 'brightfix' ), implode( ', ', array_slice( $models, 0, 10 ) ) . ( count( $models ) > 10 ? '…' : '' ) );
				}
			}
			return $out;
		}
		$reply = '';
		foreach ( (array) ( $res['content'] ?? array() ) as $blk ) {
			if ( 'text' === ( $blk['type'] ?? '' ) ) {
				$reply .= (string) $blk['text'];
			}
		}
		$reply = trim( $reply );
		$add( 'ok', $label, sprintf( /* translators: 1: AI model ID, 2: short reply, 3: milliseconds */ __( 'Model %1$s replied "%2$s" in %3$d ms.', 'brightfix' ), (string) ( ( $res['model'] ?? '' ) ?: $model ), Brightfix_Util::trunc( $reply, 40 ), $ms ) );
		if ( $ms > max( 5, (int) $c['timeout'] ) * 600 ) {
			$add( 'warn', __( 'Speed', 'brightfix' ), __( 'Even a tiny request was slow. Longer chat steps may hit the API timeout; consider raising it (within your host limit).', 'brightfix' ) );
		}
		return array( 'ok' => true, 'steps' => $steps, 'reply' => $reply, 'model' => (string) ( ( $res['model'] ?? '' ) ?: $model ), 'ms' => $ms );
	}
}
