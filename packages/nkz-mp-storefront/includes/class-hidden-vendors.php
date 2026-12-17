<?php
/**
 * HiddenVendors – produkty prodejců, kteří v obchodě nejsou (zrušený nebo
 * pozastavený profil, profil v koši, nezaplacené členství), se nevypisují.
 *
 * Dřív zůstávaly ve výpisech jako „Dočasně nedostupné" a profil značky
 * vracel 404 – zákazník narazil na produkt, který nešel koupit ani
 * rozkliknout jeho značku.
 *
 * Skryté = prodejce, jehož profil neexistuje / není zveřejněný, nebo
 * ShopFilters::vendor_visible() vrací false (stav ≠ aktivní, filtr
 * členství). Produkty takových prodejců se vyřadí z front-endových
 * dotazů na produkty (obchod, kategorie, hledání, AJAX filtry, shortcody,
 * Elementor, dárky, „Vše od značky", související produkty).
 *
 * Detail produktu zůstává dostupný (odkazy z e-mailů a objednávek) –
 * jen ho nejde koupit (Enforcement). Účet prodejce a administrace se
 * nemění. Seznam ID se cachuje a maže při změně produktu nebo prodejce.
 *
 * @package NKZMP\Storefront
 */

namespace NKZMP\Storefront;

defined( 'ABSPATH' ) || exit;

final class HiddenVendors {

	private const CACHE = 'nkzmp_hidden_vendor_products';

	private static ?HiddenVendors $instance = null;

	public static function instance(): HiddenVendors {
		return self::$instance ??= new self();
	}

	public function init(): void {
		add_action( 'pre_get_posts', [ $this, 'filter_query' ], 50 );
		add_filter( 'woocommerce_related_products', [ $this, 'filter_ids' ], 20 );
		add_filter( 'woocommerce_product_get_upsell_ids', [ $this, 'filter_ids' ], 20 );
		add_filter( 'woocommerce_product_get_cross_sell_ids', [ $this, 'filter_ids' ], 20 );

		foreach ( [ 'save_post_product', 'save_post_nkv_vendor', 'save_post_nkzmp_vendor', 'trashed_post', 'untrashed_post', 'deleted_post' ] as $h ) {
			add_action( $h, [ self::class, 'forget' ] );
		}
		add_action( 'transition_post_status', [ $this, 'on_transition' ], 10, 3 );
		add_action( 'updated_post_meta', [ $this, 'on_meta' ], 10, 3 );
		add_action( 'added_post_meta', [ $this, 'on_meta' ], 10, 3 );
		add_action( 'deleted_post_meta', [ $this, 'on_meta' ], 10, 3 );
	}

	public static function forget(): void {
		delete_transient( self::CACHE );
	}

	/** @param \WP_Post $post */
	public function on_transition( $new, $old, $post ): void {
		if ( $new !== $old && $post instanceof \WP_Post && in_array( $post->post_type, [ 'product', 'nkv_vendor', 'nkzmp_vendor' ], true ) ) {
			self::forget();
		}
	}

	public function on_meta( $meta_id, $object_id, $meta_key ): void {
		if ( in_array( $meta_key, [ '_nkzmp_vendor_id', '_nkv_vendor_id', '_nkzmp_vendor_status', '_nkv_vendor_status', '_nkzmp_billing_status' ], true ) ) {
			self::forget();
		}
	}

	/** Je prodejce v obchodě skrytý? */
	public static function is_hidden( int $vendor_id ): bool {
		if ( $vendor_id <= 0 ) {
			return false; // produkty platformy (bez prodejce)
		}
		$post = get_post( $vendor_id );
		if ( ! $post || $post->post_status !== 'publish' ) {
			return true;
		}
		return ! ShopFilters::vendor_visible( $vendor_id );
	}

	/**
	 * ID publikovaných produktů skrytých prodejců.
	 *
	 * @return int[]
	 */
	public static function product_ids(): array {
		$cached = get_transient( self::CACHE );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		global $wpdb;
		$rows = (array) $wpdb->get_results(
			"SELECT pm.post_id AS pid, pm.meta_key AS k, pm.meta_value AS vid
			 FROM {$wpdb->postmeta} pm
			 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
			 WHERE pm.meta_key IN ('_nkzmp_vendor_id','_nkv_vendor_id')
			   AND pm.meta_value != '' AND pm.meta_value != '0'
			   AND p.post_type = 'product' AND p.post_status = 'publish'"
		);
		// Stejná priorita jako karta: _nkzmp_vendor_id, pak _nkv_vendor_id.
		$vendor_of = [];
		foreach ( $rows as $r ) {
			$pid = (int) $r->pid;
			if ( $r->k === '_nkzmp_vendor_id' || ! isset( $vendor_of[ $pid ] ) ) {
				$vendor_of[ $pid ] = (int) $r->vid;
			}
		}
		$hidden = [];
		$memo   = [];
		foreach ( $vendor_of as $pid => $vid ) {
			$memo[ $vid ] ??= self::is_hidden( $vid );
			if ( $memo[ $vid ] ) {
				$hidden[] = (int) $pid;
			}
		}
		set_transient( self::CACHE, $hidden, HOUR_IN_SECONDS );
		return $hidden;
	}

	/** Výpisy produktů na webu – bez produktů skrytých prodejců. */
	public function filter_query( \WP_Query $q ): void {
		if ( ( is_admin() && ! wp_doing_ajax() ) || ( defined( 'DOING_CRON' ) && DOING_CRON ) || $q->get( 'nkzmp_include_hidden' ) ) {
			return;
		}
		$types = (array) $q->get( 'post_type' );
		$is_product_list = in_array( 'product', $types, true )
			|| ( $q->is_main_query() && ( $q->is_tax( [ 'product_cat', 'product_tag' ] ) || $q->is_post_type_archive( 'product' ) ) );
		if ( ! $is_product_list ) {
			return;
		}
		// Detail produktu necháme (odkazy z objednávek), stejně tak účet
		// prodejce – tam si prodejce spravuje vlastní produkty.
		if ( $q->get( 'p' ) || $q->get( 'name' ) || $q->get( 'product' ) || ( function_exists( 'is_account_page' ) && is_account_page() ) ) {
			return;
		}
		$hidden = self::product_ids();
		if ( ! $hidden ) {
			return;
		}
		$q->set( 'post__not_in', array_values( array_unique( array_merge( array_map( 'intval', (array) $q->get( 'post__not_in' ) ), $hidden ) ) ) );
	}

	/**
	 * @param array $ids
	 * @return array
	 */
	public function filter_ids( $ids ): array {
		$hidden = self::product_ids();
		return $hidden ? array_values( array_diff( array_map( 'intval', (array) $ids ), $hidden ) ) : (array) $ids;
	}
}
