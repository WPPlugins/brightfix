<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Brightfix_Admin {

	private static array $hooks = array();

	/**
	 * Brightfix's own mark (original artwork, GPL with the plugin): an agent's face in a
	 * speech bubble whose smile is a check mark, "the agent that waits for your OK".
	 * 20×20 grid, one path, even-odd holes for the eyes and the check.
	 */
	const ICON_PATH = 'M5.5 2h9A3.5 3.5 0 0 1 18 5.5v6a3.5 3.5 0 0 1-3.5 3.5H8.6l-3.3 2.9a.4.4 0 0 1-.66-.3V15A3.3 3.3 0 0 1 2 11.5v-6A3.5 3.5 0 0 1 5.5 2zM6.05 7a1.25 1.25 0 1 0 2.5 0a1.25 1.25 0 1 0-2.5 0zM11.45 7a1.25 1.25 0 1 0 2.5 0a1.25 1.25 0 1 0-2.5 0zM5.4 10.6l1.1-1.05L9 11.7l4.5-2.8.9 1.2-5.35 3.3z';

	/** Inline SVG of the mark. */
	public static function icon_svg( string $fill = '#ffffff', int $size = 24 ): string {
		return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" width="' . $size . '" height="' . $size . '" aria-hidden="true" focusable="false"><path fill="' . esc_attr( $fill ) . '" fill-rule="evenodd" d="' . self::ICON_PATH . '"/></svg>';
	}

	/** Admin menu icon: WordPress recolours a single-colour SVG data URI to match the admin theme. */
	public static function menu_icon(): string {
		return 'data:image/svg+xml;base64,' . base64_encode( self::icon_svg( 'black', 20 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}

	/** The coloured logo tile shown in the page header. */
	public static function logo(): string {
		return '<span class="brightfix-logo" aria-hidden="true">' . self::icon_svg( '#ffffff', 24 ) . '</span>';
	}

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( BRIGHTFIX_FILE ), array( __CLASS__, 'links' ) );
		add_filter( 'plugin_row_meta', array( __CLASS__, 'row_meta' ), 10, 2 );
		// The Terms page stays reachable (Settings → Agreement, Plugins screen) but is not in the sidebar.
		// Removed at admin_head: after WordPress has read the page title, before the menu is drawn.
		add_action( 'admin_head', array( __CLASS__, 'hide_terms_menu' ) );
		add_filter( 'submenu_file', array( __CLASS__, 'terms_menu_highlight' ) );
	}

	public static function hide_terms_menu(): void {
		remove_submenu_page( 'brightfix', 'brightfix-terms' );
	}

	/** On the Terms page, highlight "Settings" in the sidebar (the Terms are opened from there). */
	public static function terms_menu_highlight( $file ) {
		return ( isset( $_GET['page'] ) && 'brightfix-terms' === $_GET['page'] ) ? 'brightfix-settings' : $file; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/** "Terms of Use" link under the plugin's description on the Plugins screen. */
	public static function row_meta( $meta, $file ) {
		if ( plugin_basename( BRIGHTFIX_FILE ) === $file && Brightfix_Util::can() ) {
			$meta[] = '<a href="' . esc_url( Brightfix_Consent::terms_url() ) . '">' . esc_html__( 'Terms of Use', 'brightfix' ) . '</a>';
			$meta[] = '<a href="' . esc_url( self::DONATE_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Donate', 'brightfix' ) . '</a>';
		}
		return $meta;
	}

	public static function links( $links ) {
		if ( Brightfix_Util::can() ) {
			array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=brightfix-settings' ) ) . '">' . esc_html__( 'Settings', 'brightfix' ) . '</a>' );
		}
		return $links;
	}

	public static function menu(): void {
		$cap           = Brightfix_Util::capability();
		self::$hooks[] = (string) add_menu_page( __( 'Brightfix', 'brightfix' ), __( 'Brightfix', 'brightfix' ), $cap, 'brightfix', array( __CLASS__, 'page_app' ), self::menu_icon(), 58 );
		self::$hooks[] = (string) add_submenu_page( 'brightfix', __( 'Brightfix', 'brightfix' ), __( 'Assistant', 'brightfix' ), $cap, 'brightfix', array( __CLASS__, 'page_app' ) );
		self::$hooks[] = (string) add_submenu_page( 'brightfix', __( 'Brightfix Settings', 'brightfix' ), __( 'Settings', 'brightfix' ), $cap, 'brightfix-settings', array( __CLASS__, 'page_settings' ) );
		self::$hooks[] = (string) add_submenu_page( 'brightfix', __( 'Brightfix Terms of Use', 'brightfix' ), __( 'Terms of Use', 'brightfix' ), $cap, 'brightfix-terms', array( __CLASS__, 'page_terms' ) );
	}

	/** Settings rows for the Gemini provider. */
	private static function gemini_rows( array $s, string $o ): void {
		$const  = defined( 'BRIGHTFIX_GEMINI_API_KEY' ) && BRIGHTFIX_GEMINI_API_KEY;
		$has    = '' !== Brightfix_Settings::gemini_key();
		$last   = get_option( Brightfix_API::models_opt( 'gemini' ) );
		$models = (array) ( $last['models'] ?? array() );
		$known  = in_array( $s['gemini_model'], array_column( $models, 'id' ), true );
		?>
		<div class="brightfix-field">
			<div class="brightfix-field-label"><label for="brightfix_gemini_key"><?php esc_html_e( 'Gemini API key', 'brightfix' ); ?></label><br><span class="brightfix-req"><?php esc_html_e( 'Required', 'brightfix' ); ?></span></div>
			<div class="brightfix-field-control">
				<?php if ( $const ) : ?>
					<p class="brightfix-saved">✓ <?php echo esc_html( sprintf( /* translators: %s: last 4 characters of the key */ __( 'Defined in wp-config.php (BRIGHTFIX_GEMINI_API_KEY): %s', 'brightfix' ), '…' . substr( Brightfix_Settings::gemini_key(), -4 ) ) ); ?></p>
				<?php else : ?>
					<div class="brightfix-secret">
						<input type="password" id="brightfix_gemini_key" class="regular-text" autocomplete="new-password" spellcheck="false" name="<?php echo esc_attr( $o ); ?>[gemini_api_key]" placeholder="<?php echo esc_attr( $has ? __( 'Leave blank to keep the saved key', 'brightfix' ) : 'AIza...' ); ?>">
						<button type="button" class="button brightfix-reveal" data-target="brightfix_gemini_key"><?php esc_html_e( 'Show', 'brightfix' ); ?></button>
					</div>
					<?php if ( $has ) : ?>
						<p class="brightfix-saved">✓ <?php echo esc_html( sprintf( /* translators: %s: last 4 characters of the key */ __( 'Saved key: %s', 'brightfix' ), '…' . substr( Brightfix_Settings::gemini_key(), -4 ) ) ); ?>
							<button type="button" class="button brightfix-danger-solid brightfix-remove-secret brightfix-ml" data-secret="gemini_key"><?php esc_html_e( 'Remove saved key', 'brightfix' ); ?></button></p>
					<?php else : ?>
						<p class="brightfix-unsaved"><?php esc_html_e( 'No key saved yet.', 'brightfix' ); ?></p>
					<?php endif; ?>
					<p class="description"><?php echo wp_kses( __( 'Create a key in <a href="https://aistudio.google.com/apikey" target="_blank" rel="noopener">Google AI Studio</a>. A free usage tier exists, but read "Gemini tier" below first. A Gemini app subscription (such as Google AI Plus or Pro) does not include API access. Safer: <code>define( \'BRIGHTFIX_GEMINI_API_KEY\', \'AIza...\' );</code> in wp-config.php.', 'brightfix' ), array( 'code' => array(), 'a' => array( 'href' => array(), 'target' => array(), 'rel' => array() ) ) ); ?></p>
				<?php endif; ?>
			</div>
		</div>
		<div class="brightfix-field">
			<div class="brightfix-field-label"><label for="brightfix_gemini_model"><?php esc_html_e( 'Gemini model', 'brightfix' ); ?></label></div>
			<div class="brightfix-field-control">
				<div class="brightfix-model-row">
					<select id="brightfix_gemini_model" name="<?php echo esc_attr( $o ); ?>[gemini_model]" data-saved="<?php echo esc_attr( $s['gemini_model'] ); ?>">
						<?php if ( ! $known ) : ?>
							<option value="<?php echo esc_attr( $s['gemini_model'] ); ?>" selected><?php echo esc_html( $s['gemini_model'] ); ?></option>
						<?php endif; ?>
						<?php foreach ( $models as $m ) : ?>
							<option value="<?php echo esc_attr( $m['id'] ); ?>" <?php selected( $s['gemini_model'], $m['id'] ); ?>><?php echo esc_html( $m['name'] . ' — ' . $m['id'] ); ?></option>
						<?php endforeach; ?>
						<option value="__custom__"><?php esc_html_e( 'Other model ID…', 'brightfix' ); ?></option>
					</select>
					<button type="button" class="button" id="brightfix-gmodels-refresh">↻ <?php esc_html_e( 'Refresh list', 'brightfix' ); ?></button>
				</div>
				<input type="text" id="brightfix_gemini_model_custom" class="regular-text brightfix-model-custom" name="<?php echo esc_attr( $o ); ?>[gemini_model_custom]" value="" placeholder="gemini-…" hidden>
				<p id="brightfix-gmodels-status" class="description" aria-live="polite"><?php esc_html_e( 'Loaded live from Google for your key: new models appear automatically.', 'brightfix' ); ?></p>
			</div>
		</div>
		<?php
		self::gemini_tier_row( $s, $o );
	}

	/** EU/EEA countries, plus Switzerland and the UK (Gemini API: Paid Services only for users there). */
	const EEA_UK_CH = array( 'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR', 'HU', 'IE', 'IT', 'LV', 'LT', 'LU', 'MT', 'NL', 'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE', 'IS', 'LI', 'NO', 'CH', 'GB' );

	/**
	 * Best guess whether this site is run from the EEA, Switzerland or the UK, from the
	 * site language, WooCommerce store country and time zone. Only used to show a warning.
	 *
	 * @return string Human-readable reason, or '' when nothing points there.
	 */
	public static function region_hint(): string {
		$why = array();
		$loc = (string) get_locale();
		if ( preg_match( '/^[a-z]{2,3}_([A-Z]{2})/', $loc, $m ) && in_array( $m[1], self::EEA_UK_CH, true ) ) {
			/* translators: %s: locale code such as it_IT */
			$why[] = sprintf( __( 'site language %s', 'brightfix' ), $loc );
		}
		$wc = strtoupper( substr( (string) get_option( 'woocommerce_default_country', '' ), 0, 2 ) );
		if ( '' !== $wc && in_array( $wc, self::EEA_UK_CH, true ) ) {
			/* translators: %s: country code */
			$why[] = sprintf( __( 'store country %s', 'brightfix' ), $wc );
		}
		$tz  = (string) get_option( 'timezone_string', '' );
		$non = array( 'Moscow', 'Istanbul', 'Kiev', 'Kyiv', 'Minsk', 'Belgrade', 'Sarajevo', 'Skopje', 'Podgorica', 'Tirane', 'Chisinau', 'Simferopol', 'Volgograd', 'Kirov', 'Astrakhan', 'Saratov', 'Ulyanovsk', 'Samara', 'Kaliningrad', 'Andorra', 'Monaco', 'San_Marino', 'Vatican' );
		if ( str_starts_with( $tz, 'Europe/' ) && ! in_array( substr( $tz, 7 ), $non, true ) ) {
			/* translators: %s: time zone such as Europe/Rome */
			$why[] = sprintf( __( 'time zone %s', 'brightfix' ), $tz );
		}
		return implode( ', ', $why );
	}

	/** The agreement checkboxes for both providers (only the selected one is shown). */
	private static function consent_rows( string $o ): void {
		?>
		<div class="brightfix-field brightfix-consent-field">
			<div class="brightfix-field-label"><?php esc_html_e( 'Your acceptance', 'brightfix' ); ?><br><span class="brightfix-req"><?php esc_html_e( 'Required', 'brightfix' ); ?></span></div>
			<div class="brightfix-field-control">
				<?php
				$outdated = Brightfix_Consent::outdated( 'anthropic' ) || Brightfix_Consent::outdated( 'gemini' ) || Brightfix_Consent::outdated( Brightfix_Consent::PLUGIN );
				if ( $outdated ) :
					?>
					<p class="brightfix-consent-warn brightfix-consent-warn-top"><?php esc_html_e( 'The agreement or the Terms of Use changed since you accepted them. Please review and accept again: until then nothing is sent.', 'brightfix' ); ?></p>
				<?php endif; ?>
				<div class="brightfix-accept-all-box">
					<label class="brightfix-check brightfix-accept-all"><input type="checkbox" id="brightfix-accept-all" <?php checked( Brightfix_Consent::has( Brightfix_Settings::provider() ) && null !== Brightfix_Consent::get( Brightfix_Consent::PLUGIN ) ); ?>> <span><strong><?php esc_html_e( 'Accept all', 'brightfix' ); ?></strong></span></label>
					<p class="brightfix-accept-all-lead"><?php esc_html_e( 'By ticking this box you accept:', 'brightfix' ); ?></p>
					<ul class="brightfix-accept-all-list">
						<?php
						foreach ( array( 'anthropic', 'gemini' ) as $p ) :
							$sum = Brightfix_Consent::summary( $p );
							foreach ( Brightfix_Consent::ITEMS as $item ) :
								?>
								<li class="brightfix-p-<?php echo esc_attr( $p ); ?>"><?php echo esc_html( $sum[ $item ] ); ?>
									<?php if ( 'terms' === $item ) : ?>
										<span class="brightfix-consent-links brightfix-inline-links">
											<?php foreach ( Brightfix_Consent::links( $p ) as $l ) : ?>
												<a href="<?php echo esc_url( $l[1] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $l[0] ); ?></a>
											<?php endforeach; ?>
										</span>
									<?php endif; ?>
								</li>
								<?php
							endforeach;
						endforeach;
						?>
						<li><?php esc_html_e( 'The', 'brightfix' ); ?> <a href="<?php echo esc_url( Brightfix_Consent::terms_url() ); ?>"><?php esc_html_e( 'Brightfix Terms of Use', 'brightfix' ); ?></a>, <?php esc_html_e( 'for yourself and for the owner of this website', 'brightfix' ); ?></li>
					</ul>
				</div>
				<details class="brightfix-consent-details">
					<summary><?php esc_html_e( 'Read each statement in full, or accept them one by one', 'brightfix' ); ?> <span class="brightfix-consent-details-extra"><?php esc_html_e( '(also: e-mail me a copy, withdraw)', 'brightfix' ); ?></span></summary>
				<?php
				foreach ( array( 'anthropic', 'gemini' ) as $p ) :
					$rec   = Brightfix_Consent::get( $p );
					$texts = Brightfix_Consent::texts( $p );
					?>
					<div class="brightfix-consent brightfix-p-<?php echo esc_attr( $p ); ?><?php echo $rec ? ' is-agreed' : ''; ?>" data-provider="<?php echo esc_attr( $p ); ?>" data-agreed="<?php echo $rec ? '1' : '0'; ?>">
						<?php if ( $rec ) : ?>
							<p class="brightfix-consent-ok">✓ <?php echo esc_html( sprintf( /* translators: 1: user login, 2: date */ __( 'Accepted by %1$s on %2$s.', 'brightfix' ), $rec['user'], wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $rec['time'] ) ) ); ?>
								<button type="button" class="button brightfix-consent-email brightfix-ml" data-provider="<?php echo esc_attr( $p ); ?>"><?php esc_html_e( 'Email me a copy', 'brightfix' ); ?></button>
								<span class="brightfix-consent-email-result" aria-live="polite"></span></p>
							<p class="brightfix-consent-fp"><?php echo esc_html( sprintf( /* translators: %s: hash */ __( 'Fingerprint of the text you accepted: %s', 'brightfix' ), (string) ( $rec['fingerprint'] ?? '—' ) ) ); ?></p>
							<p class="brightfix-consent-withdraw-row"><button type="button" class="button-link brightfix-consent-withdraw" data-provider="<?php echo esc_attr( $p ); ?>">
								<?php
								/* translators: %s: Anthropic (Claude) or Google (Gemini) */
								echo esc_html( sprintf( __( 'Stop sending to %s (withdraw my acceptance)', 'brightfix' ), Brightfix_Consent::provider_name( $p ) ) );
								?>
							</button></p>
						<?php elseif ( Brightfix_Consent::outdated( $p ) ) : ?>
							<p class="brightfix-consent-warn"><?php esc_html_e( 'The agreement was updated since you accepted it. Please read it and tick the boxes again: until then nothing is sent.', 'brightfix' ); ?></p>
						<?php endif; ?>
						<p class="brightfix-consent-intro">
							<?php
							/* translators: %s: Anthropic (Claude) or Google (Gemini) */
							echo esc_html( sprintf( __( 'The assistant runs on %s with your own API key. Before anything is sent, please read and accept:', 'brightfix' ), Brightfix_Consent::provider_name( $p ) ) );
							?>
						</p>
						<ul class="brightfix-consent-links">
							<?php foreach ( Brightfix_Consent::links( $p ) as $l ) : ?>
								<li><a href="<?php echo esc_url( $l[1] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $l[0] ); ?></a></li>
							<?php endforeach; ?>
						</ul>
						<?php foreach ( Brightfix_Consent::ITEMS as $item ) : ?>
							<label class="brightfix-check"><input type="checkbox" class="brightfix-agree" data-provider="<?php echo esc_attr( $p ); ?>" name="<?php echo esc_attr( $o ); ?>[<?php echo esc_attr( Brightfix_Consent::field( $p, $item ) ); ?>]" value="1" <?php checked( null !== $rec ); ?>> <span><?php echo esc_html( $texts[ $item ] ); ?></span></label>
						<?php endforeach; ?>
					</div>
				<?php endforeach; ?>
				<?php $trec = Brightfix_Consent::get( Brightfix_Consent::PLUGIN ); ?>
				<div class="brightfix-consent brightfix-consent-terms<?php echo $trec ? ' is-agreed' : ''; ?>" data-provider="plugin" data-agreed="<?php echo $trec ? '1' : '0'; ?>">
					<?php if ( $trec ) : ?>
						<p class="brightfix-consent-ok">✓ <?php echo esc_html( sprintf( /* translators: 1: user login, 2: date */ __( 'Terms of Use accepted by %1$s on %2$s.', 'brightfix' ), $trec['user'], wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $trec['time'] ) ) ); ?></p>
					<?php elseif ( Brightfix_Consent::outdated( Brightfix_Consent::PLUGIN ) ) : ?>
						<p class="brightfix-consent-warn"><?php esc_html_e( 'The Terms of Use were updated since you accepted them. Please read them and tick the box again: until then nothing is sent.', 'brightfix' ); ?></p>
					<?php endif; ?>
					<p class="brightfix-consent-intro"><?php esc_html_e( 'And the terms of this plugin:', 'brightfix' ); ?></p>
					<ul class="brightfix-consent-links"><li><a href="<?php echo esc_url( Brightfix_Consent::terms_url() ); ?>"><?php esc_html_e( 'Brightfix Terms of Use', 'brightfix' ); ?></a></li></ul>
					<label class="brightfix-check"><input type="checkbox" class="brightfix-agree" data-provider="plugin" name="<?php echo esc_attr( $o ); ?>[<?php echo esc_attr( Brightfix_Consent::TERMS_FIELD ); ?>]" value="1" <?php checked( null !== $trec ); ?>> <span><?php echo esc_html( Brightfix_Consent::terms_text() ); ?></span></label>
				</div>
				</details>
				<p class="description"><?php esc_html_e( 'Required before the assistant contacts the AI provider (also for Test connection and the model list). Each acceptance is recorded on this site with your user name, e-mail, the date and a fingerprint (SHA-256) of the exact text shown; use "Email me a copy" to keep your own copy. Save stays disabled until every box is ticked, and the server checks it again.', 'brightfix' ); ?></p>
			</div>
		</div>
		<?php
	}

	/** Gemini free/paid tier, with the warnings that go with it. */
	private static function gemini_tier_row( array $s, string $o ): void {
		$tier   = (string) $s['gemini_tier'];
		$region = self::region_hint();
		$labels = array(
			'paid'   => __( 'Paid tier (billing turned on for my Google Cloud project)', 'brightfix' ),
			'free'   => __( 'Free tier (no billing)', 'brightfix' ),
			'unsure' => __( 'Not sure', 'brightfix' ),
		);
		?>
		<div class="brightfix-field brightfix-tier-field" id="brightfix-gemini-tier">
			<div class="brightfix-field-label"><?php esc_html_e( 'Gemini tier', 'brightfix' ); ?></div>
			<div class="brightfix-field-control">
				<?php foreach ( $labels as $v => $l ) : ?>
					<label class="brightfix-choice"><input type="radio" name="<?php echo esc_attr( $o ); ?>[gemini_tier]" value="<?php echo esc_attr( $v ); ?>" <?php checked( $tier, $v ); ?>> <?php echo esc_html( $l ); ?></label>
				<?php endforeach; ?>
				<div class="brightfix-callout brightfix-callout-warn brightfix-tier-free" <?php echo 'paid' === $tier ? 'hidden' : ''; ?>>
					<strong><?php esc_html_e( 'Free tier: Google may use what you send', 'brightfix' ); ?></strong>
					<p><?php esc_html_e( 'On the free (unpaid) tier Google uses your prompts and the answers to improve its products, and human reviewers may read them. Google asks you not to send sensitive, confidential or personal information there. Your messages and the site content the assistant reads are part of what is sent.', 'brightfix' ); ?></p>
					<p><?php echo wp_kses( __( 'To keep your data out of product improvement, turn on <a href="https://ai.google.dev/gemini-api/docs/billing" target="_blank" rel="noopener noreferrer">billing for the Google Cloud project</a> of your API key (then pick "Paid tier" above), or use Claude.', 'brightfix' ), array( 'a' => array( 'href' => array(), 'target' => array(), 'rel' => array() ) ) ); ?></p>
				</div>
				<div class="brightfix-callout brightfix-callout-danger brightfix-tier-region" <?php echo ( '' === $region || 'paid' === $tier ) ? 'hidden' : ''; ?> data-region="<?php echo esc_attr( $region ); ?>">
					<strong><?php esc_html_e( 'EU/EEA, Switzerland or UK: use the paid tier', 'brightfix' ); ?></strong>
					<p>
						<?php
						/* translators: %s: reasons, e.g. "site language it_IT, time zone Europe/Rome" */
						echo esc_html( sprintf( __( 'This site looks like it is run from the EU/EEA, Switzerland or the UK (%s). Google\'s Gemini API terms allow only Paid Services when the API is used for people there. Turn on billing for your API key\'s project before using Gemini here, or use Claude.', 'brightfix' ), $region ) );
						?>
					</p>
				</div>
				<p class="description"><?php echo wp_kses( __( 'You can see your tier in <a href="https://aistudio.google.com/apikey" target="_blank" rel="noopener noreferrer">Google AI Studio</a> next to your key. This choice only changes the warnings shown here and in the chat; the plugin cannot check your billing.', 'brightfix' ), array( 'a' => array( 'href' => array(), 'target' => array(), 'rel' => array() ) ) ); ?></p>
			</div>
		</div>
		<?php
	}

	/** Independence and trademark notice (bottom of both screens). */
	/** Donations: see Brightfix_Donate (plain links only). */
	const DONATE_URL = Brightfix_Donate::URL;

	public static function legal_footer(): string {
		return '<footer class="brightfix-legal">'
			. '<p class="brightfix-donate">' . esc_html__( 'Brightfix is free. If it saves you time, you can support its development:', 'brightfix' ) . ' <a href="' . esc_url( self::DONATE_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Donate on Liberapay', 'brightfix' ) . '</a></p>'
			. esc_html__( 'Brightfix is an independent plugin. It is not made, endorsed or sponsored by Anthropic, Google or the WordPress Foundation. Claude is a trademark of Anthropic, PBC. Google and Gemini are trademarks of Google LLC. WordPress is a trademark of the WordPress Foundation. Names are used only to say which service the plugin connects to.', 'brightfix' )
			. '</footer>';
	}

	/** What each toggle does when it is on / off (shown under it and updated live as you switch). */
	public static function switch_texts(): array {
		$ai = Brightfix_Settings::ai_name();
		return array(
			'proxy_allow_private' => array(
				'on'  => __( 'On: the plugin may connect to your proxy even if it is on a private address (10.x, 172.16–31.x, 192.168.x, localhost or a VPN-only host). Only the proxy URL above is let through; everything else stays protected. Use this only for your own company gateway.', 'brightfix' ),
				'off' => __( 'Off (safer): the plugin only connects to public internet addresses, so it can\'t be tricked into calling machines inside your network. A proxy on a private address is refused, and Test connection tells you so.', 'brightfix' ),
			),
			'allow_debug_log'     => array(
				/* translators: %s: Claude or Gemini */
				'on'  => sprintf( __( 'On: %s can read the latest lines of wp-content/debug.log to explain errors. Emails, IP addresses, file paths and secrets are masked before anything is sent.', 'brightfix' ), $ai ),
				/* translators: %s: Claude or Gemini */
				'off' => sprintf( __( 'Off: %s cannot read the debug log, so "Analyze debug log" won\'t work.', 'brightfix' ), $ai ),
			),
			'allow_fetch'         => array(
				/* translators: %s: Claude or Gemini */
				'on'  => sprintf( __( 'On: %s and the Audit can load pages of this site (only this site) to check titles, meta tags, headings and speed.', 'brightfix' ), $ai ),
				'off' => __( 'Off: nothing loads your pages, so homepage, meta-tag and speed checks are skipped in the Audit and in the chat.', 'brightfix' ),
			),
			'allow_comments'      => array(
				/* translators: %s: Claude or Gemini */
				'on'  => sprintf( __( 'On: %s can read visitor comments (text, author name, post, date) to spot spam, and propose marking them as spam, trashing, unapproving or approving them. Nothing changes until you approve, and Undo puts them back. Emails, IP addresses and links are masked; on Gemini\'s free tier author names are hidden too.', 'brightfix' ), $ai ),
				/* translators: %s: Claude or Gemini */
				'off' => sprintf( __( 'Off: %s can\'t read or moderate comments; it explains the manual steps instead.', 'brightfix' ), $ai ),
			),
		);
	}

	private static function switch_state( string $name, bool $on ): void {
		$t = self::switch_texts()[ $name ];
		printf(
			'<p class="brightfix-switch-state %1$s" data-for="%2$s" data-on="%3$s" data-off="%4$s" aria-live="polite">%5$s</p>',
			$on ? 'is-on' : 'is-off',
			esc_attr( $name ),
			esc_attr( $t['on'] ),
			esc_attr( $t['off'] ),
			esc_html( $on ? $t['on'] : $t['off'] )
		);
	}

	public static function effort_labels(): array {
		return array(
			'default' => __( 'Model default', 'brightfix' ),
			'low'     => __( 'Low — fastest, cheapest', 'brightfix' ),
			'medium'  => __( 'Medium — recommended', 'brightfix' ),
			'high'    => __( 'High — more thorough', 'brightfix' ),
			'xhigh'   => __( 'Extra — long, complex tasks', 'brightfix' ),
			'max'     => __( 'Max — ⚠ 6× or more usage', 'brightfix' ),
		);
	}

	public static function notices(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! Brightfix_Util::can() || ! $screen || ! in_array( $screen->id, self::$hooks, true ) ) {
			return;
		}
		$status = Brightfix_API::saved_model_status();
		if ( 'missing' === $status || 'deprecated' === $status ) {
			$msg = 'missing' === $status
				? /* translators: %s: AI model ID */ __( 'The selected model "%s" is no longer offered. Choose another model in Brightfix → Settings.', 'brightfix' )
				: /* translators: %s: AI model ID */ __( 'The selected model "%s" is deprecated and will be retired. Consider switching to a newer model in Brightfix → Settings.', 'brightfix' );
			echo '<div class="notice notice-warning"><p>' . esc_html( sprintf( $msg, (string) Brightfix_Settings::get( 'model' ) ) ) . '</p></div>';
		}
		if ( Brightfix_Settings::decrypt_failed() ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'A saved API key or proxy token can no longer be decrypted (were the WordPress salts changed?). Please enter it again in Settings.', 'brightfix' ) . '</p></div>';
		}
	}

	public static function assets( $hook ): void {
		if ( ! in_array( (string) $hook, self::$hooks, true ) ) {
			return;
		}
		// One standalone, scope-isolated stylesheet (everything under .brightfix-ui).
		wp_enqueue_style( 'brightfix-admin', BRIGHTFIX_URL . 'assets/brightfix-admin.css', array(), BRIGHTFIX_VERSION );
		wp_enqueue_script( 'brightfix-admin', BRIGHTFIX_URL . 'assets/admin.js', array(), BRIGHTFIX_VERSION, array( 'in_footer' => true ) );
		wp_localize_script(
			'brightfix-admin',
			'Brightfix',
			array(
				'rest'        => untrailingslashit( rest_url( Brightfix_REST::NS ) ),
				// Works without pretty permalinks and on the WordPress install's own address.
				'restFallback' => site_url( 'index.php?rest_route=/' . Brightfix_REST::NS ),
				'nonce'       => wp_create_nonce( 'wp_rest' ),
				'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
				'configured'  => Brightfix_Settings::is_configured(),
				'settingsUrl' => admin_url( 'admin.php?page=brightfix-settings' ),
				'model'       => Brightfix_Settings::active_model(),
				'provider'    => Brightfix_Settings::provider(),
				'aiName'      => Brightfix_Settings::ai_name(),
				'maxSteps'    => (int) Brightfix_Settings::get( 'max_iterations' ),
				'effort'      => (string) Brightfix_Settings::get( 'effort' ),
				'effortLevels' => Brightfix_API::effort_levels( Brightfix_Settings::active_model() ),
				'effortLabels' => self::effort_labels(),
				'usage'       => Brightfix_Usage::summary(),
				'historyDays' => Brightfix_Threads::days(),
				'seoPlugin'   => Brightfix_Util::seo_plugin(),
				'consent'     => Brightfix_Consent::has( Brightfix_Settings::provider() ),
				'terms'       => Brightfix_Consent::has( Brightfix_Consent::PLUGIN ),
				'geminiTier'  => (string) Brightfix_Settings::get( 'gemini_tier' ),
				'region'      => self::region_hint(),
				'donate'      => Brightfix_Donate::js_data(),
				'siteLang'    => Brightfix_Lang::name( (string) get_locale() ),
				'rulesOn'     => count( array_filter( Brightfix_Comment_Rules::all(), static fn( $r ) => 'on' === ( $r['status'] ?? '' ) ) ),
			)
		);
	}

	/** Shown on the Assistant page while the agreement or the Terms of Use still need accepting. */
	public static function consent_banner(): string {
		if ( Brightfix_Consent::has( Brightfix_Settings::provider() ) ) {
			return '';
		}
		return '<div class="brightfix-consent-banner" id="brightfix-consent-banner" role="alert">'
			. '<p><strong>' . esc_html__( 'Action needed:', 'brightfix' ) . '</strong> '
			. esc_html__( 'The agreement or the Terms of Use changed, or aren\'t accepted yet. Until you accept them, Brightfix sends nothing to the AI and doesn\'t apply changes. Undo and reject still work.', 'brightfix' ) . '</p>'
			. '<a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=brightfix-settings#brightfix-agreement' ) ) . '">' . esc_html__( 'Open the Agreement', 'brightfix' ) . '</a>'
			. '</div>';
	}

	public static function page_app(): void {
		if ( ! Brightfix_Util::can() ) {
			return;
		}
		// Admin notices from WordPress and other plugins land right after .wp-header-end, i.e.
		// ABOVE the plugin, never inside it (the plugin's own UI lives in .brightfix-ui).
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every part is escaped where it is built; the logo is a static SVG.
		echo '<div class="wrap brightfix-wrap"><hr class="wp-header-end"><div class="brightfix-ui"><header class="brightfix-page-head"><div class="brightfix-page-title">' . self::logo() . '<h1>' . esc_html__( 'Brightfix', 'brightfix' ) . '</h1></div>'
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every part is escaped where it is built; the logo is a static SVG.
			. '<div class="brightfix-head-actions">' . Brightfix_Donate::header_button() . '<a class="button brightfix-head-link" href="' . esc_url( admin_url( 'admin.php?page=brightfix-settings' ) ) . '">' . esc_html__( 'Settings', 'brightfix' ) . '</a></div></header>'
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every part is escaped where it is built; the logo is a static SVG.
			. self::consent_banner()
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every part is escaped where it is built; the logo is a static SVG.
			. '<div id="brightfix-app"><noscript>' . esc_html__( 'JavaScript is required.', 'brightfix' ) . '</noscript></div>' . self::legal_footer() . '</div></div>';
	}

	/** The bundled Terms of Use, exactly as accepted (its SHA-256 is part of each acceptance record). */
	public static function page_terms(): void {
		if ( ! Brightfix_Util::can() ) {
			return;
		}
		$rec = Brightfix_Consent::get( Brightfix_Consent::PLUGIN );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every part is escaped where it is built; the logo is a static SVG.
		echo '<div class="wrap brightfix-wrap"><hr class="wp-header-end"><div class="brightfix-ui"><header class="brightfix-page-head"><div class="brightfix-page-title">' . self::logo() . '<h1>' . esc_html__( 'Terms of Use', 'brightfix' ) . '</h1></div>'
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every part is escaped where it is built; the logo is a static SVG.
			. '<div class="brightfix-head-actions">' . Brightfix_Donate::header_button() . '<a class="button brightfix-head-link" href="' . esc_url( admin_url( 'admin.php?page=brightfix-settings#brightfix-agreement' ) ) . '">' . esc_html__( '← Back to Settings', 'brightfix' ) . '</a></div></header>'
			. '<section class="brightfix-section brightfix-terms">' . wp_kses_post( Brightfix_Consent::terms_html() )
			. '<p class="brightfix-consent-fp">' . esc_html( sprintf( /* translators: 1: version, 2: hash */ __( 'Version %1$s · SHA-256 of this text: %2$s', 'brightfix' ), Brightfix_Consent::TERMS_VERSION, Brightfix_Consent::terms_hash() ) ) . '</p>'
			. ( $rec
				? '<p class="brightfix-consent-ok">✓ ' . esc_html( sprintf( /* translators: 1: user, 2: date */ __( 'Accepted by %1$s on %2$s.', 'brightfix' ), $rec['user'], wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $rec['time'] ) ) ) . '</p>'
				: '<p class="brightfix-consent-warn">' . esc_html__( 'Not accepted yet. Accept them in Settings → Agreement.', 'brightfix' ) . '</p>' )
			. '</section>' . self::legal_footer() . '</div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above.
	}

	public static function page_settings(): void {
		if ( ! Brightfix_Util::can() ) {
			return;
		}
		$s       = Brightfix_Settings::all();
		$o       = Brightfix_Settings::OPT;
		$has_key = '' !== Brightfix_Settings::api_key();
		$k_const = defined( 'BRIGHTFIX_API_KEY' ) && BRIGHTFIX_API_KEY;
		$u_const = defined( 'BRIGHTFIX_PROXY_URL' ) && BRIGHTFIX_PROXY_URL;
		$t_const = defined( 'BRIGHTFIX_PROXY_TOKEN' ) && BRIGHTFIX_PROXY_TOKEN;
		$has_tok = '' !== Brightfix_Settings::proxy_token();
		$usage   = Brightfix_Usage::summary();
		?>
		<div class="wrap brightfix-wrap">
			<?php /* Admin notices (WordPress, other plugins) go here: above the plugin, outside its UI. */ ?>
			<hr class="wp-header-end">
			<div class="brightfix-ui">
			<header class="brightfix-page-head">
				<div class="brightfix-page-title">
					<?php echo self::logo(); // phpcs:ignore WordPress.Security.EscapeOutput -- static SVG. ?>
					<div>
						<h1><?php esc_html_e( 'Brightfix — Settings', 'brightfix' ); ?></h1>
						<p class="brightfix-page-sub"><?php esc_html_e( 'Works with Claude (Anthropic) or Gemini (Google).', 'brightfix' ); ?></p>
					</div>
				</div>
				<div class="brightfix-head-actions">
					<?php echo Brightfix_Donate::header_button(); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside. ?>
					<a class="button brightfix-head-link" href="<?php echo esc_url( admin_url( 'admin.php?page=brightfix' ) ); ?>"><?php esc_html_e( 'Open the assistant', 'brightfix' ); ?></a>
				</div>
			</header>
			<form method="post" action="options.php" class="brightfix-settings-form">
				<?php settings_fields( 'brightfix_group' ); ?>
				<section class="brightfix-section">
					<div class="brightfix-section-head">
						<h2><?php esc_html_e( 'AI provider', 'brightfix' ); ?></h2>
						<p><?php esc_html_e( 'Choose which AI the assistant uses. Settings for both are kept, so you can switch at any time.', 'brightfix' ); ?></p>
					</div>
					<div class="brightfix-fields">
						<div class="brightfix-field">
						<div class="brightfix-field-label"><?php esc_html_e( 'AI provider', 'brightfix' ); ?></div>
						<div class="brightfix-field-control">
							<label class="brightfix-choice"><input type="radio" name="<?php echo esc_attr( $o ); ?>[provider]" value="anthropic" <?php checked( $s['provider'], 'anthropic' ); ?>> <?php esc_html_e( 'Claude (Anthropic)', 'brightfix' ); ?></label>
							<label class="brightfix-choice"><input type="radio" name="<?php echo esc_attr( $o ); ?>[provider]" value="gemini" <?php checked( $s['provider'], 'gemini' ); ?>> <?php esc_html_e( 'Gemini (Google)', 'brightfix' ); ?></label>
							<p class="description"><?php esc_html_e( 'Both providers get the same tools and the same approval workflow. Settings for each provider are kept, so you can switch back at any time.', 'brightfix' ); ?></p>
							<p class="brightfix-consent-note"><?php esc_html_e( 'To use the assistant you must accept the AI provider\'s terms and the Brightfix Terms of Use.', 'brightfix' ); ?> <a href="#brightfix-agreement" class="brightfix-goto-agreement"><?php esc_html_e( 'Go to the Agreement section', 'brightfix' ); ?></a></p>
						</div>
					</div>
					</div>
				</section>
				<section class="brightfix-section brightfix-p-gemini">
					<div class="brightfix-section-head">
						<h2><?php esc_html_e( 'Gemini connection', 'brightfix' ); ?></h2>
						<p><?php esc_html_e( 'Your Google Gemini API key and model.', 'brightfix' ); ?></p>
					</div>
					<div class="brightfix-fields">
						<?php self::gemini_rows( $s, $o ); ?>
					</div>
				</section>
				<section class="brightfix-section brightfix-p-anthropic">
					<div class="brightfix-section-head">
						<h2><?php esc_html_e( 'Claude connection', 'brightfix' ); ?></h2>
						<p><?php esc_html_e( 'Connect directly with an Anthropic API key, or through your own gateway.', 'brightfix' ); ?></p>
					</div>
					<div class="brightfix-fields">
						<div class="brightfix-field">
						<div class="brightfix-field-label"><?php esc_html_e( 'Connection', 'brightfix' ); ?></div>
						<div class="brightfix-field-control">
							<label class="brightfix-choice"><input type="radio" name="<?php echo esc_attr( $o ); ?>[auth_mode]" value="api_key" <?php checked( $s['auth_mode'], 'api_key' ); ?>> <?php esc_html_e( 'Direct to Anthropic API (API key)', 'brightfix' ); ?></label>
							<label class="brightfix-choice"><input type="radio" name="<?php echo esc_attr( $o ); ?>[auth_mode]" value="proxy" <?php checked( $s['auth_mode'], 'proxy' ); ?>> <?php esc_html_e( 'Proxy / gateway endpoint', 'brightfix' ); ?></label>
							<p class="description brightfix-when-key"><?php esc_html_e( 'The plugin calls the Anthropic API directly with your API key.', 'brightfix' ); ?></p>
							<p class="description brightfix-when-proxy"><?php esc_html_e( 'A proxy must accept the same request body as the Anthropic Messages API (/v1/messages) and return its response.', 'brightfix' ); ?></p>
						</div>
					</div>
						<div class="brightfix-field">
						<div class="brightfix-field-label">
							<label for="brightfix_api_key"><?php esc_html_e( 'Anthropic API key', 'brightfix' ); ?></label><br>
							<span class="brightfix-req brightfix-when-key"><?php esc_html_e( 'Required', 'brightfix' ); ?></span>
							<span class="brightfix-opt brightfix-when-proxy"><?php esc_html_e( 'Optional with a proxy', 'brightfix' ); ?></span>
						</div>
						<div class="brightfix-field-control">
							<?php if ( $k_const ) : ?>
								<p class="brightfix-saved">✓ <?php echo esc_html( sprintf( /* translators: %s: shortened key */ __( 'Defined in wp-config.php (BRIGHTFIX_API_KEY): %s', 'brightfix' ), Brightfix_Settings::hint( Brightfix_Settings::api_key() ) ) ); ?></p>
							<?php else : ?>
								<div class="brightfix-secret">
									<input type="password" id="brightfix_api_key" class="regular-text" autocomplete="new-password" spellcheck="false" name="<?php echo esc_attr( $o ); ?>[api_key]" placeholder="<?php echo esc_attr( $has_key ? __( 'Leave blank to keep the saved key', 'brightfix' ) : 'sk-ant-...' ); ?>">
									<button type="button" class="button brightfix-reveal" data-target="brightfix_api_key" aria-label="<?php esc_attr_e( 'Show or hide', 'brightfix' ); ?>"><?php esc_html_e( 'Show', 'brightfix' ); ?></button>
								</div>
								<?php if ( $has_key ) : ?>
									<p class="brightfix-saved">✓ <?php echo esc_html( sprintf( /* translators: %s: shortened key */ __( 'Saved key: %s', 'brightfix' ), Brightfix_Settings::hint( Brightfix_Settings::api_key() ) ) ); ?>
										<button type="button" class="button brightfix-danger-solid brightfix-remove-secret brightfix-ml" data-secret="api_key"><?php esc_html_e( 'Remove saved key', 'brightfix' ); ?></button></p>
								<?php else : ?>
									<p class="brightfix-unsaved brightfix-when-key"><?php esc_html_e( 'No key saved yet.', 'brightfix' ); ?></p>
								<?php endif; ?>
								<p class="description"><?php echo wp_kses( __( 'For security the key is never shown again after saving; the hint above confirms which key is stored. With a proxy, a key entered here is forwarded as <code>x-api-key</code> (leave it blank if your gateway holds the key). Safer: <code>define( \'BRIGHTFIX_API_KEY\', \'sk-ant-...\' );</code> in wp-config.php.', 'brightfix' ), array( 'code' => array() ) ); ?></p>
							<?php endif; ?>
						</div>
					</div>
						<div class="brightfix-field">
						<div class="brightfix-field-label"><label for="brightfix_workspace_id"><?php esc_html_e( 'Workspace ID', 'brightfix' ); ?></label><br><span class="brightfix-opt"><?php esc_html_e( 'Only if your key needs it', 'brightfix' ); ?></span></div>
						<div class="brightfix-field-control">
							<?php if ( defined( 'BRIGHTFIX_WORKSPACE_ID' ) && BRIGHTFIX_WORKSPACE_ID ) : ?>
								<p class="brightfix-saved">✓ <?php echo esc_html( sprintf( /* translators: %s: workspace ID */ __( 'Defined in wp-config.php (BRIGHTFIX_WORKSPACE_ID): %s', 'brightfix' ), Brightfix_Settings::workspace_id() ) ); ?></p>
							<?php else : ?>
								<input type="text" id="brightfix_workspace_id" class="regular-text" spellcheck="false" name="<?php echo esc_attr( $o ); ?>[workspace_id]" value="<?php echo esc_attr( $s['workspace_id'] ); ?>" placeholder="wrkspc_…">
							<?php endif; ?>
							<p class="description"><?php echo wp_kses( __( 'Leave empty for normal workspace API keys. Fill it in if Test connection says the key "is not scoped to a workspace": copy the ID from the Claude Console (Settings → Workspaces). Sent as the <code>anthropic-workspace-id</code> header.', 'brightfix' ), array( 'code' => array() ) ); ?></p>
						</div>
					</div>
						<div class="brightfix-field brightfix-row-proxy">
						<div class="brightfix-field-label"><label for="brightfix_proxy_url"><?php esc_html_e( 'Proxy URL', 'brightfix' ); ?></label><br><span class="brightfix-req"><?php esc_html_e( 'Required', 'brightfix' ); ?></span></div>
						<div class="brightfix-field-control">
							<?php if ( $u_const ) : ?>
								<p class="brightfix-saved">✓ <?php echo esc_html( sprintf( /* translators: %s: proxy URL */ __( 'Defined in wp-config.php (BRIGHTFIX_PROXY_URL): %s', 'brightfix' ), Brightfix_Settings::proxy_url() ) ); ?></p>
								<input type="hidden" name="<?php echo esc_attr( $o ); ?>[proxy_url]" value="<?php echo esc_attr( $s['proxy_url'] ); ?>">
							<?php else : ?>
								<input type="url" id="brightfix_proxy_url" class="regular-text" name="<?php echo esc_attr( $o ); ?>[proxy_url]" value="<?php echo esc_attr( $s['proxy_url'] ); ?>" placeholder="https://gateway.example.com/v1/messages">
								<p class="description"><?php esc_html_e( 'The gateway\'s Anthropic Messages endpoint. A base URL like https://gateway.example.com is completed to …/v1/messages automatically.', 'brightfix' ); ?></p>
							<?php endif; ?>
							<p><label class="brightfix-switch"><input type="checkbox" name="<?php echo esc_attr( $o ); ?>[proxy_allow_private]" value="1" <?php checked( (int) $s['proxy_allow_private'], 1 ); ?>><span class="brightfix-switch-ui" aria-hidden="true"></span><span class="brightfix-switch-text"><?php esc_html_e( 'My proxy is on an internal network (private IP / VPN / company gateway)', 'brightfix' ); ?></span></label></p>
							<?php self::switch_state( 'proxy_allow_private', (bool) $s['proxy_allow_private'] ); ?>
						</div>
					</div>
						<div class="brightfix-field brightfix-row-proxy">
						<div class="brightfix-field-label"><label for="brightfix_proxy_token"><?php esc_html_e( 'Proxy token', 'brightfix' ); ?></label><br><span class="brightfix-opt"><?php esc_html_e( 'If your gateway needs one', 'brightfix' ); ?></span></div>
						<div class="brightfix-field-control">
							<?php if ( $t_const ) : ?>
								<p class="brightfix-saved">✓ <?php echo esc_html( sprintf( /* translators: %s: shortened token */ __( 'Defined in wp-config.php (BRIGHTFIX_PROXY_TOKEN): %s', 'brightfix' ), Brightfix_Settings::hint( Brightfix_Settings::proxy_token() ) ) ); ?></p>
							<?php else : ?>
								<div class="brightfix-secret">
									<input type="password" id="brightfix_proxy_token" class="regular-text" autocomplete="new-password" spellcheck="false" name="<?php echo esc_attr( $o ); ?>[proxy_token]" placeholder="<?php echo esc_attr( $has_tok ? __( 'Leave blank to keep the saved token', 'brightfix' ) : '' ); ?>">
									<button type="button" class="button brightfix-reveal" data-target="brightfix_proxy_token"><?php esc_html_e( 'Show', 'brightfix' ); ?></button>
								</div>
								<?php if ( $has_tok ) : ?>
									<p class="brightfix-saved">✓ <?php echo esc_html( sprintf( /* translators: %s: shortened token */ __( 'Saved token: %s', 'brightfix' ), Brightfix_Settings::hint( Brightfix_Settings::proxy_token() ) ) ); ?>
										<button type="button" class="button brightfix-danger-solid brightfix-remove-secret brightfix-ml" data-secret="proxy_token"><?php esc_html_e( 'Remove saved token', 'brightfix' ); ?></button></p>
								<?php endif; ?>
							<?php endif; ?>
							<p>
								<label for="brightfix_auth_header"><?php esc_html_e( 'Send token as', 'brightfix' ); ?></label>
								<select id="brightfix_auth_header" name="<?php echo esc_attr( $o ); ?>[proxy_auth_header]">
									<option value="authorization" <?php selected( $s['proxy_auth_header'], 'authorization' ); ?>>Authorization: Bearer &lt;token&gt;</option>
									<option value="x-api-key" <?php selected( $s['proxy_auth_header'], 'x-api-key' ); ?>>x-api-key: &lt;token&gt;</option>
									<option value="custom" <?php selected( $s['proxy_auth_header'], 'custom' ); ?>><?php esc_html_e( 'Custom header…', 'brightfix' ); ?></option>
								</select>
								<input type="text" id="brightfix_custom_header" class="brightfix-custom-header" name="<?php echo esc_attr( $o ); ?>[proxy_custom_header]" value="<?php echo esc_attr( $s['proxy_custom_header'] ); ?>" placeholder="api-key" aria-label="<?php esc_attr_e( 'Custom header name', 'brightfix' ); ?>">
							</p>
						</div>
					</div>
						<div class="brightfix-field">
						<div class="brightfix-field-label"><label for="brightfix_model"><?php esc_html_e( 'Model', 'brightfix' ); ?></label></div>
						<div class="brightfix-field-control">
							<?php
							// Server-rendered from the last fetched list so the field works even before
							// JavaScript refreshes it with the live list.
							$last   = get_option( Brightfix_API::MODELS_OPT );
							$models = (array) ( $last['models'] ?? array() );
							$known  = in_array( $s['model'], array_column( $models, 'id' ), true );
							?>
							<div class="brightfix-model-row">
								<select id="brightfix_model" name="<?php echo esc_attr( $o ); ?>[model]" data-saved="<?php echo esc_attr( $s['model'] ); ?>">
									<?php if ( ! $known ) : ?>
										<option value="<?php echo esc_attr( $s['model'] ); ?>" selected><?php echo esc_html( $s['model'] . ( $models ? ' — ' . __( 'not in the current list', 'brightfix' ) : '' ) ); ?></option>
									<?php endif; ?>
									<?php foreach ( $models as $m ) : ?>
										<option value="<?php echo esc_attr( $m['id'] ); ?>" <?php selected( $s['model'], $m['id'] ); ?>><?php echo esc_html( $m['name'] . ' — ' . $m['id'] . ( 'deprecated' === $m['lifecycle'] ? ' (' . __( 'deprecated', 'brightfix' ) . ')' : '' ) ); ?></option>
									<?php endforeach; ?>
									<option value="__custom__"><?php esc_html_e( 'Other model ID…', 'brightfix' ); ?></option>
								</select>
								<button type="button" class="button" id="brightfix-models-refresh" title="<?php esc_attr_e( 'Fetch the latest model list', 'brightfix' ); ?>">↻ <?php esc_html_e( 'Refresh list', 'brightfix' ); ?></button>
							</div>
							<input type="text" id="brightfix_model_custom" class="regular-text brightfix-model-custom" name="<?php echo esc_attr( $o ); ?>[model_custom]" value="" placeholder="<?php esc_attr_e( 'Exact model ID, e.g. as your gateway names it', 'brightfix' ); ?>" hidden>
							<p id="brightfix-models-status" class="description" aria-live="polite"><?php esc_html_e( 'The list comes live from Anthropic (or your gateway): new models appear and retired ones disappear automatically.', 'brightfix' ); ?></p>
						</div>
					</div>
					</div>
				</section>
				<section class="brightfix-section brightfix-language">
					<div class="brightfix-section-head">
						<h2><?php esc_html_e( 'Language', 'brightfix' ); ?></h2>
						<p><?php esc_html_e( 'The language Brightfix talks to you in, separate from your site\'s language.', 'brightfix' ); ?></p>
					</div>
					<div class="brightfix-fields">
						<div class="brightfix-field">
						<div class="brightfix-field-label"><label for="brightfix_reply_language"><?php esc_html_e( 'Talk to me in', 'brightfix' ); ?></label></div>
						<div class="brightfix-field-control">
							<?php
							$rl        = Brightfix_Lang::clean( $s['reply_language'] ?? 'user' );
							$user_loc  = function_exists( 'get_user_locale' ) ? (string) get_user_locale() : (string) get_locale();
							$site_loc  = (string) get_locale();
							/* translators: %s: language name, e.g. English */
							$user_lbl = sprintf( __( 'Your WordPress language (%s)', 'brightfix' ), Brightfix_Lang::name( $user_loc ) );
							/* translators: %s: language name, e.g. Italian */
							$site_lbl = sprintf( __( 'Same as the site (%s)', 'brightfix' ), Brightfix_Lang::name( $site_loc ) );
							?>
							<select id="brightfix_reply_language" name="<?php echo esc_attr( $o ); ?>[reply_language]">
								<option value="user" <?php selected( $rl, 'user' ); ?>><?php echo esc_html( $user_lbl ); ?></option>
								<option value="site" <?php selected( $rl, 'site' ); ?>><?php echo esc_html( $site_lbl ); ?></option>
								<?php foreach ( Brightfix_Lang::NAMES as $code => $lang_name ) : ?>
									<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $rl, $code ); ?>><?php echo esc_html( $lang_name ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Replies, buttons and suggestions use this language. Changes to your site are always written in each page\'s own language, and when that is not your language the change also shows what it means.', 'brightfix' ); ?></p>
							<p class="description"><?php echo esc_html( Brightfix_Lang::site_summary() ); ?></p>
						</div>
					</div>
					</div>
				</section>
				<section class="brightfix-section">
					<div class="brightfix-section-head">
						<h2><?php esc_html_e( 'Behaviour & limits', 'brightfix' ); ?></h2>
						<p><?php esc_html_e( 'How hard the AI works on each message, and how much it may spend.', 'brightfix' ); ?></p>
					</div>
					<div class="brightfix-fields">
						<div class="brightfix-field">
						<div class="brightfix-field-label"><label for="brightfix_effort"><?php esc_html_e( 'Effort', 'brightfix' ); ?></label></div>
						<div class="brightfix-field-control">
							<?php $levels = Brightfix_API::effort_levels( Brightfix_Settings::active_model() ); ?>
							<select id="brightfix_effort" name="<?php echo esc_attr( $o ); ?>[effort]">
								<?php foreach ( self::effort_labels() as $val => $label ) : ?>
									<option value="<?php echo esc_attr( $val ); ?>" <?php selected( $s['effort'], $val ); ?> <?php disabled( is_array( $levels ) && 'default' !== $val && ! in_array( $val, $levels, true ) ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
							<p id="brightfix-effort-note" class="description"><?php esc_html_e( 'Higher effort means more thorough answers, but slower replies and more tokens (Max can use 6× or more). Medium is recommended for this assistant: it uses tools a lot and must answer within your host\'s time limit. Levels a model doesn\'t offer are greyed out; you can also change effort per chat.', 'brightfix' ); ?></p>
						</div>
					</div>
						<div class="brightfix-field">
						<div class="brightfix-field-label"><label for="brightfix_max_tokens"><?php esc_html_e( 'Max response tokens', 'brightfix' ); ?></label></div>
						<div class="brightfix-field-control"><input type="number" id="brightfix_max_tokens" min="512" max="32000" name="<?php echo esc_attr( $o ); ?>[max_tokens]" value="<?php echo esc_attr( (string) $s['max_tokens'] ); ?>"></div>
					</div>
						<div class="brightfix-field">
						<div class="brightfix-field-label"><label for="brightfix_iter"><?php esc_html_e( 'Max tool steps per message', 'brightfix' ); ?></label></div>
						<div class="brightfix-field-control"><input type="number" id="brightfix_iter" min="1" max="20" name="<?php echo esc_attr( $o ); ?>[max_iterations]" value="<?php echo esc_attr( (string) $s['max_iterations'] ); ?>">
							<p class="description"><?php esc_html_e( 'Each step is one API call and one short HTTP request from your browser.', 'brightfix' ); ?></p></div>
					</div>
						<div class="brightfix-field">
						<div class="brightfix-field-label"><label for="brightfix_timeout"><?php esc_html_e( 'API timeout (seconds)', 'brightfix' ); ?></label></div>
						<div class="brightfix-field-control"><input type="number" id="brightfix_timeout" min="15" max="300" name="<?php echo esc_attr( $o ); ?>[request_timeout]" value="<?php echo esc_attr( (string) $s['request_timeout'] ); ?>">
							<p class="description"><?php esc_html_e( 'Keep this below your host\'s request time limit (often 60–120 s).', 'brightfix' ); ?></p></div>
					</div>
						<div class="brightfix-field">
						<div class="brightfix-field-label"><label for="brightfix_budget"><?php esc_html_e( 'Daily token budget', 'brightfix' ); ?></label></div>
						<div class="brightfix-field-control"><input type="number" id="brightfix_budget" min="0" step="10000" name="<?php echo esc_attr( $o ); ?>[daily_token_budget]" value="<?php echo esc_attr( (string) $s['daily_token_budget'] ); ?>">
							<p class="description"><?php echo esc_html( sprintf( /* translators: 1: used tokens, 2: requests */ __( '0 = unlimited. Input + output tokens per UTC day (cache reads count 10%%). Used today: %1$s tokens in %2$s requests.', 'brightfix' ), number_format_i18n( $usage['used'] ), number_format_i18n( $usage['requests'] ) ) ); ?></p></div>
					</div>
					</div>
				</section>
				<section class="brightfix-section">
					<div class="brightfix-section-head">
						<h2><?php esc_html_e( 'Privacy & chat history', 'brightfix' ); ?></h2>
						<p><?php esc_html_e( 'What the AI may read, and how long chats are kept.', 'brightfix' ); ?></p>
					</div>
					<div class="brightfix-fields">
						<div class="brightfix-field">
						<div class="brightfix-field-label"><?php esc_html_e( 'Privacy', 'brightfix' ); ?></div>
						<div class="brightfix-field-control">
							<label class="brightfix-switch"><input type="checkbox" name="<?php echo esc_attr( $o ); ?>[allow_debug_log]" value="1" <?php checked( (int) $s['allow_debug_log'], 1 ); ?>><span class="brightfix-switch-ui" aria-hidden="true"></span><span class="brightfix-switch-text"><?php esc_html_e( 'Let the AI read the debug log (emails, IPs, paths and secrets are masked)', 'brightfix' ); ?></span></label>
							<?php self::switch_state( 'allow_debug_log', (bool) $s['allow_debug_log'] ); ?>
							<label class="brightfix-switch"><input type="checkbox" name="<?php echo esc_attr( $o ); ?>[allow_fetch]" value="1" <?php checked( (int) $s['allow_fetch'], 1 ); ?>><span class="brightfix-switch-ui" aria-hidden="true"></span><span class="brightfix-switch-text"><?php esc_html_e( 'Let the AI fetch pages on this site (to check tags and speed)', 'brightfix' ); ?></span></label>
							<?php self::switch_state( 'allow_fetch', (bool) $s['allow_fetch'] ); ?>
							<label class="brightfix-switch"><input type="checkbox" name="<?php echo esc_attr( $o ); ?>[allow_comments]" value="1" <?php checked( (int) ( $s['allow_comments'] ?? 1 ), 1 ); ?>><span class="brightfix-switch-ui" aria-hidden="true"></span><span class="brightfix-switch-text"><?php esc_html_e( 'Let the AI read comments and propose moderating them (emails, IPs and links are masked; on Gemini\'s free tier, names too)', 'brightfix' ); ?></span></label>
							<?php self::switch_state( 'allow_comments', (bool) ( $s['allow_comments'] ?? 1 ) ); ?>
							<p class="description"><?php esc_html_e( 'Whatever the AI reads (site info, post text, log excerpts) is sent to the AI provider selected above: Anthropic (or your proxy) for Claude, Google for Gemini. The AI cannot change anything without your approval.', 'brightfix' ); ?></p>
						</div>
					</div>
						<div class="brightfix-field">
						<div class="brightfix-field-label"><label for="brightfix_history_days"><?php esc_html_e( 'Keep chat history', 'brightfix' ); ?></label></div>
						<div class="brightfix-field-control">
							<?php $custom_days = ! in_array( (int) $s['history_days'], Brightfix_Settings::HISTORY_DAYS, true ); ?>
							<select id="brightfix_history_days" name="<?php echo esc_attr( $o ); ?>[history_days]">
								<?php
								foreach ( Brightfix_Settings::HISTORY_DAYS as $d ) :
									/* translators: %d: number of days */
									$lbl = 0 === $d ? __( "Don't save chats", 'brightfix' ) : sprintf( _n( '%d day', '%d days', $d, 'brightfix' ), $d ) . ( 7 === $d ? ' ' . __( '(default)', 'brightfix' ) : '' );
									?>
									<option value="<?php echo esc_attr( (string) $d ); ?>" <?php selected( (int) $s['history_days'], $d ); ?>><?php echo esc_html( $lbl ); ?></option>
								<?php endforeach; ?>
								<option value="custom" <?php selected( $custom_days ); ?>><?php esc_html_e( 'Custom…', 'brightfix' ); ?></option>
							</select>
							<span class="brightfix-custom-days" <?php echo $custom_days ? '' : 'hidden'; ?>>
								<input type="number" id="brightfix_history_custom" min="1" max="3650" step="1" name="<?php echo esc_attr( $o ); ?>[history_days_custom]" value="<?php echo esc_attr( $custom_days ? (string) (int) $s['history_days'] : '' ); ?>" aria-label="<?php esc_attr_e( 'Number of days', 'brightfix' ); ?>" placeholder="45">
								<span><?php esc_html_e( 'days', 'brightfix' ); ?></span>
							</span>
							<button type="button" class="button brightfix-danger-solid brightfix-ml" id="brightfix-delete-chats"><?php esc_html_e( 'Delete all saved chats now', 'brightfix' ); ?></button>
							<span id="brightfix-delete-chats-result" class="brightfix-ml" aria-live="polite"></span>
							<p class="description"><?php esc_html_e( 'Chats are saved in this site\'s database, so they are still there after a reload; delete any chat from the chat list. Chats not used for this long are deleted automatically. Each admin sees only their own chats. "Don\'t save chats" also deletes the saved ones.', 'brightfix' ); ?></p>
						</div>
					</div>
					</div>
				</section>
				<section class="brightfix-section brightfix-test-card">
					<div class="brightfix-section-head">
						<h2><?php esc_html_e( 'Test connection', 'brightfix' ); ?></h2>
						<p><?php esc_html_e( 'Tests what is in the form right now — no need to save first. Blank key/token fields use the saved ones.', 'brightfix' ); ?></p>
					</div>
					<div class="brightfix-test-row">
						<button type="button" class="button button-secondary" id="brightfix-test"><?php esc_html_e( 'Test connection', 'brightfix' ); ?></button>
						<span id="brightfix-test-result" class="brightfix-test-result" aria-live="polite"></span>
					</div>
					<div id="brightfix-test-steps" class="brightfix-steps" hidden></div>
				</section>
				<section class="brightfix-section brightfix-agreement" id="brightfix-agreement">
					<div class="brightfix-section-head">
						<h2><?php esc_html_e( 'Agreement', 'brightfix' ); ?></h2>
						<p><?php esc_html_e( 'The AI provider\'s terms and the Brightfix Terms of Use. Required before the assistant can be used.', 'brightfix' ); ?>
							<?php $agreed_now = Brightfix_Consent::has( Brightfix_Settings::provider() ); ?>
							<span class="brightfix-agree-badge <?php echo $agreed_now ? 'is-ok' : 'is-needed'; ?>" data-ok="<?php esc_attr_e( 'Accepted', 'brightfix' ); ?>" data-needed="<?php esc_attr_e( 'Action needed', 'brightfix' ); ?>"><?php echo esc_html( $agreed_now ? __( 'Accepted', 'brightfix' ) : __( 'Action needed', 'brightfix' ) ); ?></span></p>
					</div>
					<div class="brightfix-fields">
						<?php self::consent_rows( $o ); ?>
					</div>
				</section>
				<div class="brightfix-savebar">
					<span class="brightfix-save-hint" id="brightfix-save-hint" aria-live="polite" hidden><?php esc_html_e( 'To save, tick every box in the', 'brightfix' ); ?> <a href="#brightfix-agreement" class="brightfix-goto-agreement"><?php esc_html_e( 'Agreement section', 'brightfix' ); ?></a>.</span>
					<?php submit_button(); ?>
				</div>
			</form>
			<section class="brightfix-section brightfix-danger-zone">
				<div class="brightfix-section-head">
					<h2><?php esc_html_e( 'Danger zone', 'brightfix' ); ?></h2>
					<p><?php esc_html_e( 'Clear what the assistant collected, or start over completely.', 'brightfix' ); ?></p>
				</div>
				<div class="brightfix-test-row">
					<button type="button" class="button brightfix-danger-solid" id="brightfix-clear-data"><?php esc_html_e( 'Clear assistant data…', 'brightfix' ); ?></button>
					<span id="brightfix-clear-result" aria-live="polite"></span>
				</div>
				<p class="description"><?php esc_html_e( 'Choose what to empty: chats, approvals (waiting, history and blocked), suggestions, the saved audit and comment rules. Your settings and API keys stay.', 'brightfix' ); ?></p>
				<div class="brightfix-test-row">
					<button type="button" class="button brightfix-danger-solid" id="brightfix-reset"><?php esc_html_e( 'Reset plugin…', 'brightfix' ); ?></button>
					<span id="brightfix-reset-result" aria-live="polite"></span>
				</div>
				<p class="description"><?php esc_html_e( 'Everything: all settings, saved API keys and tokens, chats, approvals history, suggestions, blocked items, comment rules, the saved audit, usage counters and caches, as if just installed. Changes already applied to your site (for example SEO descriptions) stay as they are. Keys defined in wp-config.php are not affected.', 'brightfix' ); ?></p>
			</section>
			<?php echo self::legal_footer(); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside. ?>
			</div><!-- .brightfix-ui -->
		</div>
		<?php
	}
}
