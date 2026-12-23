<?php
/**
 * Vendor CPT + admin meta box.
 *
 * @package NKVSVS
 */

namespace NKVSVS;

defined( 'ABSPATH' ) || exit;

final class Vendors {

	public const POST_TYPE = 'nkv_vendor';

	private static ?Vendors $instance = null;
	public static function instance(): Vendors { return self::$instance ??= new self(); }

	public function init(): void {
		add_action( 'init', [ $this, 'register_cpt' ] );
		add_action( 'init', [ $this, 'register_public_meta' ] );
		add_action( 'add_meta_boxes', [ $this, 'add_meta_box' ] );
		add_action( 'save_post_' . self::POST_TYPE, [ $this, 'save' ], 10, 2 );
		// Block direct front-end access to a single vendor — Elementor still queries the CPT
		// via WP_Query, but no public URL renders the full vendor post.
		add_action( 'template_redirect', [ $this, 'block_single_vendor' ] );
	}

	public function register_cpt(): void {
		register_post_type(
			self::POST_TYPE,
			[
				'label'        => __( 'Prodejci (Stripe)', 'nkz-woo-stripe-vendor-split' ),
				'labels'       => [
					'name'          => __( 'Prodejci', 'nkz-woo-stripe-vendor-split' ),
					'singular_name' => __( 'Prodejce', 'nkz-woo-stripe-vendor-split' ),
					'add_new_item'  => __( 'Přidat prodejce', 'nkz-woo-stripe-vendor-split' ),
					'edit_item'     => __( 'Upravit prodejce', 'nkz-woo-stripe-vendor-split' ),
				],
				// `public => true` + `show_in_nav_menus => true` is required so Elementor Pro
				// Loop Grid shows the CPT in its source dropdown. Who renders the public
				// vendor page depends on the install:
				//  - AOZ storefront module loaded → storefront owns `/vendor/<slug>/`, the CPT
				//    has no URL of its own and every single request is 404'd.
				//  - no storefront (Screeno) → CPT gets `/prodejce/<slug>/`, only ACTIVE vendors
				//    render, every other status is 404'd in `block_single_vendor()`.
				// Sensitive meta (email, IČO, fees, Stripe IDs) is never exposed either way.
				'public'              => true,
				'publicly_queryable'  => true,
				'show_in_rest'        => true,
				'exclude_from_search' => true,
				'show_in_nav_menus'   => true,
				'has_archive'         => false,
				'rewrite'             => self::storefront_owns_pages() ? false : [
					'slug'       => self::rewrite_slug(),
					'with_front' => false,
				],
				'show_ui'             => true,
				'show_in_menu'        => true,
				'menu_icon'           => 'dashicons-businessperson',
				'supports'            => [ 'title', 'thumbnail' ],
				'capability_type'     => 'page',
				'map_meta_cap'        => true,
			]
		);
	}

	/**
	 * URL slug for single vendor profiles. Filterable so a site can move the
	 * base (e.g. `/vendor/`) without code changes.
	 */
	/**
	 * True when the NKZ Marketplace storefront module (AOZ) is loaded – it then
	 * owns the public vendor pages and the Screeno `/prodejce/<slug>/` pages +
	 * `nkv-vendor` Elementor tags stay off, so there is one URL and one tag group.
	 */
	public static function storefront_owns_pages(): bool {
		return defined( 'NKZMP_STOREFRONT_VERSION' );
	}

	public static function rewrite_slug(): string {
		return (string) apply_filters( 'nkv_svs_vendor_rewrite_slug', 'prodejce' );
	}

	/**
	 * Resolve the vendor post ID for a given context post.
	 *
	 * - On a vendor post → that post.
	 * - On a product → the linked vendor via `_nkv_vendor_id`.
	 * - Otherwise → 0.
	 *
	 * Lets the Elementor dynamic tags render vendor data on a product template,
	 * not just on the vendor profile.
	 */
	public static function resolve_vendor_id( int $post_id = 0 ): int {
		$post_id = $post_id ?: (int) get_the_ID();
		if ( ! $post_id ) {
			return 0;
		}
		$type = get_post_type( $post_id );
		if ( self::POST_TYPE === $type ) {
			return $post_id;
		}
		if ( 'product' === $type ) {
			return (int) get_post_meta( $post_id, '_nkv_vendor_id', true );
		}
		return 0;
	}

