<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one clean-up of this plugin's own transients.

/**
 * Google Gemini provider (Gemini API, generateContent).
 *
 * The chat keeps one internal message format (Anthropic-style blocks). This class
 * translates a request to Gemini and the reply back. Gemini's own reply parts are
 * also kept verbatim (`_gemini_parts`) and replayed unchanged, because they carry
 * thought signatures that Gemini requires for multi-step tool use.
 */
final class Brightfix_Gemini {

	// phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration -- the site owner's own Gemini key; also runs on WordPress 6.5+ (the WordPress AI Client needs 7.0).
	const BASE = 'https://generativelanguage.googleapis.com/v1beta';

	/** Effort → Gemini thinkingLevel. Gemini's top level is "high". */
	const THINKING = array( 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'high', 'max' => 'high' );

	private static function headers( array $c ): array {
		return array(
			'Content-Type'   => 'application/json',
			'x-goog-api-key' => (string) $c['gemini_key'],
		);
	}

	private static function http( string $method, string $url, array $c, ?array $body = null ) {
		// Last line of defence: every call to Google passes here.
		if ( ! Brightfix_Consent::has( 'gemini' ) ) {
			return Brightfix_Consent::error( 'gemini' );
		}
		$args = array(
			'method'  => $method,
			'timeout' => max( 5, (int) $c['timeout'] ),
			'headers' => self::headers( $c ),
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}
		return wp_remote_request( $url, $args );
	}

	/* ------------------------------------------------------------------ */
	/* Request translation                                                 */
	/* ------------------------------------------------------------------ */

	/** JSON Schema (lowercase types) → Gemini Schema (uppercase types). */
	private static function schema( $s ) {
		if ( is_object( $s ) ) {
			$s = (array) $s;
		}
		if ( ! is_array( $s ) ) {
			return $s;
		}
		$out = array();
		foreach ( $s as $k => $v ) {
			if ( 'type' === $k && is_string( $v ) ) {
				$out['type'] = strtoupper( $v );
			} elseif ( 'properties' === $k ) {
				$props = array();
				foreach ( (array) $v as $pk => $pv ) {
					$props[ $pk ] = self::schema( $pv );
				}
				$out['properties'] = $props;
			} elseif ( 'items' === $k ) {
				$out['items'] = self::schema( $v );
			} elseif ( in_array( $k, array( 'description', 'enum', 'required', 'nullable', 'format' ), true ) ) {
				$out[ $k ] = $v;
			}
		}
		return $out;
	}

	private static function tools( array $tools ): array {
		$decl = array();
		foreach ( $tools as $t ) {
			$d      = array( 'name' => $t['name'], 'description' => $t['description'] ?? '' );
			$params = $t['input_schema'] ?? null;
			$props  = is_array( $params ) ? (array) ( $params['properties'] ?? array() ) : array();
			if ( $props ) { // Gemini rejects OBJECT schemas with no properties: omit for no-arg tools.
				$d['parameters'] = self::schema( $params );
			}
			$decl[] = $d;
		}
		return $decl ? array( array( 'functionDeclarations' => $decl ) ) : array();
	}

	private static function text_of( $content ): string {
		if ( is_string( $content ) ) {
			return $content;
		}
		$t = '';
		foreach ( (array) $content as $b ) {
			if ( is_array( $b ) && 'text' === ( $b['type'] ?? '' ) ) {
				$t .= (string) $b['text'];
			}
		}
		return $t;
	}

