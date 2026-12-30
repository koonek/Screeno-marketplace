<?php
/**
 * LabelService – orchestrace zásilek Packety pro objednávku.
 *
 * Objednávka se zbožím od více prodejců = jedna zásilka na prodejce.
 * Hodnota a váha se počítají jen z položek daného prodejce. Výsledek
 * (packetId + barcode) se ukládá na objednávku idempotentně.
 *
 * Odesílatel: Packeta `createPacket` neumí libovolnou adresu odesílatele –
 * odesílatel se v Packetě určuje hodnotou `eshop` (label nakonfigurovaný
 * v účtu). Per-vendor odesílatele tedy řeší vendorův `eshop` label
 * (meta `_nkzmp_packeta_sender_label`), fallback je globální z nastavení.
 *
 * @package NKZMP\Packeta
 */

namespace NKZMP\Packeta;

defined( 'ABSPATH' ) || exit;

final class LabelService {

	private static ?LabelService $instance = null;

	public function init(): void {
		// E-mail „zásilka je na cestě" posíláme až při SKUTEČNÉM podání.
		// Dřív odcházel hned po vytvoření štítku — zákazník čekal balík,
		// který se ještě ani nehnul od prodejce.
		add_action( 'nkzmp/v1/packeta/packet_dispatched', [ $this, 'notify_customer_shipped' ], 10, 3 );
	}

	public static function instance(): LabelService {
		return self::$instance ??= new self();
	}