	/**
	 * Whether a vendor post may be shown on its public profile page.
	 * Only published + active vendors are public; everything else 404s.
	 */
	public static function is_public_vendor( int $vendor_id ): bool {
		if ( 'publish' !== get_post_status( $vendor_id ) ) {
			return false;
		}
		$status = get_post_meta( $vendor_id, '_nkv_vendor_status', true ) ?: 'active';
		return 'active' === $status;
	}

	/**
	 * 404 any direct front-end request for a vendor that is not publicly
	 * viewable (inactive, draft, trashed). Active vendors render normally so
	 * Elementor's single template can build the public profile page.
	 */
	public function block_single_vendor(): void {
		if ( ! is_singular( self::POST_TYPE ) ) {
			return;
		}
		if ( ! self::storefront_owns_pages() && self::is_public_vendor( (int) get_queried_object_id() ) ) {
			return;
		}
		global $wp_query;
		$wp_query->set_404();
		status_header( 404 );
		nocache_headers();
	}

	/**
	 * Public-facing meta exposed to REST so Elementor Dynamic Tags can read it.
	 * Sensitive fields (email, ICO, fee config, Stripe IDs) are intentionally NOT registered here.
	 */
	public function register_public_meta(): void {
		$public_string = [
			'_nkv_vendor_website' => __( 'Web prodejce', 'nkz-woo-stripe-vendor-split' ),
			'_nkv_vendor_bio'     => __( 'Bio / popisek (veřejný)', 'nkz-woo-stripe-vendor-split' ),
		];
		foreach ( $public_string as $key => $label ) {
			register_post_meta( self::POST_TYPE, $key, [
				'show_in_rest' => true,
				'single'       => true,
				'type'         => 'string',
				'auth_callback' => static fn() => current_user_can( 'manage_woocommerce' ),
			] );
		}
	}

	public function add_meta_box(): void {
		add_meta_box(
			'nkv_vendor_data',
			__( 'Údaje prodejce', 'nkz-woo-stripe-vendor-split' ),
			[ $this, 'render_meta_box' ],
			self::POST_TYPE,
			'normal',
			'high'
		);
	}

