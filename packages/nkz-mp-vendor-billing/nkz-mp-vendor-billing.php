<?php
/**
 * Plugin Name: NKZ Marketplace – Vendor Billing
 * Description: Měsíční nebo roční předplatné prodejců přes Stripe Billing (CZK, konfigurovatelná částka). Neplatící prodejce → suspended (produkty nedostupné). Závisí na core + Stripe adapteru.
 * Version: 0.11.0
 * Author: NKZ
 * Requires at least: 6.2
 * Requires PHP: 8.1
 * WC requires at least: 8.0
 * Text Domain: nkz-mp-vendor-billing
 *
 * @package NKZMP\Billing
 */

defined( 'ABSPATH' ) || exit;

// Modul je nainstalovaný dvakrát (samostatný plugin i uvnitř balíku) – už
// běží jiná kopie. Druhou nespouštět: dvojí háčky by zdvojily i akce
// (převody, e-maily) a konstanty hlásí varování.
if ( defined( 'NKZMP_BILLING_VERSION' ) ) {
	add_action(
		'admin_notices',
		static function (): void {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			printf(
				'<div class="notice notice-warning"><p><strong>%s</strong> je nainstalovaný dvakrát – druhá kopie se nenačítá: <code>%s</code>. Deaktivuj a smaž ji v Pluginech (stačí jedna kopie, např. v balíku NKZ Marketplace).</p></div>',
				esc_html( 'NKZ Marketplace – Vendor Billing' ),
				esc_html( wp_normalize_path( __FILE__ ) )
			);
		}
	);
	return;
}

define( 'NKZMP_BILLING_VERSION', '0.11.0' );
define( 'NKZMP_BILLING_FILE', __FILE__ );
define( 'NKZMP_BILLING_DIR', plugin_dir_path( __FILE__ ) );
define( 'NKZMP_BILLING_URL', plugin_dir_url( __FILE__ ) );

// Meta klíče.
define( 'NKZMP_BILLING_CUSTOMER_META', '_nkzmp_billing_customer_id' );
define( 'NKZMP_BILLING_SUBSCRIPTION_META', '_nkzmp_billing_subscription_id' );
define( 'NKZMP_BILLING_STATUS_META', '_nkzmp_billing_status' ); // active|past_due|canceled|none
define( 'NKZMP_BILLING_AMOUNT_OVERRIDE_META', '_nkzmp_billing_amount_override' );

spl_autoload_register(
	static function ( string $class ): void {
		if ( ! str_starts_with( $class, 'NKZMP\\Billing\\' ) ) {
			return;
		}
		$relative = substr( $class, strlen( 'NKZMP\\Billing\\' ) );
		$parts    = explode( '\\', $relative );
		$file     = array_pop( $parts );
		$file     = 'class-' . strtolower( preg_replace( '/(?<!^)[A-Z]/', '-$0', $file ) ) . '.php';
		$path     = NKZMP_BILLING_DIR . 'includes/' . ( $parts ? strtolower( implode( '/', $parts ) ) . '/' : '' ) . $file;
		if ( is_readable( $path ) ) {
			require_once $path;
		}
	}
);

add_action(
	'plugins_loaded',
	static function (): void {
		if ( ! class_exists( 'WooCommerce' ) || ! class_exists( \NKZMP\Vendor\Repository::class ) ) {
			return;
		}
		\NKZMP\Billing\Plugin::instance()->init();
	},
	35
);
