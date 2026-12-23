<?php
/**
 * Storefront settings – uloženo v `nkzmp_storefront_settings` option.
 *
 * @package NKZMP\Storefront
 */

namespace NKZMP\Storefront;

defined( 'ABSPATH' ) || exit;

final class Settings {

	public const OPTION = 'nkzmp_storefront_settings';

	private static ?Settings $instance = null;

	public static function instance(): Settings {
		return self::$instance ??= new self();
	}

	public function init(): void {
		add_action( 'admin_init', [ $this, 'register' ] );
		// Záložka „Obchod" v NKZ Marketplace → Nastavení. Vlastní podstránka
		// se dřív registrovala až v admin_init (po admin_menu), takže se
		// v menu nikdy neukázala.
		add_filter( 'nkzmp/v1/admin/settings/tabs', [ $this, 'register_tab' ] );
		add_action( 'admin_menu', [ $this, 'register_page' ], 99 );
	}

	public function register_tab( array $tabs ): array {
		$tabs[] = [
			'id'       => 'storefront',
			'label'    => __( 'Obchod', 'nkz-mp-storefront' ),
			'priority' => 15,
			'render'   => [ $this, 'render_panel' ],
		];
		return $tabs;
	}

	/** Skrytá podstránka – jen kvůli starým odkazům (admin.php?page=nkz-mp-storefront). */
	public function register_page(): void {
		add_submenu_page( 'options.php', __( 'Storefront', 'nkz-mp-storefront' ), __( 'Storefront', 'nkz-mp-storefront' ), 'manage_woocommerce', 'nkz-mp-storefront', [ $this, 'render_page' ] );
	}

	public function render_panel(): void {
		echo '<form method="post" action="options.php">';
		settings_fields( 'nkzmp_storefront' );
		do_settings_sections( 'nkzmp_storefront' );
		submit_button();
		echo '</form>';
	}

	public static function get(): array {
		$defaults = [
			'enable_archive'      => 'yes',
			'enable_single'       => 'yes',
			'enable_product_link' => 'yes',
			'archive_slug'        => 'vendors',
			'single_slug'         => 'vendor',
			'per_page'            => 24,
			// Filtry obchodu na počítači: nahoře (řada tlačítek) / vlevo (sloupec).
			'filters_layout'      => 'top',
			// Připomínka opuštěného košíku e-mailem (jednou).
			'abandoned_cart'      => 'yes',
			'abandoned_delay'     => 2,
			// Štítek „Novinka" – kolik dní od přidání produktu (0 = vypnuto).
			'new_days'            => 14,
			// Kategorie s originály (štítek „Originál" místo „Poslední kus").
			// null = výchozí „Umění a design".
			'original_cats'       => null,
			// Zobrazení a oblíbené: počítají se vždy, ukazují se (prodejcům
			// i veřejně „V oblíbených u N lidí") až po zapnutí.
			'product_stats'       => 'no',
			// Počet srdíček (kolik lidí má produkt v oblíbených) u srdíčka
			// na kartě i na detailu – jako Cay Collective. Výchozí zapnuto.
			'fav_counts'          => 'yes',
			// Přepínač Kč / € (zobrazení podle kurzu ČNB, platí se v Kč).
			'eur_switch'          => 'yes',
			// Ruční kurz Kč za 1 € (prázdné = denní kurz ČNB).
			'eur_rate'            => '',
			// Pole „Uplatnit kód" (kupóny WooCommerce) v košíku. Dárkové
			// poukazy mají vlastní pole a na tomhle nezávisí.
			'wc_coupons'          => 'no',
			// Výchozí řazení obchodu: mix (střídání značek) | date (novinky).
			'default_sort'        => 'mix',
			// Nový vzhled produktu, košíku, pokladny a obchodu (12/2026).
			'redesign'            => 'yes',
		];
		$saved = get_option( self::OPTION, [] );
		return array_merge( $defaults, is_array( $saved ) ? $saved : [] );
	}