	public function render_meta_box( \WP_Post $post ): void {
		wp_nonce_field( 'nkv_vendor_save_' . $post->ID, 'nkv_vendor_nonce' );
		$this->render_onboarding_panel( $post->ID );
		$fields = [
			'_nkv_vendor_status'          => [ 'label' => __( 'Stav prodejce', 'nkz-woo-stripe-vendor-split' ), 'type' => 'select', 'options' => [ 'active' => __( 'aktivní', 'nkz-woo-stripe-vendor-split' ), 'inactive' => __( 'neaktivní', 'nkz-woo-stripe-vendor-split' ) ] ],
			'_nkv_stripe_country'         => [ 'label' => __( 'Země Stripe účtu', 'nkz-woo-stripe-vendor-split' ), 'type' => 'select', 'options' => \NKVSVS\Onboarding_Controller::allowed_countries(), 'default' => 'CZ', 'help' => __( 'Nastav PŘED prvním onboardingem. Země je u Stripe účtu neměnná – po vytvoření účtu ji lze změnit jen přes „Odpojit Stripe účet" a nový onboarding.', 'nkz-woo-stripe-vendor-split' ) ],
			'_nkzmp_price_currency'       => [ 'label' => __( 'Měna cen produktů', 'nkz-woo-stripe-vendor-split' ), 'type' => 'select', 'options' => [ 'auto' => __( 'automaticky (SK = €, jinak Kč)', 'nkz-woo-stripe-vendor-split' ), 'EUR' => __( 'eura – prodejce zadává ceny v €', 'nkz-woo-stripe-vendor-split' ), 'CZK' => __( 'koruny', 'nkz-woo-stripe-vendor-split' ) ], 'default' => 'auto', 'help' => __( 'V jaké měně prodejce zadává ceny produktů. Eurové ceny se na webu přepočítávají na Kč podle denního kurzu ČNB.', 'nkz-woo-stripe-vendor-split' ) ],
			'_nkv_default_fee_percent'    => [ 'label' => __( 'Provize platformy (%)', 'nkz-woo-stripe-vendor-split' ), 'type' => 'number', 'step' => '0.01' ],
			'_nkv_default_fee_fixed'      => [ 'label' => __( 'Fixní poplatek (v haléřích, volitelné)', 'nkz-woo-stripe-vendor-split' ), 'type' => 'number', 'step' => '1' ],
			'_nkv_vendor_email'           => [ 'label' => __( 'Email prodejce', 'nkz-woo-stripe-vendor-split' ), 'type' => 'email' ],
			'_nkv_vendor_ico'             => [ 'label' => __( 'IČO / DIČ', 'nkz-woo-stripe-vendor-split' ), 'type' => 'text' ],
			'_nkv_vendor_currency'        => [ 'label' => __( 'Měna (ISO, volitelné)', 'nkz-woo-stripe-vendor-split' ), 'type' => 'text', 'placeholder' => 'CZK' ],
			'_nkv_vendor_website'         => [ 'label' => __( 'Web prodejce (veřejný odkaz)', 'nkz-woo-stripe-vendor-split' ), 'type' => 'url', 'placeholder' => 'https://...' ],
			'_nkv_vendor_bio'             => [ 'label' => __( 'Bio / popisek (veřejný)', 'nkz-woo-stripe-vendor-split' ), 'type' => 'textarea' ],
			'_nkv_internal_note'          => [ 'label' => __( 'Interní poznámka', 'nkz-woo-stripe-vendor-split' ), 'type' => 'textarea' ],
		];
		echo '<table class="form-table">';
		foreach ( $fields as $key => $cfg ) {
			$value = get_post_meta( $post->ID, $key, true );
			if ( '' === $value && isset( $cfg['default'] ) ) {
				$value = $cfg['default'];
			}
			echo '<tr><th><label for="' . esc_attr( $key ) . '">' . esc_html( $cfg['label'] ) . '</label></th><td>';
			switch ( $cfg['type'] ) {
				case 'textarea':
					printf( '<textarea name="%s" id="%s" rows="3" cols="50">%s</textarea>', esc_attr( $key ), esc_attr( $key ), esc_textarea( (string) $value ) );
					break;
				case 'select':
					echo '<select name="' . esc_attr( $key ) . '" id="' . esc_attr( $key ) . '">';
					foreach ( $cfg['options'] as $ov => $ol ) {
						printf( '<option value="%s" %s>%s</option>', esc_attr( $ov ), selected( $value, $ov, false ), esc_html( $ol ) );
					}
					echo '</select>';
					break;
				default:
					printf(
						'<input type="%s" name="%s" id="%s" value="%s" placeholder="%s" %s class="regular-text" />',
						esc_attr( $cfg['type'] ),
						esc_attr( $key ),
						esc_attr( $key ),
						esc_attr( (string) $value ),
						esc_attr( $cfg['placeholder'] ?? '' ),
						isset( $cfg['step'] ) ? 'step="' . esc_attr( $cfg['step'] ) . '"' : ''
					);
			}
			if ( ! empty( $cfg['help'] ) ) {
				echo '<p class="description">' . esc_html( $cfg['help'] ) . '</p>';
			}
			echo '</td></tr>';
		}
		echo '</table>';
	}

