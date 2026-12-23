<?php
/**
 * Plugin Name: NKZ Marketplace AOZ
 * Description: Kompletní marketplace pro Art of život – prodejci, Stripe Connect s escrow, Zásilkovna, členství, vouchery, samofakturace, odstoupení od smlouvy.
 * Version: 1.10.10
 * Author: NKZ
 * Requires at least: 6.2
 * Requires PHP: 8.1
 * WC requires at least: 8.0
 * Text Domain: nkz-marketplace-aoz
 *
 * Tento plugin je tenký wrapper kolem samostatných modulů v `modules/`.
 * Každý modul si registruje vlastní hooky standardně přes plugins_loaded.
 * Bundle's activation hook se postará o instalaci všech modulů najednou.
 *
 * @package NKZMP\AOZ
 */

defined( 'ABSPATH' ) || exit;

// Modul je nainstalovaný dvakrát (samostatný plugin i uvnitř balíku) – už
// běží jiná kopie. Druhou nespouštět: dvojí háčky by zdvojily i akce
// (převody, e-maily) a konstanty hlásí varování.
if ( defined( 'NKZMP_AOZ_BUNDLE_VERSION' ) ) {
	add_action(
		'admin_notices',
		static function (): void {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			printf(
				'<div class="notice notice-warning"><p><strong>%s</strong> je nainstalovaný dvakrát – druhá kopie se nenačítá: <code>%s</code>. Deaktivuj a smaž ji v Pluginech (stačí jedna kopie, např. v balíku NKZ Marketplace).</p></div>',
				esc_html( 'NKZ Marketplace AOZ' ),
				esc_html( wp_normalize_path( __FILE__ ) )
			);
		}
	);
	return;
}

define( 'NKZMP_AOZ_BUNDLE_VERSION', '1.10.10' );
define( 'NKZMP_AOZ_BUNDLE_DIR', plugin_dir_path( __FILE__ ) );
define( 'NKZMP_AOZ_BUNDLE_FILE', __FILE__ );

/*
 * Load modules in dependency order:
 *  1. core (nkz-marketplace)            – DB schémata, doménové třídy
 *  2. Stripe adapter                    – PSP integrace + reconciliation driver
 *  3. storefront                        – vendor pages, Elementor tags
 */
$nkzmp_aoz_modules = [
	'modules/nkz-marketplace/nkz-marketplace.php',
	'modules/nkz-woo-stripe-vendor-split/nkz-woo-stripe-vendor-split.php',
	'modules/nkz-mp-storefront/nkz-mp-storefront.php',
	'modules/nkz-mp-vendor-registration/nkz-mp-vendor-registration.php',
	'modules/nkz-mp-vendor-dashboard/nkz-mp-vendor-dashboard.php',
	'modules/nkz-mp-shipping/nkz-mp-shipping.php',
	'modules/nkz-mp-vendor-billing/nkz-mp-vendor-billing.php',
	'modules/nkz-mp-packeta/nkz-mp-packeta.php',
	'modules/nkz-mp-platform-fee/nkz-mp-platform-fee.php',
	'modules/nkz-mp-antibot/nkz-mp-antibot.php',
	'modules/nkz-mp-invoices/nkz-mp-invoices.php',
];

foreach ( $nkzmp_aoz_modules as $relative ) {
	$path = NKZMP_AOZ_BUNDLE_DIR . $relative;
	if ( is_readable( $path ) ) {
		require_once $path;
	}
}

/*
 * Single activation hook — provede aktivaci všech modulů. WP nevolá
 * register_activation_hook v sub-plugin souborech (ty jsou jen include),
 * takže to musíme udělat ručně. Vše idempotentní – schema versioning
 * v core zajistí že opakovaná aktivace neudělá nic.
 */
/*
 * Pročistit cache po KAŽDÉ změně verze (aktualizace pluginu).
 *
 * Aktivační hook se při aktualizaci nespouští, takže samotný purge při
 * aktivaci nestačil – LiteSpeed dál servíroval staré slepené CSS a změny
 * vzhledu se „neprojevily". Porovnáme uloženou verzi s aktuální; když se
 * liší, pročistíme a verzi si zapamatujeme. Běží jednou po updatu.
 */
