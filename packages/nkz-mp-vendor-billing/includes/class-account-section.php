<?php
/**
 * AccountSection – billing sekce v My Account (/muj-ucet/vendor-billing).
 *
 * Vlastní endpoint registrovaný nezávisle na vendor-dashboard modulu.
 *
 * @package NKZMP\Billing
 */

namespace NKZMP\Billing;

defined( 'ABSPATH' ) || exit;

final class AccountSection {

	public const SLUG = 'vendor-billing';

	private static ?AccountSection $instance = null;

	public static function instance(): AccountSection {
		return self::$instance ??= new self();
	}

	public function init(): void {
		add_action( 'init', [ $this, 'add_endpoint' ] );
		add_filter( 'woocommerce_get_query_vars', [ $this, 'query_var' ] );
		add_filter( 'woocommerce_account_menu_items', [ $this, 'menu_item' ], 6 );
		add_action( 'woocommerce_account_' . self::SLUG . '_endpoint', [ $this, 'render' ] );
		add_filter( 'woocommerce_endpoint_' . self::SLUG . '_title', fn() => __( 'Předplatné', 'nkz-mp-vendor-billing' ) );
	}

	public function add_endpoint(): void {
		add_rewrite_endpoint( self::SLUG, EP_PAGES );
	}

	public function query_var( array $vars ): array {
		$vars[ self::SLUG ] = self::SLUG;
		return $vars;
	}

	public function menu_item( array $items ): array {
		if ( ! Settings::is_enabled() ) {
			return $items;
		}
		if ( ! class_exists( \NKZMP\Dashboard\VendorContext::class ) || ! \NKZMP\Dashboard\VendorContext::user_is_vendor() ) {
			return $items;
		}
		$label = __( 'Předplatné', 'nkz-mp-vendor-billing' );

		// Vlož do vendor skupiny – hned za Profil (poslední vendor položka).
		$new = [];
		foreach ( $items as $k => $v ) {
			$new[ $k ] = $v;
			if ( $k === 'vendor-profile' ) {
				$new[ self::SLUG ] = $label;
			}
		}
		// Fallback: před logout, jinak na konec.
		if ( ! isset( $new[ self::SLUG ] ) ) {
			$new = [];
			foreach ( $items as $k => $v ) {
				if ( $k === 'customer-logout' ) {
					$new[ self::SLUG ] = $label;
				}
				$new[ $k ] = $v;
			}
			if ( ! isset( $new[ self::SLUG ] ) ) {
				$new[ self::SLUG ] = $label;
			}
		}
		return $new;
	}