	/** Internal messages → Gemini contents. */
	/**
	 * Saved history goes through JSON with assoc arrays (browser round-trip, saved chats), so an
	 * empty object {} comes back as [] — e.g. functionCall.args of a tool with no arguments
	 * (get_site_info). Gemini then rejects the request: "Unknown name "args" … cannot start list".
	 * Restore the object shape before replaying the parts.
	 */
	private static function fix_parts( array $parts ): array {
		foreach ( $parts as $i => $part ) {
			if ( ! is_array( $part ) ) {
				continue;
			}
			if ( isset( $part['functionCall'] ) && is_array( $part['functionCall'] ) ) {
				$args = $part['functionCall']['args'] ?? array();
				$parts[ $i ]['functionCall']['args'] = ( is_array( $args ) && ( array() === $args || ! array_is_list( $args ) ) ) ? (object) $args : ( is_object( $args ) ? $args : new stdClass() );
			}
			if ( isset( $part['functionResponse'] ) && is_array( $part['functionResponse'] ) ) {
				$resp = $part['functionResponse']['response'] ?? array();
				$parts[ $i ]['functionResponse']['response'] = ( is_array( $resp ) && ( array() === $resp || ! array_is_list( $resp ) ) ) ? (object) $resp : ( is_object( $resp ) ? $resp : (object) array( 'result' => $resp ) );
			}
		}
		return array_values( $parts );
	}

	/** Placeholder Google documents for replaying function calls whose signature came from another model. */
	const FOREIGN_SIGNATURE = 'skip_thought_signature_validator';

	/**
	 * Thought signatures are tied to the model that produced them. After switching model
	 * mid-chat (e.g. the first one was busy), replace them with Google's documented placeholder.
	 */
	private static function foreign_parts( array $parts ): array {
		$first = true;
		foreach ( $parts as $i => $part ) {
			if ( ! is_array( $part ) ) {
				continue;
			}
			if ( isset( $part['functionCall'] ) ) {
				if ( $first || isset( $part['thoughtSignature'] ) ) {
					$parts[ $i ]['thoughtSignature'] = self::FOREIGN_SIGNATURE;
				}
				$first = false;
			} else {
				unset( $parts[ $i ]['thoughtSignature'] );
			}
		}
		return $parts;
	}

	public static function contents( array $messages, string $model = '' ): array {
		// tool_use id → [name, gemini call id] (needed for functionResponse).
		$calls = array();
		foreach ( $messages as $m ) {
			if ( 'assistant' !== $m['role'] ) {
				continue;
			}
			foreach ( (array) $m['content'] as $b ) {
				if ( 'tool_use' === ( $b['type'] ?? '' ) ) {
					$calls[ $b['id'] ] = array( $b['name'], (string) ( $b['_gemini_id'] ?? '' ) );
				}
			}
		}

		$out = array();
		foreach ( $messages as $m ) {
			if ( 'assistant' === $m['role'] ) {
				if ( ! empty( $m['_gemini_parts'] ) && is_array( $m['_gemini_parts'] ) ) {
					$parts = self::fix_parts( $m['_gemini_parts'] ); // Verbatim (keeps thought signatures), JSON shape repaired.
					if ( '' !== $model && ! empty( $m['_gemini_model'] ) && $m['_gemini_model'] !== $model ) {
						$parts = self::foreign_parts( $parts );
					}
				} else {
					$parts = array();
					foreach ( (array) $m['content'] as $b ) {
						$type = $b['type'] ?? '';
						if ( 'text' === $type && '' !== trim( (string) $b['text'] ) && '(no response)' !== $b['text'] ) {
							$parts[] = array( 'text' => (string) $b['text'] );
						} elseif ( 'tool_use' === $type ) {
							$fc = array( 'name' => $b['name'], 'args' => (object) ( is_array( $b['input'] ) ? $b['input'] : array() ) );
							if ( ! empty( $b['_gemini_id'] ) ) {
								$fc['id'] = $b['_gemini_id'];
							}
							$parts[] = array( 'functionCall' => $fc );
						}
						// Claude thinking blocks have no Gemini equivalent: skipped.
					}
				}
				if ( $parts ) {
					$out[] = array( 'role' => 'model', 'parts' => array_values( $parts ) );
				}
				continue;
			}

			$parts = array();
			foreach ( is_string( $m['content'] ) ? array( array( 'type' => 'text', 'text' => $m['content'] ) ) : (array) $m['content'] as $b ) {
				$type = $b['type'] ?? '';
				if ( 'text' === $type && '' !== (string) $b['text'] ) {
					$parts[] = array( 'text' => (string) $b['text'] );
				} elseif ( 'tool_result' === $type ) {
					$info = $calls[ $b['tool_use_id'] ] ?? array( 'unknown_tool', '' );
					$raw  = self::text_of( $b['content'] ?? '' );
					$json = json_decode( $raw, true );
					$fr   = array(
						'name'     => $info[0],
						'response' => is_array( $json ) && $json && ! array_is_list( $json ) ? $json : array( 'result' => is_array( $json ) ? $json : $raw ),
					);
					if ( '' !== $info[1] ) {
						$fr['id'] = $info[1];
					}
					$parts[] = array( 'functionResponse' => $fr );
				}
			}
			if ( $parts ) {
				$last = count( $out ) - 1;
				if ( $last >= 0 && 'user' === $out[ $last ]['role'] ) {
					$out[ $last ]['parts'] = array_merge( $out[ $last ]['parts'], $parts );
				} else {
					$out[] = array( 'role' => 'user', 'parts' => $parts );
				}
			}
		}
		return $out;
	}