add_action(
	'init',
	static function (): void {
		$stored = (string) get_option( 'nkzmp_aoz_installed_version', '' );
		if ( $stored === NKZMP_AOZ_BUNDLE_VERSION ) {
			return;
		}
		update_option( 'nkzmp_aoz_installed_version', NKZMP_AOZ_BUNDLE_VERSION, false );
		if ( class_exists( \NKZMP\Dashboard\CacheFlush::class ) ) {
			\NKZMP\Dashboard\CacheFlush::purge();
		}
	},
	5
);

/*
 * Verze v adrese našich skriptů a stylů. Web parametr ?ver= odstraňuje
 * (optimalizace) a Cloudflare / prohlížeč drží soubory rok – po aktualizaci
 * tak zákazník mohl mít starý skript filtrů k nové stránce (stránkování
 * v kategorii pak ukázalo celý obchod). Vlastní parametr ?nkzv= odstraňovač
 * nezná, takže každá verze balíku má nové adresy a stáhne se znovu.
 */
$nkzmp_aoz_bust = static function ( $src ) {
	if ( is_string( $src ) && $src !== '' && str_contains( $src, '/nkz-marketplace-aoz/' ) && ! str_contains( $src, 'nkzv=' ) ) {
		$src = add_query_arg( 'nkzv', NKZMP_AOZ_BUNDLE_VERSION, $src );
	}
	return $src;
};
add_filter( 'script_loader_src', $nkzmp_aoz_bust, PHP_INT_MAX );
add_filter( 'style_loader_src', $nkzmp_aoz_bust, PHP_INT_MAX );

register_activation_hook(
	__FILE__,
	static function (): void {
		if ( class_exists( \NKZMP\Vendor\Registry::class ) ) {
			\NKZMP\Vendor\Registry::install_role();
		}
		if ( class_exists( \NKZMP\Ledger\Schema::class ) ) {
			\NKZMP\Ledger\Schema::install();
		}
		if ( class_exists( \NKZMP\Payout\Schema::class ) ) {
			\NKZMP\Payout\Schema::install();
		}
		if ( class_exists( \NKZMP\Audit\Schema::class ) ) {
			\NKZMP\Audit\Schema::install();
		}
		if ( ! get_option( 'nkzmp_reconcile_baseline_ts' ) ) {
			update_option( 'nkzmp_reconcile_baseline_ts', time(), false );
		}
		if ( class_exists( \NKZMP\Storefront\Rewrite::class ) ) {
			\NKZMP\Storefront\Rewrite::register_rules();
		}
		// Pročistit cache po aktivaci/aktualizaci – LiteSpeed (a spol.) jinak
		// servíruje staré CSS/JS a změny vzhledu se „neprojeví".
		if ( class_exists( \NKZMP\Dashboard\CacheFlush::class ) ) {
			\NKZMP\Dashboard\CacheFlush::purge();
		}
		if ( class_exists( \NKZMP\Dashboard\Endpoints::class ) ) {
			\NKZMP\Dashboard\Endpoints::register_rewrites();
		}
		if ( class_exists( \NKZMP\Billing\AccountSection::class ) ) {
			\NKZMP\Billing\AccountSection::instance()->add_endpoint();
		}
		flush_rewrite_rules();
	}
);

register_deactivation_hook(
	__FILE__,
	static function (): void {
		if ( class_exists( \NKZMP\Reconciliation\Cron::class ) ) {
			\NKZMP\Reconciliation\Cron::unschedule();
		}
		if ( class_exists( \NKZMP\Billing\GraceCron::class ) ) {
			\NKZMP\Billing\GraceCron::unschedule();
		}
		if ( class_exists( \NKVSVS\Failed_Transfers::class ) ) {
			\NKVSVS\Failed_Transfers::unschedule();
		}
		if ( class_exists( \NKZMP\Packeta\Settings::class ) ) {
			\NKZMP\Packeta\Settings::unschedule();
		}
		if ( class_exists( \NKZMP\Packeta\StatusSync::class ) ) {
			\NKZMP\Packeta\StatusSync::unschedule();
		}
		if ( class_exists( \NKZMP\Storefront\AbandonedCart::class ) ) {
			\NKZMP\Storefront\AbandonedCart::unschedule();
		}
		if ( class_exists( \NKZMP\Invoices\CommissionInvoices::class ) ) {
			\NKZMP\Invoices\CommissionInvoices::unschedule();
		}
		flush_rewrite_rules();
	}
);