	public function render(): void {
		if ( ! class_exists( \NKZMP\Dashboard\VendorContext::class ) || ! \NKZMP\Dashboard\VendorContext::user_is_vendor() ) {
			echo '<p>' . esc_html__( 'Tato sekce je pro prodejce.', 'nkz-mp-vendor-billing' ) . '</p>';
			return;
		}
		$vendor_id = \NKZMP\Dashboard\VendorContext::current_vendor_id();

		$flash = isset( $_GET['nkzmp_billing'] ) ? sanitize_text_field( wp_unslash( $_GET['nkzmp_billing'] ) ) : '';
		$err   = isset( $_GET['nkzmp_billing_err'] ) ? sanitize_text_field( wp_unslash( $_GET['nkzmp_billing_err'] ) ) : '';

		// Po návratu z Checkoutu ověř session přímo u Stripe (fallback když
		// webhook ještě nedorazil / není nastavený).
		if ( $flash === 'success' && ! empty( $_GET['session_id'] ) ) {
			$this->sync_from_session( $vendor_id, sanitize_text_field( wp_unslash( $_GET['session_id'] ) ) );
		}

		// Self-heal: prodejce zaplatil, ale stav není „active" (webhook nedorazil
		// A prodejce se nevrátil se session_id). Ověříme reálný stav u Stripe.
		self::reconcile_status( $vendor_id );

		$status    = (string) get_post_meta( $vendor_id, NKZMP_BILLING_STATUS_META, true ) ?: 'none';
		$amount    = Settings::amount_for_vendor( $vendor_id );
		$year      = Settings::year_amount_for_vendor( $vendor_id );
		$currency  = (string) Settings::get()['currency'];
		$exempt    = Settings::is_exempt( $vendor_id );
		$has_sub   = ! $exempt && in_array( $status, [ 'active', 'past_due' ], true );
		$interval  = $has_sub ? Checkout::interval( $vendor_id ) : '';

		if ( $exempt ) {
			$meta = __( 'Členství máš zdarma.', 'nkz-mp-vendor-billing' );
		} elseif ( $interval === 'year' ) {
			/* translators: 1: částka, 2: měna */
			$meta = sprintf( __( 'Roční členství prodejce: %1$s %2$s / rok.', 'nkz-mp-vendor-billing' ), self::money( $year ), $currency );
		} elseif ( $year > 0 && ! $has_sub ) {
			/* translators: 1: měsíční částka, 2: roční částka, 3: měna */
			$meta = sprintf( __( 'Členství prodejce: %1$s %3$s / měsíc, nebo %2$s %3$s / rok.', 'nkz-mp-vendor-billing' ), self::money( $amount ), self::money( $year ), $currency );
		} else {
			/* translators: 1: částka, 2: měna */
			$meta = sprintf( __( 'Členství prodejce: %1$s %2$s / měsíc.', 'nkz-mp-vendor-billing' ), self::money( $amount ), $currency );
		}

		echo '<div class="nkzmp-vd nkzmp-billing-account">';
		echo '<header class="nkzmp-vd-section-head"><h1>' . esc_html__( 'Předplatné', 'nkz-mp-vendor-billing' ) . '</h1>';
		echo '<p class="nkzmp-vd-meta">' . esc_html( $meta ) . '</p></header>';

		// Členství zdarma – žádné platby, žádný Stripe.
		if ( $exempt ) {
			echo '<div class="nkzmp-vd-stats"><div class="nkzmp-vd-stat">';
			echo '<div class="nkzmp-vd-stat-label">' . esc_html__( 'Stav předplatného', 'nkz-mp-vendor-billing' ) . '</div>';
			echo '<div class="nkzmp-vd-stat-value" style="font-size:24px;">' . esc_html__( 'Zdarma', 'nkz-mp-vendor-billing' ) . '</div>';
			echo '</div></div>';
			echo '<p class="nkzmp-vd-note" style="margin-top:20px;">'
				. esc_html__( 'Pro tvůj účet je členství zdarma – nic neplatíš a nic nemusíš nastavovat. Prodávat můžeš hned, jakmile máš dokončené ověření pro příjem plateb.', 'nkz-mp-vendor-billing' )
				. '</p>';
			echo '</div>';
			return;
		}

		if ( $flash === 'year' ) {
			echo '<div class="nkzmp-vd-flash nkzmp-vd-flash--success"><div class="icon">✓</div><div><strong>' . esc_html__( 'Hotovo, máš roční členství. Děkujeme!', 'nkz-mp-vendor-billing' ) . '</strong></div></div>';
		} elseif ( $flash === 'success' ) {
			echo '<div class="nkzmp-vd-flash nkzmp-vd-flash--success"><div class="icon">✓</div><div><strong>' . esc_html__( 'Předplatné aktivní. Děkujeme!', 'nkz-mp-vendor-billing' ) . '</strong></div></div>';
		} elseif ( $err ) {
			echo '<div class="nkzmp-vd-form-error"><strong>' . esc_html__( 'Chyba.', 'nkz-mp-vendor-billing' ) . '</strong> ' . esc_html( $err ) . '</div>';
		}

		// Status karta.
		$labels = [
			'active'   => [ __( 'Aktivní', 'nkz-mp-vendor-billing' ), 'success' ],
			'past_due' => [ __( 'Po splatnosti', 'nkz-mp-vendor-billing' ), 'error' ],
			'canceled' => [ __( 'Zrušeno', 'nkz-mp-vendor-billing' ), 'muted' ],
			'none'     => [ __( 'Neaktivní', 'nkz-mp-vendor-billing' ), 'neutral' ],
		];
		[ $label, $tone ] = $labels[ $status ] ?? $labels['none'];

		echo '<div class="nkzmp-vd-stats"><div class="nkzmp-vd-stat">';
		echo '<div class="nkzmp-vd-stat-label">' . esc_html__( 'Stav předplatného', 'nkz-mp-vendor-billing' ) . '</div>';
		echo '<div class="nkzmp-vd-stat-value" style="font-size:24px;">' . esc_html( $label ) . '</div>';
		echo '</div></div>';

		echo '<div style="margin-top:24px;display:flex;flex-wrap:wrap;gap:16px;align-items:center;">';
		if ( in_array( $status, [ 'none', 'canceled' ], true ) ) {
			if ( $year > 0 ) {
				self::plans( $amount, $year, $currency );
			} else {
				echo '<a class="nkzmp-vd-cta-new" href="' . esc_url( Checkout::start_url( 'month' ) ) . '" style="background:#0060FF;color:#fff;padding:14px 28px;text-decoration:none;font-weight:500;">' . esc_html__( 'Aktivovat předplatné', 'nkz-mp-vendor-billing' ) . '</a>';
			}
		} else {
			$url = wp_nonce_url( admin_url( 'admin-post.php?action=' . Checkout::ACTION_PORTAL ), Checkout::ACTION_PORTAL );
			echo '<a class="nkzmp-vd-cta-new" href="' . esc_url( $url ) . '" style="background:#000;color:#fff;padding:14px 28px;text-decoration:none;font-weight:500;">' . esc_html__( 'Spravovat předplatné', 'nkz-mp-vendor-billing' ) . '</a>';
		}
		echo '</div>';

		// Aktivní měsíční → nabídka přejít na roční.
		if ( $status === 'active' && $interval === 'month' && $year > 0 ) {
			self::upgrade_box( $amount, $year, $currency );
		}

		if ( $status === 'past_due' ) {
			echo '<p style="margin-top:16px;color:#b00020;">' . esc_html__( 'Poslední platba neprošla. Aktualizuj platební metodu, jinak ti dočasně skryjeme produkty.', 'nkz-mp-vendor-billing' ) . '</p>';
		}

		/**
		 * Další obsah sekce Předplatné (např. faktury za členství).
		 *
		 * @param int $vendor_id
		 */
		do_action( 'nkzmp/v1/billing/account_after', $vendor_id );

		echo '</div>';
	}