	/** Build the generateContent body from the internal (Anthropic-style) body. */
	public static function body( array $b ): array {
		$system = '';
		foreach ( (array) ( $b['system'] ?? array() ) as $s ) {
			$system .= is_array( $s ) ? (string) ( $s['text'] ?? '' ) : (string) $s;
		}
		$out = array(
			'contents'         => self::contents( (array) $b['messages'], (string) ( $b['model'] ?? '' ) ),
			'generationConfig' => array( 'maxOutputTokens' => (int) ( $b['max_tokens'] ?? 4096 ) ),
		);
		if ( '' !== $system ) {
			$out['systemInstruction'] = array( 'parts' => array( array( 'text' => $system ) ) );
		}
		$tools = self::tools( (array) ( $b['tools'] ?? array() ) );
		if ( $tools ) {
			$out['tools'] = $tools;
		}
		$effort = $b['output_config']['effort'] ?? null;
		if ( is_string( $effort ) && isset( self::THINKING[ $effort ] ) ) {
			$out['generationConfig']['thinkingConfig'] = array( 'thinkingLevel' => self::THINKING[ $effort ] );
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Response translation                                                */
	/* ------------------------------------------------------------------ */

	/** Gemini response → internal (Anthropic-style) response. */
	public static function translate( array $data ): array {
		$cand   = $data['candidates'][0] ?? array();
		$parts  = (array) ( $cand['content']['parts'] ?? array() );
		$finish = (string) ( $cand['finishReason'] ?? '' );
		$blocks = array();
		$calls  = 0;
		foreach ( $parts as $p ) {
			if ( ! empty( $p['thought'] ) ) {
				continue; // Thought summaries are not shown.
			}
			if ( isset( $p['functionCall'] ) ) {
				$fc  = $p['functionCall'];
				$gid = (string) ( $fc['id'] ?? '' );
				$blk = array(
					'type'  => 'tool_use',
					'id'    => 'gm_' . ( '' !== $gid ? preg_replace( '/[^A-Za-z0-9_-]/', '', $gid ) : bin2hex( random_bytes( 6 ) ) ),
					'name'  => (string) ( $fc['name'] ?? '' ),
					'input' => is_array( $fc['args'] ?? null ) && $fc['args'] ? $fc['args'] : new stdClass(),
				);
				if ( '' !== $gid ) {
					$blk['_gemini_id'] = $gid;
				}
				$blocks[] = $blk;
				$calls++;
			} elseif ( isset( $p['text'] ) && '' !== (string) $p['text'] ) {
				$blocks[] = array( 'type' => 'text', 'text' => (string) $p['text'] );
			}
		}

		if ( ! $cand && isset( $data['promptFeedback']['blockReason'] ) ) {
			$blocks[] = array( 'type' => 'text', 'text' => 'Gemini blocked this request (' . sanitize_text_field( (string) $data['promptFeedback']['blockReason'] ) . ').' );
			$stop     = 'refusal';
		} elseif ( $calls ) {
			$stop = 'tool_use';
		} elseif ( 'MAX_TOKENS' === $finish ) {
			$stop = 'max_tokens';
		} elseif ( in_array( $finish, array( 'SAFETY', 'RECITATION', 'PROHIBITED_CONTENT', 'BLOCKLIST', 'SPII' ), true ) ) {
			$stop = 'refusal';
		} else {
			$stop = 'end_turn';
			if ( 'MALFORMED_FUNCTION_CALL' === $finish && ! $blocks ) {
				$blocks[] = array( 'type' => 'text', 'text' => '(Gemini produced an invalid tool call. Please ask again, or try another model.)' );
			}
		}

		$u      = (array) ( $data['usageMetadata'] ?? array() );
		$cached = (int) ( $u['cachedContentTokenCount'] ?? 0 );
		return array(
			'model'         => (string) ( $data['modelVersion'] ?? '' ),
			'content'       => $blocks,
			'stop_reason'   => $stop,
			'_gemini_parts' => array_values( $parts ),
			'usage'         => array(
				'input_tokens'            => max( 0, (int) ( $u['promptTokenCount'] ?? 0 ) - $cached ),
				'cache_read_input_tokens' => $cached,
				'output_tokens'           => (int) ( $u['candidatesTokenCount'] ?? 0 ) + (int) ( $u['thoughtsTokenCount'] ?? 0 ),
			),
		);
	}

	/* ------------------------------------------------------------------ */
	/* Calls                                                               */
	/* ------------------------------------------------------------------ */

	/** @return array|WP_Error Internal-format response. */
	public static function request( array $body, array $c ) {
		if ( '' === (string) $c['gemini_key'] ) {
			return new WP_Error( 'brightfix_config', __( 'No Gemini API key entered. Create one (free) at aistudio.google.com/apikey and paste it in Settings.', 'brightfix' ) );
		}
		$model = rawurlencode( (string) $body['model'] );
		$url   = self::BASE . '/models/' . $model . ':generateContent';
		$g     = self::body( $body );
		$res   = self::http( 'POST', $url, $c, $g );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'brightfix_http', Brightfix_API::explain_transport( $res, $url, $c ), array( 'url' => $url ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );

		// Temporary overload ("high demand") or server error: wait briefly and retry once.
		if ( empty( $c['no_retry'] ) && in_array( $code, array( 500, 502, 503, 504 ), true ) ) {
			$wait = (int) apply_filters( 'brightfix_retry_delay', 3 );
			if ( $wait > 0 ) {
				sleep( $wait );
			}
			$again = self::http( 'POST', $url, $c, $g );
			if ( ! is_wp_error( $again ) ) {
				$res  = $again;
				$code = (int) wp_remote_retrieve_response_code( $res );
			}
		}
		$raw  = (string) wp_remote_retrieve_body( $res );
		$data = json_decode( $raw, true );

		// Model doesn't accept that thinking level: retry once without it.
		if ( 400 === $code && isset( $g['generationConfig']['thinkingConfig'] ) && preg_match( '/thinking/i', (string) ( $data['error']['message'] ?? '' ) ) ) {
			set_transient( 'brightfix_noeffort_' . md5( (string) $body['model'] ), 1, DAY_IN_SECONDS );
			unset( $g['generationConfig']['thinkingConfig'] );
			$res = self::http( 'POST', $url, $c, $g );
			if ( is_wp_error( $res ) ) {
				return new WP_Error( 'brightfix_http', Brightfix_API::explain_transport( $res, $url, $c ), array( 'url' => $url ) );
			}
			$code = (int) wp_remote_retrieve_response_code( $res );
			$raw  = (string) wp_remote_retrieve_body( $res );
			$data = json_decode( $raw, true );
		}

		if ( 200 === $code && is_array( $data ) && ( isset( $data['candidates'] ) || isset( $data['promptFeedback'] ) ) ) {
			$out = self::translate( $data );
			if ( '' === $out['model'] ) {
				$out['model'] = (string) $body['model'];
			}
			return $out;
		}
		// Google refused this model for this key (retired / "no longer available to new users"):
		// remember it so the dropdown and suggestions stop offering it.
		$emsg = is_array( $data ) ? (string) ( $data['error']['message'] ?? '' ) : '';
		if ( 404 === $code || preg_match( '/no longer available|is not found for API version/i', $emsg ) ) {
			self::mark_unavailable( (string) $body['model'] );
		}
		return new WP_Error( 'brightfix_api', self::explain( $code, $raw, $data, $c ), array( 'status_code' => $code ) );
	}

	/** Models Google refused for this site's key (remembered for 30 days). */
	public static function unavailable(): array {
		$v = get_option( 'brightfix_gemini_unavailable', array() );
		return is_array( $v ) ? array_keys( array_filter( $v, static fn( $t ) => (int) $t > time() - 30 * DAY_IN_SECONDS ) ) : array();
	}

	private static function mark_unavailable( string $model ): void {
		$v = get_option( 'brightfix_gemini_unavailable', array() );
		$v = is_array( $v ) ? $v : array();
		$v[ $model ] = time();
		update_option( 'brightfix_gemini_unavailable', $v, false );
		// Refresh the cached model lists so the dropdown stops offering it.
		$list = get_option( Brightfix_API::models_opt( 'gemini' ) );
		if ( is_array( $list ) && ! empty( $list['models'] ) ) {
			$list['models'] = array_values( array_filter( $list['models'], static fn( $m ) => ( $m['id'] ?? '' ) !== $model ) );
			update_option( Brightfix_API::models_opt( 'gemini' ), $list, false );
		}
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( '_transient_brightfix_models_' ) . '%' ) );
	}