	private function render_onboarding_panel( int $vendor_id ): void {
		$account_id = (string) get_post_meta( $vendor_id, '_nkv_stripe_account_id', true );
		$status     = (string) ( get_post_meta( $vendor_id, '_nkv_stripe_account_status', true ) ?: 'unknown' );
		$email      = (string) get_post_meta( $vendor_id, '_nkv_vendor_email', true );
		$ico        = trim( (string) get_post_meta( $vendor_id, '_nkv_vendor_ico', true ) );
		$has_ico    = '' !== $ico;

		$flash = isset( $_GET['nkv_onboarding'] ) ? sanitize_text_field( wp_unslash( $_GET['nkv_onboarding'] ) ) : '';
		$msg   = isset( $_GET['nkv_msg'] ) ? sanitize_text_field( wp_unslash( $_GET['nkv_msg'] ) ) : '';

		echo '<div class="nkv-onboarding" style="padding:14px;border:1px solid #ccd0d4;background:#fff;margin-bottom:12px;border-radius:4px;">';
		echo '<h3 style="margin-top:0;">' . esc_html__( 'Stripe Connect — onboarding prodejce', 'nkz-woo-stripe-vendor-split' ) . '</h3>';

		switch ( $flash ) {
			case 'synced':
				echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Stav byl aktualizován ze Stripe.', 'nkz-woo-stripe-vendor-split' ) . '</p></div>';
				break;
			case 'sync_failed':
				echo '<div class="notice notice-error inline"><p><strong>' . esc_html__( 'Sync ze Stripe selhal:', 'nkz-woo-stripe-vendor-split' ) . '</strong> ' . esc_html( $msg ?: 'neznámá chyba' ) . '<br>' . esc_html__( 'Pravděpodobně byl Stripe účet smazán nebo se neshodují klíče. Klikni Odpojit Stripe účet a onboarduj znovu.', 'nkz-woo-stripe-vendor-split' ) . '</p></div>';
				break;
			case 'reset':
				echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Stripe účet odpojen od prodejce. Můžeš ho onboardovat znovu.', 'nkz-woo-stripe-vendor-split' ) . '</p></div>';
				break;
			case 'email_sent':
				echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Email s onboarding odkazem byl odeslán prodejci.', 'nkz-woo-stripe-vendor-split' ) . '</p></div>';
				break;
			case 'email_failed':
				echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Email se nepodařilo odeslat. Zkontroluj konfiguraci WP e-mailu.', 'nkz-woo-stripe-vendor-split' ) . '</p></div>';
				break;
			case 'error':
				if ( '' !== $msg ) {
					echo '<div class="notice notice-error inline"><p>' . esc_html( $msg ) . '</p></div>';
				}
				break;
		}

		// Země účtu: zvolená vs. reálně vytvořená. Když prodejce (např. SK) dostal
		// omylem CZ účet, admin přepne zemi nahoře a musí Odpojit + onboardovat znovu.
		$sel_country     = \NKVSVS\Onboarding_Controller::vendor_country( $vendor_id );
		$acct_country    = strtoupper( (string) get_post_meta( $vendor_id, '_nkv_stripe_account_country', true ) );
		$country_labels  = \NKVSVS\Onboarding_Controller::allowed_countries();
		if ( '' !== $account_id && '' !== $acct_country && $acct_country !== $sel_country ) {
			printf(
				'<div class="notice notice-warning inline"><p><strong>%s</strong><br>%s</p></div>',
				esc_html__( 'Pozor: země Stripe účtu se neshoduje.', 'nkz-woo-stripe-vendor-split' ),
				esc_html( sprintf(
					/* translators: 1: created country, 2: selected country */
					__( 'Účet byl vytvořen pro %1$s, ale nahoře je vybráno %2$s. Země Stripe účtu je neměnná — klikni „Odpojit Stripe účet" a nech prodejce onboardovat znovu, aby vznikl nový účet pro správnou zemi.', 'nkz-woo-stripe-vendor-split' ),
					$country_labels[ $acct_country ] ?? $acct_country,
					$country_labels[ $sel_country ] ?? $sel_country
				) )
			);
		}

		// Status badge (only if account exists).
		if ( '' !== $account_id ) {
			$snapshot = \NKVSVS\Onboarding_Controller::snapshot( $vendor_id );
			$state    = (string) ( $snapshot['state'] ?? get_post_meta( $vendor_id, '_nkv_stripe_account_state', true ) );

			$colors = [
				\NKVSVS\Account_State::VERIFIED             => '#46b450',
				\NKVSVS\Account_State::PENDING_VERIFICATION => '#2271b1',
				\NKVSVS\Account_State::ACTION_REQUIRED      => '#ffb900',
				\NKVSVS\Account_State::PAST_DUE             => '#dc3232',
				\NKVSVS\Account_State::VERIFICATION_ERROR   => '#dc3232',
				\NKVSVS\Account_State::ACCOUNT_RESTRICTED   => '#dc3232',
			];
			$color = $colors[ $state ] ?? '#888';
			$label = $state !== '' ? \NKVSVS\Account_State::label( $state ) : __( 'Neznámý stav', 'nkz-woo-stripe-vendor-split' );

			printf(
				'<p style="margin:0 0 10px;"><strong>%s:</strong> <code>%s</code><br><strong>%s:</strong> <span style="display:inline-block;padding:2px 10px;border-radius:3px;color:#fff;background:%s;font-weight:600;">%s</span></p>',
				esc_html__( 'Stripe účet', 'nkz-woo-stripe-vendor-split' ),
				esc_html( $account_id ),
				esc_html__( 'Stav', 'nkz-woo-stripe-vendor-split' ),
				esc_attr( $color ),
				esc_html( $label )
			);

			if ( $snapshot ) {
				// Rozepsané po kategoriích – „chybí" a „ověřuje se" jsou dvě
				// úplně jiné situace a slití do jedné bylo jádro problému.
				$rows = [
					__( 'Chybí (currently_due)', 'nkz-woo-stripe-vendor-split' )      => $snapshot['currently_due'] ?? [],
					__( 'Po termínu (past_due)', 'nkz-woo-stripe-vendor-split' )      => $snapshot['past_due'] ?? [],
					__( 'Ověřuje Stripe (pending)', 'nkz-woo-stripe-vendor-split' )   => $snapshot['pending_verification'] ?? [],
					__( 'Bude potřeba (eventually)', 'nkz-woo-stripe-vendor-split' )  => $snapshot['eventually_due'] ?? [],
				];
				echo '<table class="widefat striped" style="margin:8px 0;"><tbody>';
				foreach ( $rows as $head => $items ) {
					if ( empty( $items ) ) {
						continue;
					}
					printf(
						'<tr><td style="width:190px;"><strong>%s</strong></td><td><code style="font-size:11px;">%s</code></td></tr>',
						esc_html( $head ),
						esc_html( implode( ', ', array_map( 'strval', (array) $items ) ) )
					);
				}
				if ( ! empty( $snapshot['disabled_reason'] ) ) {
					printf(
						'<tr><td><strong>%s</strong></td><td><code>%s</code></td></tr>',
						esc_html__( 'disabled_reason', 'nkz-woo-stripe-vendor-split' ),
						esc_html( (string) $snapshot['disabled_reason'] )
					);
				}
				foreach ( (array) ( $snapshot['errors'] ?? [] ) as $err ) {
					printf(
						'<tr><td><strong>%s</strong></td><td><code>%s</code> — %s</td></tr>',
						esc_html__( 'Chyba ověření', 'nkz-woo-stripe-vendor-split' ),
						esc_html( (string) ( $err['requirement'] ?? '' ) ),
						esc_html( (string) ( $err['reason'] ?? '' ) )
					);
				}
				printf(
					'<tr><td><strong>%s</strong></td><td>charges: %s &nbsp; payouts: %s &nbsp; transfers: %s</td></tr>',
					esc_html__( 'Schopnosti', 'nkz-woo-stripe-vendor-split' ),
					! empty( $snapshot['charges_enabled'] ) ? '✓' : '✗',
					! empty( $snapshot['payouts_enabled'] ) ? '✓' : '✗',
					! empty( $snapshot['transfers_active'] ) ? '✓' : '✗'
				);
				if ( ! empty( $snapshot['synced_at'] ) ) {
					printf(
						'<tr><td><strong>%s</strong></td><td>%s</td></tr>',
						esc_html__( 'Načteno ze Stripe', 'nkz-woo-stripe-vendor-split' ),
						esc_html( sprintf(
							/* translators: %s: doba */
							__( 'před %s', 'nkz-woo-stripe-vendor-split' ),
							human_time_diff( (int) $snapshot['synced_at'], time() )
						) )
					);
				}
				echo '</tbody></table>';

				if ( \NKVSVS\Account_State::needs_hosted_flow( array_merge( (array) ( $snapshot['currently_due'] ?? [] ), (array) ( $snapshot['past_due'] ?? [] ) ) ) ) {
					echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Mezi požadavky je krok, který zvládne jen Stripe (selfie / naskenování obličeje nebo nahrání dokladu). Prodejce ho musí dokončit ve Stripe onboardingu — vlastním formulářem to nenahradíme.', 'nkz-woo-stripe-vendor-split' ) . '</p></div>';
				}

				// Náhradní cesta od Stripe. Tohle je pro admina ta nejdůležitější
				// informace v celém panelu: znamená to, že opakované vyplňování
				// údajů nikdy neprojde a prodejce musí nahrát doklady.
				$alt = \NKVSVS\Account_State::alternative_labels( $snapshot );
				if ( $alt ) {
					printf(
						'<div class="notice notice-warning inline"><p><strong>%s</strong><br>%s</p></div>',
						esc_html__( 'Stripe nabízí náhradní ověření — prodejce NEMÁ vyplňovat údaje znovu.', 'nkz-woo-stripe-vendor-split' ),
						esc_html( sprintf(
							/* translators: %s: seznam dokladů */
							__( 'Ověření podle vyplněných údajů u tohoto účtu selhalo a bude selhávat i při dalších pokusech. Stripe místo nich přijme: %s. Prodejce to nahraje ve Stripe onboardingu přes svůj odkaz.', 'nkz-woo-stripe-vendor-split' ),
							implode( ', ', $alt )
						) )
					);
				}
			}

			printf(
				'<p><a class="button" href="%s" target="_blank" rel="noopener">%s</a> <span class="description">%s</span></p>',
				esc_url( \NKVSVS\Onboarding_Controller::diagnose_url( $vendor_id ) ),
				esc_html__( 'Diagnostika (JSON)', 'nkz-woo-stripe-vendor-split' ),
				esc_html__( 'Read-only výpis stavu ze Stripe, bez osobních údajů.', 'nkz-woo-stripe-vendor-split' )
			);
		} else {
			echo '<p style="color:#50575e;">' . esc_html__( 'Prodejce ještě není připojený ke Stripe. Pošli mu níže uvedený odkaz — všechny údaje vyplní sám přímo u Stripe.', 'nkz-woo-stripe-vendor-split' ) . '</p>';
		}

		// IČO je nepovinné (viz filtr `nkv/v1/onboarding/require_ico`), takže
		// onboarding panel neblokujeme – jen upozorníme. Nepodnikající prodejce
		// Stripe ověří jako fyzickou osobu přes doklad.
		if ( ! $has_ico && '' === $account_id ) {
			echo '<div class="notice notice-info inline" style="margin:0 0 12px;"><p>'
				. esc_html__( 'Prodejce nemá vyplněné IČO. Onboarding proběhne jako u fyzické osoby — Stripe si vyžádá doklad totožnosti místo IČO.', 'nkz-woo-stripe-vendor-split' )
				. '</p></div>';
		}

		// Onboarding section — only when account is missing or not yet fully enabled.
		$show_onboarding = ( '' === $account_id ) || ( 'enabled' !== $status );

		if ( $show_onboarding ) {
			$onboarding_link = \NKVSVS\Onboarding_Controller::vendor_start_url( $vendor_id );
			$input_id = 'nkv-onboarding-link-' . $vendor_id;
			echo '<div style="background:#f6f7f7;border:1px solid #dcdcde;border-radius:4px;padding:12px;margin:12px 0;">';
			echo '<p style="margin:0 0 8px;font-weight:600;">' . esc_html__( 'Onboarding odkaz pro prodejce', 'nkz-woo-stripe-vendor-split' ) . '</p>';
			echo '<div style="display:flex;gap:6px;align-items:stretch;">';
			printf(
				'<input type="text" id="%s" readonly value="%s" onclick="this.select();" style="flex:1;font-family:monospace;font-size:12px;padding:6px;" />',
				esc_attr( $input_id ),
				esc_attr( $onboarding_link )
			);
			printf(
				'<button type="button" class="button" data-nkv-copy="%s" style="white-space:nowrap;">%s</button>',
				esc_attr( $input_id ),
				esc_html__( 'Kopírovat', 'nkz-woo-stripe-vendor-split' )
			);
			echo '</div>';
			echo '<p style="margin:8px 0 0;font-size:12px;color:#50575e;">' . esc_html__( 'Odkaz je trvalý — pokud prodejce onboarding přeruší, může se přes něj kdykoliv vrátit a pokračovat.', 'nkz-woo-stripe-vendor-split' ) . '</p>';
			echo '</div>';

			static $script_printed = false;
			if ( ! $script_printed ) {
				$script_printed = true;
				?>
				<script>
				(function(){
					document.addEventListener('click', function(e){
						var btn = e.target.closest('[data-nkv-copy]');
						if (!btn) return;
						e.preventDefault();
						var input = document.getElementById(btn.getAttribute('data-nkv-copy'));
						if (!input) return;
						var done = function(){
							var orig = btn.textContent;
							btn.textContent = <?php echo wp_json_encode( __( 'Zkopírováno ✓', 'nkz-woo-stripe-vendor-split' ) ); ?>;
							btn.disabled = true;
							setTimeout(function(){ btn.textContent = orig; btn.disabled = false; }, 1500);
						};
						if (navigator.clipboard && window.isSecureContext) {
							navigator.clipboard.writeText(input.value).then(done, function(){
								input.select(); document.execCommand('copy'); done();
							});
						} else {
							input.select(); document.execCommand('copy'); done();
						}
					});
				})();
				</script>
				<?php
			}

			// Email + mailto action buttons (only while onboarding is relevant).
			$mailto_subject = rawurlencode( sprintf( __( '[%s] Dokonči svou registraci přes Stripe', 'nkz-woo-stripe-vendor-split' ), get_bloginfo( 'name' ) ) );
			$mailto_body    = rawurlencode( sprintf(
				__( "Ahoj,\n\nabys mohl/a na platformě %1\$s přijímat platby, dokonči prosím registraci u našeho platebního partnera Stripe na tomto odkazu:\n\n%2\$s\n\nOdkaz je trvalý — pokud onboarding přerušíš, můžeš se přes něj kdykoliv vrátit.\n\nDíky", 'nkz-woo-stripe-vendor-split' ),
				get_bloginfo( 'name' ),
				$onboarding_link
			) );
			$mailto = 'mailto:' . rawurlencode( $email ) . '?subject=' . $mailto_subject . '&body=' . $mailto_body;

			if ( is_email( $email ) ) {
				printf(
					'<a href="%s" class="button button-primary">%s</a> ',
					esc_url( Onboarding_Controller::email_url( $vendor_id ) ),
					esc_html__( 'Odeslat odkaz emailem', 'nkz-woo-stripe-vendor-split' )
				);
				printf(
					'<a href="%s" class="button">%s</a> ',
					esc_url( $mailto ),
					esc_html__( 'Otevřít v mém emailu', 'nkz-woo-stripe-vendor-split' )
				);
			} else {
				echo '<p style="color:#dc3232;">' . esc_html__( 'Vyplň prodejci email níže a ulož, pak budeš moct odeslat onboarding link přímo z WP.', 'nkz-woo-stripe-vendor-split' ) . '</p>';
			}

			printf(
				'<a href="%s" class="button" target="_blank" rel="noopener">%s</a> ',
				esc_url( $onboarding_link ),
				esc_html__( 'Otevřít onboarding (test)', 'nkz-woo-stripe-vendor-split' )
			);
		}

		// Always-visible actions for existing accounts.
		if ( '' !== $account_id ) {
			printf(
				'<a href="%s" class="button">%s</a> ',
				esc_url( Onboarding_Controller::sync_url( $vendor_id ) ),
				esc_html__( 'Obnovit stav ze Stripe', 'nkz-woo-stripe-vendor-split' )
			);
			printf(
				'<a href="%s" class="button" target="_blank" rel="noopener">%s</a> ',
				esc_url( Onboarding_Controller::dashboard_url( $vendor_id ) ),
				esc_html__( 'Stripe Dashboard prodejce', 'nkz-woo-stripe-vendor-split' )
			);
			$confirm = esc_attr__( 'Opravdu odpojit tento Stripe účet od prodejce? Stripe účet samotný se nesmaže — bude pouze odpojen od tohoto prodejce ve WP a budeš ho moct znovu onboardovat.', 'nkz-woo-stripe-vendor-split' );
			printf(
				'<a href="%s" class="button button-link-delete" onclick="return confirm(\'%s\');">%s</a>',
				esc_url( Onboarding_Controller::reset_url( $vendor_id ) ),
				esc_attr( $confirm ),
				esc_html__( 'Odpojit Stripe účet', 'nkz-woo-stripe-vendor-split' )
			);
		}

		echo '</div>';
	}