	private static function money( int $n ): string {
		return number_format( $n, 0, ',', "\u{00A0}" );
	}

	/** Kolik měsíců zdarma dává roční cena (zaokrouhleno dolů). */
	public static function free_months( int $month, int $year ): int {
		return $month > 0 ? max( 0, 12 - (int) ceil( $year / $month ) ) : 0;
	}

	/** Výběr plánu před první aktivací. */
	private static function plans( int $amount, int $year, string $currency ): void {
		$free = self::free_months( $amount, $year );
		echo '<style>
.nkzmp-plans{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px;width:100%;max-width:640px}
.nkzmp-plan{border:1px solid rgba(17,17,17,.14);border-radius:12px;padding:22px 20px;display:flex;flex-direction:column;gap:10px;background:#fff;color:#111}
.nkzmp-plan--year{border:2px solid #0060FF}
.nkzmp-plan__name{font-size:13px;letter-spacing:.06em;text-transform:uppercase;opacity:.7}
.nkzmp-plan__price{font-size:26px;font-weight:700;line-height:1.1}
.nkzmp-plan__price small{font-size:14px;font-weight:400;opacity:.7}
.nkzmp-plan__note{font-size:13px;line-height:1.45;opacity:.75;margin:0}
.nkzmp-plan__badge{align-self:flex-start;background:#0060FF;color:#fff;border-radius:999px;padding:3px 10px;font-size:12px;font-weight:600}
.nkzmp-plan a{margin-top:auto;text-align:center;padding:12px 18px;text-decoration:none;font-weight:500;background:#000;color:#fff}
.nkzmp-plan--year a{background:#0060FF}
@media(max-width:560px){.nkzmp-plans{grid-template-columns:1fr}}
</style>';
		echo '<div class="nkzmp-plans">';
		echo '<div class="nkzmp-plan"><span class="nkzmp-plan__name">' . esc_html__( 'Měsíčně', 'nkz-mp-vendor-billing' ) . '</span>';
		echo '<div class="nkzmp-plan__price">' . esc_html( self::money( $amount ) . ' ' . $currency ) . ' <small>' . esc_html__( '/ měsíc', 'nkz-mp-vendor-billing' ) . '</small></div>';
		echo '<p class="nkzmp-plan__note">' . esc_html__( 'Platíš každý měsíc, zrušit můžeš kdykoli.', 'nkz-mp-vendor-billing' ) . '</p>';
		echo '<a href="' . esc_url( Checkout::start_url( 'month' ) ) . '">' . esc_html__( 'Aktivovat měsíčně', 'nkz-mp-vendor-billing' ) . '</a></div>';

		echo '<div class="nkzmp-plan nkzmp-plan--year">';
		if ( $free > 0 ) {
			/* translators: %d: počet měsíců */
			echo '<span class="nkzmp-plan__badge">' . esc_html( sprintf( _n( '%d měsíc zdarma', '%d měsíce zdarma', $free, 'nkz-mp-vendor-billing' ), $free ) ) . '</span>';
		}
		echo '<span class="nkzmp-plan__name">' . esc_html__( 'Ročně', 'nkz-mp-vendor-billing' ) . '</span>';
		echo '<div class="nkzmp-plan__price">' . esc_html( self::money( $year ) . ' ' . $currency ) . ' <small>' . esc_html__( '/ rok', 'nkz-mp-vendor-billing' ) . '</small></div>';
		/* translators: 1: měsíční ekvivalent, 2: měna */
		echo '<p class="nkzmp-plan__note">' . esc_html( sprintf( __( 'Vychází na %1$s %2$s měsíčně. Platíš jednou za rok.', 'nkz-mp-vendor-billing' ), self::money( (int) round( $year / 12 ) ), $currency ) ) . '</p>';
		echo '<a href="' . esc_url( Checkout::start_url( 'year' ) ) . '">' . esc_html__( 'Aktivovat ročně', 'nkz-mp-vendor-billing' ) . '</a></div>';
		echo '</div>';
	}

	/** Aktivní měsíční předplatné – nabídka přejít na roční. */
	private static function upgrade_box( int $amount, int $year, string $currency ): void {
		$free   = self::free_months( $amount, $year );
		$action = admin_url( 'admin-post.php' );
		/* translators: 1: roční částka, 2: měna */
		$confirm = sprintf( __( 'Přejít na roční členství za %1$s %2$s? Nevyčerpanou část tohoto měsíce ti odečteme a zbytek strhneme z uložené karty hned.', 'nkz-mp-vendor-billing' ), self::money( $year ), $currency );

		echo '<div style="margin-top:28px;padding:22px 24px;border:2px solid #0060FF;border-radius:12px;max-width:640px;">';
		echo '<h3 style="margin:0 0 8px;font-size:18px;">' . esc_html__( 'Přejdi na roční členství', 'nkz-mp-vendor-billing' ) . '</h3>';
		echo '<p style="margin:0 0 6px;font-size:15px;line-height:1.5;">';
		if ( $free > 0 ) {
			/* translators: 1: roční částka, 2: měna, 3: počet měsíců */
			echo esc_html( sprintf( _n( '%1$s %2$s na rok místo 12 měsíčních plateb – %3$d měsíc máš zdarma.', '%1$s %2$s na rok místo 12 měsíčních plateb – %3$d měsíce máš zdarma.', $free, 'nkz-mp-vendor-billing' ), self::money( $year ), $currency, $free ) );
		} else {
			/* translators: 1: roční částka, 2: měna */
			echo esc_html( sprintf( __( '%1$s %2$s na rok, platíš jednou ročně.', 'nkz-mp-vendor-billing' ), self::money( $year ), $currency ) );
		}
		echo '</p>';
		echo '<p style="margin:0 0 16px;font-size:13px;line-height:1.5;opacity:.75;">' . esc_html__( 'Roční období začne dnes. Za zbytek aktuálního měsíce, který už máš zaplacený, ti to odečteme z ceny. Platí se kartou, kterou už máš uloženou.', 'nkz-mp-vendor-billing' ) . '</p>';
		echo '<form method="post" action="' . esc_url( $action ) . '" onsubmit="return confirm(' . esc_attr( wp_json_encode( $confirm ) ) . ');">';
		echo '<input type="hidden" name="action" value="' . esc_attr( Checkout::ACTION_YEAR ) . '">';
		wp_nonce_field( Checkout::ACTION_YEAR );
		echo '<button type="submit" style="background:#0060FF;color:#fff;border:0;padding:12px 24px;font-weight:500;cursor:pointer;">' . esc_html__( 'Přejít na roční', 'nkz-mp-vendor-billing' ) . '</button>';
		echo '</form></div>';
	}

	/**
	 * Self-heal billing stavu ze Stripe. Když meta stav není „active", ale máme
	 * subscription (nebo aspoň customer z checkoutu), zeptáme se Stripe na
	 * skutečný stav subscription a meta srovnáme. Řeší „zaplatil, ale ukazuje
	 * neaktivní" (chybějící webhook + nevrácení se z Checkoutu). Throttlováno.
	 */
	public static function reconcile_status( int $vendor_id ): void {
		if ( $vendor_id <= 0 || ! class_exists( StripeApi::class ) ) {
			return;
		}
		$current = (string) get_post_meta( $vendor_id, NKZMP_BILLING_STATUS_META, true );
		if ( $current === 'active' ) {
			return; // není co léčit
		}

		$sub_id  = (string) get_post_meta( $vendor_id, NKZMP_BILLING_SUBSCRIPTION_META, true );
		$cust_id = (string) get_post_meta( $vendor_id, NKZMP_BILLING_CUSTOMER_META, true );
		if ( $sub_id === '' && $cust_id === '' ) {
			return; // nikdy nezačal checkout → opravdu neaktivní
		}

		// Throttle: max 1× / 2 min na prodejce (Stripe API šetříme).
		$tkey = 'nkzmp_bill_reconcile_' . $vendor_id;
		if ( get_transient( $tkey ) ) {
			return;
		}
		set_transient( $tkey, 1, 2 * MINUTE_IN_SECONDS );

		$api = new StripeApi();
		if ( ! $api->is_ready() ) {
			return;
		}

		$sub = $sub_id !== '' ? $api->get_subscription( $sub_id ) : null;
		if ( ( ! $sub || ! empty( $sub['error'] ) ) && $cust_id !== '' ) {
			$sub = $api->get_latest_customer_subscription( $cust_id );
		}
		if ( ! is_array( $sub ) || empty( $sub['status'] ) ) {
			return;
		}

		$mapped = match ( (string) $sub['status'] ) {
			'active', 'trialing'                => 'active',
			'past_due', 'unpaid'                => 'past_due',
			'canceled', 'incomplete_expired'    => 'canceled',
			default                             => '', // incomplete → nech být
		};
		if ( $mapped === '' || $mapped === $current ) {
			return;
		}

		update_post_meta( $vendor_id, NKZMP_BILLING_STATUS_META, $mapped );
		if ( ! empty( $sub['id'] ) ) {
			update_post_meta( $vendor_id, NKZMP_BILLING_SUBSCRIPTION_META, (string) $sub['id'] );
		}

		if ( $mapped === 'active' ) {
			delete_post_meta( $vendor_id, '_nkzmp_billing_failed_at' );
			if ( class_exists( \NKZMP\Vendor\Repository::class ) ) {
				$vstatus = ( new \NKZMP\Vendor\Repository() )->status( $vendor_id );
				if ( $vstatus === \NKZMP\Vendor\Status::SUSPENDED ) {
					try {
						( new \NKZMP\Vendor\StatusService() )->transition( $vendor_id, \NKZMP\Vendor\Status::ACTIVE, [ 'source' => 'billing_reconcile' ] );
					} catch ( \Throwable $e ) {
						update_post_meta( $vendor_id, '_nkzmp_vendor_status', 'active' );
					}
				}
			}
		}

		if ( class_exists( \NKZMP\Audit\Recorder::class ) ) {
			( new \NKZMP\Audit\Recorder() )->record(
				action:      'billing.reconciled_from_stripe',
				entity_type: 'vendor',
				entity_id:   $vendor_id,
				summary:     sprintf( 'Billing status self-heal: %s → %s (Stripe: %s)', $current ?: 'none', $mapped, (string) $sub['status'] ),
				actor_label: 'billing_reconcile',
			);
		}
	}

	/**
	 * Ověří Checkout session přímo u Stripe a nastaví stav. Funguje i bez
	 * webhooku (důležité na stagingu kde webhook nemusí být nastavený).
	 */
	private function sync_from_session( int $vendor_id, string $session_id ): void {
		if ( $vendor_id <= 0 || $session_id === '' || ! class_exists( StripeApi::class ) ) {
			return;
		}
		$api = new StripeApi();
		if ( ! $api->is_ready() ) {
			return;
		}
		$session = $api->get_checkout_session( $session_id );
		if ( ! $session ) {
			return;
		}
		// payment_status 'paid' nebo subscription přítomná → aktivní.
		$paid         = ( $session['payment_status'] ?? '' ) === 'paid';
		$subscription = (string) ( $session['subscription'] ?? '' );
		if ( ! $paid && $subscription === '' ) {
			return;
		}

		if ( $subscription !== '' ) {
			update_post_meta( $vendor_id, NKZMP_BILLING_SUBSCRIPTION_META, $subscription );
		}
		if ( ! empty( $session['customer'] ) ) {
			update_post_meta( $vendor_id, NKZMP_BILLING_CUSTOMER_META, (string) $session['customer'] );
		}
		update_post_meta( $vendor_id, NKZMP_BILLING_STATUS_META, 'active' );
		delete_post_meta( $vendor_id, '_nkzmp_billing_failed_at' );

		// Reaktivovat vendora pokud byl suspended kvůli platbě.
		$status = ( new \NKZMP\Vendor\Repository() )->status( $vendor_id );
		if ( $status === \NKZMP\Vendor\Status::SUSPENDED ) {
			try {
				( new \NKZMP\Vendor\StatusService() )->transition( $vendor_id, \NKZMP\Vendor\Status::ACTIVE, [ 'source' => 'billing_checkout_return' ] );
			} catch ( \Throwable $e ) {
				update_post_meta( $vendor_id, '_nkzmp_vendor_status', 'active' );
			}
		}

		if ( class_exists( \NKZMP\Audit\Recorder::class ) ) {
			( new \NKZMP\Audit\Recorder() )->record(
				action:      'billing.activated_on_return',
				entity_type: 'vendor',
				entity_id:   $vendor_id,
				summary:     'Subscription confirmed on checkout return',
				actor_label: 'billing_return',
			);
		}
	}
}