	public static function explain( int $code, string $raw, $data, array $c ): string {
		$msg    = is_array( $data ) ? (string) ( $data['error']['message'] ?? '' ) : '';
		$status = is_array( $data ) ? (string) ( $data['error']['status'] ?? '' ) : '';
		$detail = $msg ?: Brightfix_Util::trunc( trim( wp_strip_all_tags( $raw ) ), 160 );

		if ( preg_match( '/API key not valid|API_KEY_INVALID|invalid api key/i', $msg ) || ( 401 === $code ) ) {
			return __( 'Google rejected the Gemini API key. Copy it again from aistudio.google.com/apikey.', 'brightfix' ) . ' (' . $detail . ')';
		}
		if ( preg_match( '/location is not supported|not available in your country/i', $msg ) ) {
			return __( 'The Gemini API is not available from this server\'s location (the server\'s country, not yours).', 'brightfix' ) . ' (' . $detail . ')';
		}
		if ( 403 === $code || 'PERMISSION_DENIED' === $status ) {
			return __( 'Google refused access with this key. The key may be restricted (IP/referrer limits) or the Generative Language API is not enabled for its Google Cloud project.', 'brightfix' ) . ' (' . $detail . ')';
		}
		if ( 404 === $code || 'NOT_FOUND' === $status ) {
			return sprintf( /* translators: %s: Gemini model ID */ __( 'Gemini model "%s" is not available for this key. Pick another model in Settings.', 'brightfix' ), (string) ( $c['gemini_model'] ?? '' ) ) . ' (' . $detail . ')';
		}
		if ( 429 === $code || 'RESOURCE_EXHAUSTED' === $status ) {
			return __( 'Gemini quota or rate limit reached (common on the free tier). Wait a minute, pick a lighter model (e.g. a Flash model), or enable billing in Google AI Studio.', 'brightfix' ) . ' (' . $detail . ')';
		}
		if ( $code >= 500 ) {
			return sprintf( /* translators: %s: Gemini model ID */ __( 'Google says model "%s" is busy right now. Try again in a minute, or pick another Gemini model in Settings.', 'brightfix' ), (string) ( $c['gemini_model'] ?? '' ) ) . ' (' . $detail . ')';
		}
		return sprintf( /* translators: 1: HTTP status code, 2: error details */ __( 'Gemini API error (HTTP %1$d): %2$s', 'brightfix' ), $code, $detail );
	}