	public function save( int $post_id, \WP_Post $post ): void {
		if ( ! isset( $_POST['nkv_vendor_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nkv_vendor_nonce'] ) ), 'nkv_vendor_save_' . $post_id ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		$map = [
			'_nkv_vendor_status'         => 'enum:active,inactive',
			'_nkv_stripe_country'        => 'enum:' . implode( ',', array_keys( \NKVSVS\Onboarding_Controller::allowed_countries() ) ),
			'_nkzmp_price_currency'      => 'enum:auto,EUR,CZK',
			'_nkv_default_fee_percent'   => 'float',
			'_nkv_default_fee_fixed'     => 'int',
			'_nkv_vendor_email'          => 'email',
			'_nkv_vendor_ico'            => 'text',
			'_nkv_vendor_currency'       => 'currency',
			'_nkv_vendor_website'        => 'url',
			'_nkv_vendor_bio'            => 'textarea',
			'_nkv_internal_note'         => 'textarea',
		];

		foreach ( $map as $key => $type ) {
			$raw = $_POST[ $key ] ?? '';
			$val = self::sanitize( $type, $raw );
			update_post_meta( $post_id, $key, $val );

			// Zrcadlení do nového `_nkzmp_*` klíče (core MetaKeys). Repository čte
			// přednostně z nových klíčů, takže bez tohoto mirroru by edit v admin
			// meta boxu (legacy klíče) zůstal v core readeru neviditelný, pokud
			// nový klíč už nějakou hodnotu má (typicky po registraci přes nový
			// formulář, který píše do `_nkzmp_*` přímo).
			if ( class_exists( \NKZMP\Vendor\MetaKeys::class ) ) {
				$new_key = \NKZMP\Vendor\MetaKeys::legacy_map()[ $key ] ?? null;
				if ( $new_key ) {
					update_post_meta( $post_id, $new_key, $val );
				}
			}
		}
	}