	/** Distinct vendor ID, které mají v objednávce fyzickou položku. */
	public function order_vendor_ids( \WC_Order $order ): array {
		$ids = [];
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$vid = $this->item_vendor_id( $item );
			if ( $vid > 0 ) {
				$ids[ $vid ] = true;
			}
		}
		return array_keys( $ids );
	}

	/** Už vytvořená zásilka pro daného prodejce, nebo null. */
	public function get_packet( \WC_Order $order, int $vendor_id ): ?array {
		$all = $order->get_meta( NKZMP_PACKETA_PACKETS_META );
		if ( is_array( $all ) && isset( $all[ $vendor_id ] ) && is_array( $all[ $vendor_id ] ) ) {
			return $all[ $vendor_id ];
		}
		return null;
	}

	/**
	 * Založí (nebo vrátí existující) zásilku pro prodejce v objednávce.
	 *
	 * @return array|\WP_Error ['id','barcode','created'] nebo chyba.
	 */
	public function create_for_vendor( \WC_Order $order, int $vendor_id ) {
		if ( ! Settings::api_configured() ) {
			return new \WP_Error( 'nkzmp_packeta_no_api', __( 'Není vyplněné Packeta API heslo (NKZ Marketplace → Zásilkovna).', 'nkz-mp-packeta' ) );
		}

		// Idempotence – už existuje.
		$existing = $this->get_packet( $order, $vendor_id );
		if ( $existing !== null && ! empty( $existing['id'] ) ) {
			return $existing;
		}

		$point_id = (string) $order->get_meta( NKZMP_PACKETA_POINT_ID_META );
		if ( $point_id === '' ) {
			return new \WP_Error( 'nkzmp_packeta_no_point', __( 'Objednávka nemá vybrané výdejní místo Zásilkovny.', 'nkz-mp-packeta' ) );
		}

		[ $value, $weight ] = $this->value_and_weight( $order, $vendor_id );
		if ( $value <= 0 ) {
			return new \WP_Error( 'nkzmp_packeta_no_items', __( 'Tento prodejce nemá v objednávce žádné položky.', 'nkz-mp-packeta' ) );
		}

		$is_cod = $order->get_payment_method() === 'cod';

		$attrs = [
			'number'    => $order->get_order_number() . '-' . $vendor_id,
			'name'      => $order->get_billing_first_name(),
			'surname'   => $order->get_billing_last_name(),
			'email'     => $order->get_billing_email(),
			'phone'     => $order->get_billing_phone(),
			'addressId' => $point_id,
			'cod'       => $is_cod ? $value : 0,
			'value'     => $value,
			'weight'    => $weight,
			'currency'  => $order->get_currency(),
			'eshop'     => $this->sender_label( $vendor_id ),
		];

		$client = new ApiClient( Settings::api_password() );
		$result = $client->create_packet( $attrs );
		if ( is_wp_error( $result ) ) {
			Health::record_error( $result->get_error_message() );
			return $result;
		}
		Health::clear_error();

		$record = [
			'id'      => $result['id'],
			'barcode' => $result['barcode'],
			'created' => time(),
			// Vytištěný štítek ještě není podaný balík.
			'state'   => ApiClient::STATE_PENDING,
		];

		$all                 = $order->get_meta( NKZMP_PACKETA_PACKETS_META );
		$all                 = is_array( $all ) ? $all : [];
		$all[ $vendor_id ]   = $record;
		$order->update_meta_data( NKZMP_PACKETA_PACKETS_META, $all );

		$vendor_name = get_the_title( $vendor_id ) ?: ( '#' . $vendor_id );
		$order->add_order_note(
			sprintf(
				/* translators: 1: vendor name, 2: barcode */
				__( 'Zásilkovna: prodejce „%1$s" vytvořil štítek (kód %2$s). Zásilka zatím nebyla podána.', 'nkz-mp-packeta' ),
				$vendor_name,
				$record['barcode']
			)
		);
		$order->save();

		/**
		 * Vytvořen packet/štítek. POZOR: neznamená to podanou zásilku —
		 * na to je `nkzmp/v1/packeta/packet_dispatched` ze StatusSync.
		 *
		 * @param \WC_Order $order
		 * @param int       $vendor_id
		 * @param array     $record  packet záznam (id, barcode, created…)
		 */
		do_action( 'nkzmp/v1/packeta/packet_created', $order, $vendor_id, $record );

		// Side-effecty. Guardované, aby případná chyba neshodila vytvoření
		// zásilky. E-mail zákazníkovi tu ZÁMĚRNĚ není — odchází až při
		// skutečném podání (viz init()).
		try {
			$this->maybe_complete_order( $order );
		} catch ( \Throwable $e ) {
			// ticho
		}

		return $record;
	}

	/** Veřejná tracking URL Zásilkovny pro daný kód (filterovatelná). */
	public static function tracking_url( string $barcode ): string {
		$default = 'https://tracking.packeta.com/cs_CZ/?id=' . rawurlencode( $barcode );
		return (string) apply_filters( 'nkzmp/v1/packeta/tracking_url', $default, $barcode );
	}

	/**
	 * Pošle zákazníkovi e-mail „zásilka od prodejce je na cestě" + tracking.
	 * Šablona je editovatelná v Nastavení → E-maily (email_shipment_*).
	 *
	 * Visí na `packet_dispatched`, ne na vytvoření štítku.
	 *
	 * @param \WC_Order $order
	 * @param int       $vendor_id
	 * @param array     $record
	 */
	public function notify_customer_shipped( $order, $vendor_id, $record ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$vendor_id = (int) $vendor_id;
		$record    = is_array( $record ) ? $record : [];

		// Pojistka proti dvojímu odeslání – dispatched i delivered můžou
		// dorazit v jednom běhu synchronizace.
		$sent = $order->get_meta( '_nkzmp_packeta_shipped_mail' );
		$sent = is_array( $sent ) ? $sent : [];
		if ( ! empty( $sent[ $vendor_id ] ) ) {
			return;
		}
		$sent[ $vendor_id ] = time();
		$order->update_meta_data( '_nkzmp_packeta_shipped_mail', $sent );
		$order->save();

		if ( ! apply_filters( 'nkzmp/v1/packeta/notify_customer', true, $order, $vendor_id ) ) {
			return;
		}
		$to = $order->get_billing_email();
		if ( ! is_email( $to ) ) {
			return;
		}
		$barcode  = (string) ( $record['barcode'] ?? '' );
		$vars = [
			'name'         => $order->get_billing_first_name() ?: __( 'zákazníku', 'nkz-mp-packeta' ),
			'vendor_name'  => get_the_title( $vendor_id ) ?: ( '#' . $vendor_id ),
			'order_number' => (string) $order->get_order_number(),
			'tracking_code' => $barcode,
			'tracking_url' => self::tracking_url( $barcode ),
			'pickup_point' => (string) $order->get_meta( NKZMP_PACKETA_POINT_NAME_META ),
			'site_name'    => (string) get_bloginfo( 'name' ),
		];

		$subject = $body = '';
		if ( class_exists( \NKZMP\Admin\EmailSettings::class ) ) {
			$subject = \NKZMP\Admin\EmailSettings::interpolate( \NKZMP\Admin\EmailSettings::raw( 'email_shipment_subject' ), $vars );
			$body    = \NKZMP\Admin\EmailSettings::interpolate( \NKZMP\Admin\EmailSettings::raw( 'email_shipment_body' ), $vars );
		}
		if ( $subject === '' ) {
			$subject = sprintf( __( 'Tvoje zásilka od %s je na cestě', 'nkz-mp-packeta' ), $vars['vendor_name'] );
		}
		if ( $body === '' ) {
			$body = sprintf( "Ahoj %s,\n\nzásilka od %s (objednávka #%s) je na cestě k výdejnímu místu.\n\nSledování: %s\n\n%s",
				$vars['name'], $vars['vendor_name'], $vars['order_number'], $vars['tracking_url'], $vars['site_name'] );
		}

		if ( class_exists( \NKZMP\Registration\EmailService::class ) ) {
			\NKZMP\Registration\EmailService::send_raw( $to, $subject, $body );
		} else {
			$force = static function ( $m ) { $m->CharSet = 'UTF-8'; $m->Encoding = 'base64'; };
			add_action( 'phpmailer_init', $force );
			wp_mail( $to, $subject, $body, [ 'Content-Type: text/plain; charset=UTF-8' ] );
			remove_action( 'phpmailer_init', $force );
		}
	}

	/**
	 * Automatické dokončení objednávky po vytvoření štítků.
	 *
	 * VÝCHOZÍ STAV: VYPNUTO. Vytvoření štítku znamená jen to, že si prodejce
	 * vytiskl etiketu – balík ještě fyzicky nikam nešel. Označit objednávku
	 * jako „dokončenou" v tu chvíli je nepravdivé a hlavně nebezpečné: když má
	 * platforma nastavené uvolnění výplaty na stav „dokončeno", vyplatila by
	 * prodejce dřív, než zásilku vůbec podal.
	 *
	 * Objednávku dokončí admin, až bude zásilka reálně doručená.
	 * Zapnutí (nedoporučeno): add_filter( 'nkzmp/v1/packeta/auto_complete', '__return_true' );
	 */
	private function maybe_complete_order( \WC_Order $order ): void {
		if ( ! apply_filters( 'nkzmp/v1/packeta/auto_complete', false, $order ) ) {
			return;
		}
		if ( $order->has_status( [ 'completed', 'refunded', 'cancelled' ] ) ) {
			return;
		}
		$vendor_ids = $this->order_vendor_ids( $order );
		if ( empty( $vendor_ids ) ) {
			return;
		}
		$all = $order->get_meta( NKZMP_PACKETA_PACKETS_META );
		$all = is_array( $all ) ? $all : [];
		foreach ( $vendor_ids as $vid ) {
			if ( empty( $all[ $vid ]['id'] ) ) {
				return; // někdo ještě nepodal
			}
		}
		$order->update_status( 'completed', __( 'Zásilkovna: všichni prodejci podali zásilku → objednávka dokončena.', 'nkz-mp-packeta' ) );
	}

	/**
	 * Zruší zásilku prodejce v Packetě a odstraní ji z objednávky.
	 *
	 * @return true|\WP_Error
	 */
	public function cancel_for_vendor( \WC_Order $order, int $vendor_id ) {
		if ( ! Settings::api_configured() ) {
			return new \WP_Error( 'nkzmp_packeta_no_api', __( 'Není vyplněné Packeta API heslo.', 'nkz-mp-packeta' ) );
		}
		$packet = $this->get_packet( $order, $vendor_id );
		if ( $packet === null || empty( $packet['id'] ) ) {
			return new \WP_Error( 'nkzmp_packeta_no_packet', __( 'Pro tohoto prodejce není založená žádná zásilka.', 'nkz-mp-packeta' ) );
		}

		$client = new ApiClient( Settings::api_password() );
		$res    = $client->cancel_packet( (string) $packet['id'] );
		if ( is_wp_error( $res ) ) {
			Health::record_error( $res->get_error_message() );
			return $res;
		}
		Health::clear_error();

		$all = $order->get_meta( NKZMP_PACKETA_PACKETS_META );
		if ( is_array( $all ) ) {
			unset( $all[ $vendor_id ] );
			$order->update_meta_data( NKZMP_PACKETA_PACKETS_META, $all );
		}
		$order->add_order_note(
			sprintf(
				/* translators: 1: vendor id, 2: barcode */
				__( 'Packeta: zrušena zásilka prodejce #%1$d (%2$s).', 'nkz-mp-packeta' ),
				$vendor_id,
				(string) ( $packet['barcode'] ?? '' )
			)
		);
		$order->save();
		return true;
	}

	/** Hodnota (zaokrouhleno) a váha (kg) pro položky prodejce. */
	private function value_and_weight( \WC_Order $order, int $vendor_id ): array {
		$value  = 0.0;
		$weight = 0.0;
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			if ( $this->item_vendor_id( $item ) !== $vendor_id ) {
				continue;
			}
			$value += (float) $item->get_total() + (float) $item->get_total_tax();
			$qty    = (float) $item->get_quantity();
			$product = $item->get_product();
			if ( $product instanceof \WC_Product && $product->get_weight() !== '' ) {
				$weight += (float) $product->get_weight() * $qty;
			}
		}
		if ( $weight <= 0 ) {
			$weight = Settings::default_weight();
		}
		return [ round( $value, 2 ), round( $weight, 3 ) ];
	}

	private function item_vendor_id( \WC_Order_Item_Product $item ): int {
		$pid = $item->get_product_id();
		$vid = (int) get_post_meta( $pid, '_nkzmp_vendor_id', true );
		if ( $vid <= 0 ) {
			$vid = (int) get_post_meta( $pid, '_nkv_vendor_id', true );
		}
		return $vid;
	}

	/** Per-vendor eshop label, fallback globální z nastavení. */
	private function sender_label( int $vendor_id ): string {
		$label = (string) get_post_meta( $vendor_id, NKZMP_PACKETA_VENDOR_SENDER_LABEL_META, true );
		return $label !== '' ? $label : Settings::sender_label();
	}
}