	public function register(): void {
		register_setting( 'nkzmp_storefront', self::OPTION );
		add_settings_section( 'nkzmp_storefront_main', __( 'Storefront', 'nkz-mp-storefront' ), '__return_false', 'nkzmp_storefront' );

		$fields = [
			'enable_archive'      => __( 'Archive /vendors zapnut', 'nkz-mp-storefront' ),
			'enable_single'       => __( 'Single vendor /vendor/<slug>', 'nkz-mp-storefront' ),
			'enable_product_link' => __( 'Odkaz „Prodejce" na produktu', 'nkz-mp-storefront' ),
			'archive_slug'        => __( 'Archive base slug', 'nkz-mp-storefront' ),
			'single_slug'         => __( 'Single base slug', 'nkz-mp-storefront' ),
			'per_page'            => __( 'Produkty na vendor page', 'nkz-mp-storefront' ),
			'filters_layout'      => __( 'Filtry obchodu na počítači', 'nkz-mp-storefront' ),
			'abandoned_cart'      => __( 'Připomínka opuštěného košíku', 'nkz-mp-storefront' ),
			'abandoned_delay'     => __( 'Poslat připomínku po (hodinách)', 'nkz-mp-storefront' ),
			'new_days'            => __( 'Štítek „Novinka" (dní)', 'nkz-mp-storefront' ),
			'original_cats'       => __( 'Kategorie s originály', 'nkz-mp-storefront' ),
			'product_stats'       => __( 'Ukazovat zobrazení a oblíbené (prodejcům + veřejně od 5)', 'nkz-mp-storefront' ),
			'fav_counts'          => __( 'Počet srdíček u produktů (veřejně)', 'nkz-mp-storefront' ),
			'eur_switch'          => __( 'Přepínač měny Kč / €', 'nkz-mp-storefront' ),
			'eur_rate'            => __( 'Kurz eura', 'nkz-mp-storefront' ),
			'wc_coupons'          => __( 'Pole „Uplatnit kód" (slevové kupóny)', 'nkz-mp-storefront' ),
			'default_sort'        => __( 'Výchozí řazení obchodu', 'nkz-mp-storefront' ),
			'redesign'            => __( 'Nový vzhled obchodu', 'nkz-mp-storefront' ),
		];
		foreach ( $fields as $key => $label ) {
			add_settings_field(
				$key,
				$label,
				[ $this, 'render_field' ],
				'nkzmp_storefront',
				'nkzmp_storefront_main',
				[ 'key' => $key ]
			);
		}

	}

	public function render_page(): void {
		echo '<div class="wrap"><h1>' . esc_html__( 'NKZ Marketplace Storefront', 'nkz-mp-storefront' ) . '</h1>';
		echo '<p>' . esc_html__( 'Po změně slugů spusť Settings → Permalinks → Save (nebo deaktivuj/aktivuj plugin) aby se rewrite rules obnovily.', 'nkz-mp-storefront' ) . '</p>';
		echo '<form method="post" action="options.php">';
		settings_fields( 'nkzmp_storefront' );
		do_settings_sections( 'nkzmp_storefront' );
		submit_button();
		echo '</form></div>';
	}