	private static function sanitize( string $type, $raw ) {
		if ( str_starts_with( $type, 'enum:' ) ) {
			$allowed = explode( ',', substr( $type, 5 ) );
			$raw     = sanitize_text_field( (string) wp_unslash( $raw ) );
			return in_array( $raw, $allowed, true ) ? $raw : $allowed[0];
		}
		switch ( $type ) {
			case 'text':     return sanitize_text_field( (string) wp_unslash( $raw ) );
			case 'textarea': return sanitize_textarea_field( (string) wp_unslash( $raw ) );
			case 'email':    return sanitize_email( (string) wp_unslash( $raw ) );
			case 'url':      return esc_url_raw( (string) wp_unslash( $raw ) );
			case 'float':    return (float) $raw;
			case 'int':      return (int) $raw;
			case 'currency': return strtoupper( preg_replace( '/[^A-Za-z]/', '', (string) $raw ) );
		}
		return sanitize_text_field( (string) wp_unslash( $raw ) );
	}

	/**
	 * List active vendors for dropdowns.
	 *
	 * @return array<int,string>
	 */
	public static function dropdown_options(): array {
		$posts = get_posts(
			[
				'post_type'      => self::POST_TYPE,
				'posts_per_page' => 500,
				'orderby'        => 'title',
				'order'          => 'ASC',
				'post_status'    => 'publish',
			]
		);
		$out = [ 0 => __( '— No vendor —', 'nkz-woo-stripe-vendor-split' ) ];
		foreach ( $posts as $p ) {
			$status = get_post_meta( $p->ID, '_nkv_vendor_status', true ) ?: 'active';
			$label  = $p->post_title . ( 'active' === $status ? '' : ' (' . $status . ')' );
			$out[ $p->ID ] = $label;
		}
		return $out;
	}
}