	/**
	 * Live list of Gemini chat models (all pages). Only models that support
	 * generateContent and are text/chat models (no image, TTS, live, embedding).
	 *
	 * @return array|WP_Error list of model rows in the same shape as Claude's.
	 */
	public static function list_models( array $c ) {
		if ( '' === (string) $c['gemini_key'] ) {
			return new WP_Error( 'brightfix_config', __( 'Enter your Gemini API key first.', 'brightfix' ) );
		}
		$rows  = array();
		$token = '';
		for ( $page = 0; $page < 5; $page++ ) {
			$url = add_query_arg( array_filter( array( 'pageSize' => 1000, 'pageToken' => $token ) ), self::BASE . '/models' );
			$res = self::http( 'GET', $url, array_merge( $c, array( 'timeout' => min( 20, max( 5, (int) $c['timeout'] ) ) ) ) );
			if ( is_wp_error( $res ) ) {
				return new WP_Error( 'brightfix_models', Brightfix_API::explain_transport( $res, $url, $c ) );
			}
			$code = (int) wp_remote_retrieve_response_code( $res );
			$raw  = (string) wp_remote_retrieve_body( $res );
			$data = json_decode( $raw, true );
			if ( 200 !== $code || ! is_array( $data ) ) {
				return new WP_Error( 'brightfix_models', self::explain( $code, $raw, $data, $c ) );
			}
			$rows  = array_merge( $rows, (array) ( $data['models'] ?? array() ) );
			$token = (string) ( $data['nextPageToken'] ?? '' );
			if ( '' === $token ) {
				break;
			}
		}

		$models = array();
		foreach ( $rows as $m ) {
			$id = preg_replace( '#^models/#', '', (string) ( $m['name'] ?? '' ) );
			if ( '' === $id || ! str_starts_with( $id, 'gemini' ) || ! in_array( 'generateContent', (array) ( $m['supportedGenerationMethods'] ?? array() ), true ) ) {
				continue;
			}
			// Not chat models (image / speech / realtime / embeddings / robotics…), or models Google
			// already refused for this key (e.g. "no longer available to new users").
			if ( preg_match( '/image|banana|imagen|veo|lyria|tts|audio|speech|live|embedding|robotics|native|vision-only|omni/i', $id ) || in_array( $id, self::unavailable(), true ) ) {
				continue;
			}
			$thinks   = ! empty( $m['thinking'] );
			$models[] = array(
				'id'         => sanitize_text_field( $id ),
				'name'       => sanitize_text_field( (string) ( $m['displayName'] ?? $id ) ),
				'lifecycle'  => preg_match( '/deprecated|legacy/i', (string) ( $m['description'] ?? '' ) ) ? 'deprecated' : 'active',
				'line'       => 'gemini',
				'created_at' => '',
				'retires_at' => '',
				// Thinking models accept a thinking level (exact levels vary: unknown → allow, retry if rejected).
				'effort'     => $thinks ? null : array(),
				'max_tokens' => min( 65536, (int) ( $m['outputTokenLimit'] ?? 0 ) ),
			);
		}
		if ( ! $models ) {
			return new WP_Error( 'brightfix_models', __( 'No Gemini chat models are available for this key.', 'brightfix' ) );
		}
		return $models;
	}
}