	public function render_field( array $args ): void {
		$key   = (string) $args['key'];
		$value = self::get()[ $key ];
		$name  = self::OPTION . '[' . $key . ']';

		if ( 'filters_layout' === $key ) {
			echo '<select name="' . esc_attr( $name ) . '">';
			echo '<option value="top"' . selected( $value, 'top', false ) . '>' . esc_html__( 'Nahoře – řada tlačítek s nabídkou (jako Vinted/Zalando)', 'nkz-mp-storefront' ) . '</option>';
			echo '<option value="side"' . selected( $value, 'side', false ) . '>' . esc_html__( 'Vlevo – sloupec vedle produktů', 'nkz-mp-storefront' ) . '</option>';
			echo '</select><p class="description">' . esc_html__( 'Na mobilu jsou filtry vždy pod tlačítkem „Kategorie, značky, cena“.', 'nkz-mp-storefront' ) . '</p>';
			return;
		}
		if ( 'new_days' === $key ) {
			echo '<input type="number" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '" min="0" max="365" />';
			echo '<p class="description">' . esc_html__( 'Kolik dní od přidání produktu svítí na kartě „Novinka". 0 = štítek vypnout.', 'nkz-mp-storefront' ) . '</p>';
			return;
		}
		if ( 'original_cats' === $key ) {
			$sel = is_array( $value ) ? array_map( 'intval', $value ) : ( class_exists( ShopEnhance::class ) ? ShopEnhance::original_cat_ids() : [] );
			$terms = get_terms( [ 'taxonomy' => 'product_cat', 'hide_empty' => false, 'parent' => 0 ] );
			echo '<input type="hidden" name="' . esc_attr( $name ) . '[]" value="0" />';
			if ( ! is_wp_error( $terms ) ) {
				foreach ( (array) $terms as $t ) {
					printf(
						'<label style="display:inline-block;margin:0 16px 6px 0;"><input type="checkbox" name="%s[]" value="%d"%s /> %s</label>',
						esc_attr( $name ),
						(int) $t->term_id,
						in_array( (int) $t->term_id, $sel, true ) ? ' checked' : '',
						esc_html( $t->name )
					);
				}
			}
			echo '<p class="description">' . esc_html__( 'Produkty v těchto kategoriích (i v jejich podkategoriích) dostanou štítek „Originál" místo „Poslední kus" – obraz je vždy jediný kus.', 'nkz-mp-storefront' ) . '</p>';
			return;
		}
		if ( 'abandoned_delay' === $key ) {
			echo '<input type="number" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '" min="1" max="72" /> ';
			echo '<p class="description">' . esc_html__( 'Za kolik hodin od poslední změny košíku poslat zákazníkovi jednu připomínku. Posílá se jen jednou a jen na e-mail, který zákazník sám zadal v pokladně (nebo je přihlášený).', 'nkz-mp-storefront' ) . '</p>';
			return;
		}
		if ( 'eur_rate' === $key ) {
			echo '<input type="text" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '" placeholder="' . esc_attr__( 'kurz ČNB', 'nkz-mp-storefront' ) . '" style="width:120px" /> Kč = 1 €';
			if ( class_exists( Currency::class ) ) {
				$date = Currency::rate_date();
				/* translators: 1: kurz, 2: datum */
				echo '<p class="description">' . esc_html( sprintf( __( 'Nech prázdné pro denní kurz ČNB (teď %1$s Kč%2$s). Podle kurzu se ukazují ceny v eurech a přepočítávají ceny slovenských značek zadané v eurech.', 'nkz-mp-storefront' ), number_format( Currency::rate(), 3, ',', ' ' ), $date !== '' ? ', ' . $date : '' ) ) . '</p>';
			}
			return;
		}
		if ( 'eur_switch' === $key ) {
			echo '<select name="' . esc_attr( $name ) . '"><option value="yes"' . selected( $value, 'yes', false ) . '>' . esc_html__( 'Ano', 'nkz-mp-storefront' ) . '</option><option value="no"' . selected( $value, 'no', false ) . '>' . esc_html__( 'Ne', 'nkz-mp-storefront' ) . '</option></select>';
			echo '<p class="description">' . wp_kses_post( __( 'Přepínač vložíš do hlavičky webu shortcodem <code>[nkzmp_currency]</code>. Zákazník se slovensky nastaveným prohlížečem vidí eura automaticky. Platí se vždy v Kč – v košíku a pokladně to zákazník uvidí.', 'nkz-mp-storefront' ) ) . '</p>';
			return;
		}
		if ( 'redesign' === $key ) {
			echo '<select name="' . esc_attr( $name ) . '"><option value="yes"' . selected( $value, 'yes', false ) . '>' . esc_html__( 'Ano', 'nkz-mp-storefront' ) . '</option><option value="no"' . selected( $value, 'no', false ) . '>' . esc_html__( 'Ne – původní vzhled', 'nkz-mp-storefront' ) . '</option></select>';
			echo '<p class="description">' . esc_html__( 'Platí pro detail produktu, košík, pokladnu a výpis obchodu. Po změně promaž mezipaměť (Cloudflare).', 'nkz-mp-storefront' ) . '</p>';
			return;
		}
		if ( 'default_sort' === $key ) {
			echo '<select name="' . esc_attr( $name ) . '"><option value="mix"' . selected( $value, 'mix', false ) . '>' . esc_html__( 'Mix značek – střídají se značky, každý den jiné pořadí', 'nkz-mp-storefront' ) . '</option><option value="date"' . selected( $value, 'date', false ) . '>' . esc_html__( 'Novinky – nejnovější nahoře', 'nkz-mp-storefront' ) . '</option></select>';
			echo '<p class="description">' . esc_html__( 'Zákazník si řazení může změnit v nabídce nad produkty. Hledání řadí vždy podle shody.', 'nkz-mp-storefront' ) . '</p>';
			return;
		}
		if ( 'wc_coupons' === $key ) {
			echo '<select name="' . esc_attr( $name ) . '"><option value="no"' . selected( $value, 'no', false ) . '>' . esc_html__( 'Ne – jen pole pro dárkový poukaz', 'nkz-mp-storefront' ) . '</option><option value="yes"' . selected( $value, 'yes', false ) . '>' . esc_html__( 'Ano – i slevové kupóny WooCommerce', 'nkz-mp-storefront' ) . '</option></select>';
			echo '<p class="description">' . esc_html__( 'Dárkové poukazy fungují vždy (vlastní pole „Máte dárkový poukaz?"). Slevové kupóny z WooCommerce → Marketing → Kupóny jdou uplatnit jen při volbě Ano.', 'nkz-mp-storefront' ) . '</p>';
			return;
		}
		if ( in_array( $key, [ 'enable_archive', 'enable_single', 'enable_product_link', 'abandoned_cart', 'product_stats', 'fav_counts' ], true ) ) {
			echo '<select name="' . esc_attr( $name ) . '">';
			echo '<option value="yes"' . selected( $value, 'yes', false ) . '>' . esc_html__( 'Ano', 'nkz-mp-storefront' ) . '</option>';
			echo '<option value="no"' . selected( $value, 'no', false ) . '>' . esc_html__( 'Ne', 'nkz-mp-storefront' ) . '</option>';
			echo '</select>';
		} elseif ( 'per_page' === $key ) {
			echo '<input type="number" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '" min="1" max="100" />';
		} else {
			echo '<input type="text" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '" />';
		}
	}
}
