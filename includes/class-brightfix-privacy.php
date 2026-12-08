<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- personal-data exporter/eraser for the plugin's own saved-chats table.

/**
 * Privacy tooling WordPress expects from plugins that handle personal data:
 * - suggested text for the site's privacy policy (Settings → Privacy → Policy Guide),
 * - personal data exporter and eraser for saved chats (Tools → Export / Erase Personal Data).
 */
final class Brightfix_Privacy {

	public static function init(): void {
		add_action( 'admin_init', array( __CLASS__, 'policy_text' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'erasers' ) );
	}

	public static function policy_text(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$p = array(
			__( 'This site uses the Brightfix plugin in its admin area. Only logged-in administrators use it; visitors never interact with it.', 'brightfix' ),
			__( 'When an administrator uses the assistant, their messages and the site content the assistant reads to answer (for example page text, titles, SEO fields, settings, masked excerpts of error logs and, if allowed in the plugin\'s settings, visitor comments) are sent to the AI provider the site owner chose: Anthropic (Claude), optionally through a proxy the site owner configures, or Google (Gemini). That content can include personal data that appears on the site, such as names in published pages or comments. For comments, the text, author name, post and date are sent; commenters\' e-mail addresses, IP addresses and links are masked, and on Google\'s free Gemini tier author names are hidden too.', 'brightfix' ),
			__( 'Anthropic: https://www.anthropic.com/legal/privacy. Google: https://policies.google.com/privacy and https://ai.google.dev/gemini-api/terms. On Google\'s free (unpaid) Gemini tier, Google may use submitted content to improve its products and human reviewers may read it.', 'brightfix' ),
			__( 'Saved chats are stored in this site\'s database, linked to the administrator who wrote them, and deleted automatically after the retention period set in the plugin. Proposed and applied changes are kept, with which administrator approved them and when, so they can be reviewed and undone.', 'brightfix' ),
			__( 'When an administrator accepts the plugin\'s Terms of Use and the AI provider\'s terms, the plugin records their user name, e-mail address, the date and a fingerprint of the text shown, as evidence of the agreement. These records are kept while the plugin is installed and removed when it is reset or uninstalled.', 'brightfix' ),
		);
		$html = '';
		foreach ( $p as $line ) {
			$html .= '<p class="privacy-policy-tutorial">' . esc_html( $line ) . '</p>';
		}
		wp_add_privacy_policy_content( 'Brightfix', wp_kses_post( $html ) );
	}

	public static function exporters( array $e ): array {
		$e['brightfix'] = array( 'exporter_friendly_name' => __( 'Brightfix chats', 'brightfix' ), 'callback' => array( __CLASS__, 'export' ) );
		return $e;
	}

	public static function erasers( array $e ): array {
		$e['brightfix'] = array( 'eraser_friendly_name' => __( 'Brightfix chats', 'brightfix' ), 'callback' => array( __CLASS__, 'erase' ) );
		return $e;
	}

	private static function user_id( string $email ): int {
		$u = get_user_by( 'email', $email );
		return $u ? (int) $u->ID : 0;
	}

	/** The admin's own typed messages (not the site content the AI read). */
	private static function own_text( string $json ): string {
		$m   = json_decode( $json, true );
		$out = array();
		foreach ( is_array( $m ) ? $m : array() as $msg ) {
			if ( 'user' !== ( $msg['role'] ?? '' ) ) {
				continue;
			}
			$c = $msg['content'] ?? '';
			if ( is_string( $c ) ) {
				$out[] = $c;
			} elseif ( is_array( $c ) ) {
				foreach ( $c as $b ) {
					if ( is_array( $b ) && 'text' === ( $b['type'] ?? '' ) ) {
						$out[] = (string) $b['text'];
					}
				}
			}
		}
		return implode( "\n---\n", $out );
	}

	public static function export( string $email, int $page = 1 ): array {
		global $wpdb;
		$uid = self::user_id( $email );
		$t   = Brightfix_Threads::table();
		$per = 50;
		$rows = $uid ? (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, title, messages, created_at, updated_at FROM %i WHERE user_id = %d ORDER BY created_at LIMIT %d OFFSET %d", $t, $uid, $per, ( max( 1, $page ) - 1 ) * $per ), ARRAY_A ) : array(); // phpcs:ignore
		$data = array();
		foreach ( $rows as $r ) {
			$data[] = array(
				'group_id'    => 'brightfix-chats',
				'group_label' => __( 'Brightfix chats', 'brightfix' ),
				'item_id'     => 'brightfix-chat-' . $r['id'],
				'data'        => array(
					array( 'name' => __( 'Title', 'brightfix' ), 'value' => (string) $r['title'] ),
					array( 'name' => __( 'Started', 'brightfix' ), 'value' => (string) $r['created_at'] ),
					array( 'name' => __( 'Last used', 'brightfix' ), 'value' => (string) $r['updated_at'] ),
					array( 'name' => __( 'Your messages', 'brightfix' ), 'value' => self::own_text( (string) $r['messages'] ) ),
				),
			);
		}
		// Agreement records of this admin (kept as evidence; see erase()).
		if ( 1 === max( 1, $page ) && $uid ) {
			foreach ( (array) get_option( Brightfix_Consent::OPT, array() ) as $k => $r ) {
				if ( 'log' === $k || ! is_array( $r ) || (int) ( $r['user_id'] ?? 0 ) !== $uid ) {
					continue;
				}
				$data[] = array(
					'group_id'    => 'brightfix-consent',
					'group_label' => __( 'Brightfix agreements', 'brightfix' ),
					'item_id'     => 'brightfix-consent-' . $k,
					'data'        => array(
						array( 'name' => __( 'Agreement', 'brightfix' ), 'value' => 'plugin' === $k ? __( 'Terms of Use', 'brightfix' ) : Brightfix_Consent::provider_name( (string) $k ) ),
						array( 'name' => __( 'Version', 'brightfix' ), 'value' => (string) ( $r['version'] ?? '' ) ),
						array( 'name' => __( 'Accepted', 'brightfix' ), 'value' => gmdate( 'Y-m-d H:i:s', (int) ( $r['time'] ?? 0 ) ) . ' UTC' ),
						array( 'name' => __( 'E-mail', 'brightfix' ), 'value' => (string) ( $r['email'] ?? '' ) ),
						array( 'name' => __( 'Fingerprint', 'brightfix' ), 'value' => (string) ( $r['fingerprint'] ?? '' ) ),
					),
				);
			}
		}
		return array( 'data' => $data, 'done' => count( $rows ) < $per );
	}

	public static function erase( string $email, int $page = 1 ): array {
		global $wpdb;
		$uid = self::user_id( $email );
		$n   = $uid ? (int) $wpdb->delete( Brightfix_Threads::table(), array( 'user_id' => $uid ), array( '%d' ) ) : 0;
		$kept = false;
		foreach ( (array) get_option( Brightfix_Consent::OPT, array() ) as $k => $r ) {
			$kept = $kept || ( 'log' !== $k && is_array( $r ) && $uid && (int) ( $r['user_id'] ?? 0 ) === $uid );
		}
		$msgs = $kept ? array( __( 'Brightfix agreement records were kept: they document what this user accepted and may be needed to establish or defend legal claims. Withdraw the agreement in the plugin\'s Settings to stop further use.', 'brightfix' ) ) : array();
		return array( 'items_removed' => $n, 'items_retained' => $kept, 'messages' => $msgs, 'done' => true );
	}
}
