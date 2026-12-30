<?php
/**
 * OrdersView – objednávky obsahující produkty tohoto vendora.
 *
 * Scan posledních 80 objednávek, filtr na ty s vendor produkty. Pro každou
 * zobrazí jen vendorovy položky + jejich mezisoučet (ne cizí položky).
 *
 * @package NKZMP\Dashboard
 */

namespace NKZMP\Dashboard\Views;

defined( 'ABSPATH' ) || exit;

final class OrdersView {

	public static function render( array $vendor ): void {
		$vendor_id = (int) $vendor['id'];
		$result    = self::query_orders( $vendor_id );
		$orders    = $result['orders'];

		?>
		<div class="nkzmp-vd nkzmp-vd-orders">

			<header class="nkzmp-vd-section-head">
				<h1><?php esc_html_e( 'Moje objednávky', 'nkz-mp-vendor-dashboard' ); ?></h1>
				<p class="nkzmp-vd-meta"><?php esc_html_e( 'Objednávky, které obsahují tvoje produkty. Vidíš jen své položky.', 'nkz-mp-vendor-dashboard' ); ?></p>
			</header>

			<?php if ( isset( $_GET['nkzmp_packeta_err'] ) ) : ?>
				<div class="nkzmp-vd-form-error"><strong><?php esc_html_e( 'Štítek Zásilkovny:', 'nkz-mp-vendor-dashboard' ); ?></strong> <?php echo esc_html( sanitize_text_field( wp_unslash( $_GET['nkzmp_packeta_err'] ) ) ); ?></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['nkzmp_packeta_msg'] ) ) : ?>
				<div class="nkzmp-vd-flash nkzmp-vd-flash--success"><div class="icon">✓</div><div><strong><?php echo esc_html( sanitize_text_field( wp_unslash( $_GET['nkzmp_packeta_msg'] ) ) ); ?></strong></div></div>
			<?php endif; ?>

			<?php if ( empty( $orders ) ) : ?>
				<div class="nkzmp-vd-products-empty">
					<div class="nkzmp-vd-products-empty-art">○</div>
					<h2><?php esc_html_e( 'Zatím žádné objednávky', 'nkz-mp-vendor-dashboard' ); ?></h2>
					<p><?php esc_html_e( 'Až si někdo koupí tvůj produkt, objednávka se objeví tady.', 'nkz-mp-vendor-dashboard' ); ?></p>
				</div>
			<?php else : ?>
				<div class="nkzmp-vd-order-list">
					<?php foreach ( $orders as $o ) : ?>
						<article class="nkzmp-vd-order">
							<header class="nkzmp-vd-order-head">
								<div>
									<span class="nkzmp-vd-order-num">#<?php echo esc_html( (string) $o['number'] ); ?></span>
									<span class="nkzmp-vd-order-date"><?php echo esc_html( $o['date'] ); ?></span>
								</div>
								<span class="nkzmp-vd-order-status nkzmp-vd-ostatus--<?php echo esc_attr( $o['status'] ); ?>"><?php echo esc_html( $o['status_label'] ); ?></span>
							</header>

							<?php if ( ! empty( $o['withdrawal'] ) ) :
								$wd       = (array) $o['withdrawal'];
								$resolved = ( $wd['status'] ?? 'open' ) === 'resolved';
								?>
								<div style="margin:10px 0;padding:10px 12px;border-radius:8px;font-size:13px;background:<?php echo $resolved ? '#f0f0f1' : '#fdecec'; ?>;color:<?php echo $resolved ? '#50575e' : '#b00020'; ?>;">
									<strong><?php esc_html_e( 'Zákazník odstoupil od smlouvy', 'nkz-mp-vendor-dashboard' ); ?></strong>
									<?php echo esc_html( sprintf( /* translators: %s: datum */ __( '(%s)', 'nkz-mp-vendor-dashboard' ), wp_date( 'j. n. Y H:i', (int) ( $wd['at'] ?? 0 ) ) ) ); ?>
									<br>
									<?php
									echo esc_html(
										$resolved
											? __( 'Vyřízeno.', 'nkz-mp-vendor-dashboard' )
											: ( ( $wd['hold_text'] ?? '' ) ?: __( 'Zákazník ti zboží pošle zpět. Až dorazí, dej nám vědět. Výplata za tuto objednávku je do té doby pozastavená.', 'nkz-mp-vendor-dashboard' ) )
									);
									?>
									<?php if ( ! empty( $wd['reason'] ) ) : ?>
										<br><span style="opacity:.8;"><?php echo esc_html( __( 'Důvod:', 'nkz-mp-vendor-dashboard' ) . ' ' . (string) $wd['reason'] ); ?></span>
									<?php endif; ?>
								</div>
							<?php endif; ?>
							<?php if ( ! empty( $o['ship'] ) ) :
								$ship = $o['ship'];
								if ( $ship['state'] === 'done' ) : ?>
									<div class="nkzmp-vd-ship nkzmp-vd-ship--done" style="display:flex;align-items:center;gap:8px;margin:10px 0;padding:8px 12px;border-radius:8px;font-size:13px;font-weight:500;background:#e8f5e9;color:#1b5e20;">
										<span aria-hidden="true">✓</span> <?php esc_html_e( 'Podáno u Zásilkovny', 'nkz-mp-vendor-dashboard' ); ?>
									</div>
								<?php else :
									$tones = [
										'ok'      => [ '#eef4ff', '#0060FF', '📦' ],
										'soon'    => [ '#fff7e6', '#a86400', '⏳' ],
										'overdue' => [ '#fdecec', '#b00020', '⚠️' ],
									];
									[ $bg, $fg, $ic ] = $tones[ $ship['state'] ] ?? $tones['ok'];
									?>
									<div class="nkzmp-vd-ship nkzmp-vd-ship--<?php echo esc_attr( $ship['state'] ); ?>" style="display:flex;flex-wrap:wrap;align-items:center;gap:6px 10px;margin:10px 0;padding:8px 12px;border-radius:8px;font-size:13px;background:<?php echo esc_attr( $bg ); ?>;color:<?php echo esc_attr( $fg ); ?>;">
										<span style="font-weight:600;"><?php echo esc_html( $ic ); ?> <?php esc_html_e( 'Čas na odeslání:', 'nkz-mp-vendor-dashboard' ); ?></span>
										<span style="font-weight:600;"><?php echo esc_html( $ship['remain'] ); ?></span>
										<span style="opacity:.75;"><?php echo esc_html( sprintf( __( '(do %s)', 'nkz-mp-vendor-dashboard' ), $ship['deadline'] ) ); ?></span>
										<?php if ( ! empty( $ship['label_only'] ) ) : ?>
											<span style="flex-basis:100%;opacity:.8;"><?php esc_html_e( 'Štítek máš vytvořený, ale Zásilkovna zásilku zatím nepřevzala — odpočet běží dál, dokud balík fyzicky nepodáš.', 'nkz-mp-vendor-dashboard' ); ?></span>
										<?php endif; ?>
									</div>
								<?php endif; ?>
							<?php endif; ?>

							<ul class="nkzmp-vd-order-items">
								<?php foreach ( $o['items'] as $line ) : ?>
									<li style="display:flex;align-items:center;gap:12px;">
										<?php if ( ! empty( $line['thumb'] ) ) : ?>
											<img src="<?php echo esc_url( $line['thumb'] ); ?>" alt="" width="48" height="48" loading="lazy" style="flex:0 0 48px;width:48px;height:48px;object-fit:cover;border-radius:6px;display:block;" />
										<?php else : ?>
											<span aria-hidden="true" style="flex:0 0 48px;width:48px;height:48px;border-radius:6px;background:rgba(0,0,0,.06);display:block;"></span>
										<?php endif; ?>
										<span class="nkzmp-vd-oi-qty"><?php echo (int) $line['qty']; ?>×</span>
										<span class="nkzmp-vd-oi-name" style="min-width:0;">
											<?php echo esc_html( $line['name'] ); ?>
											<?php if ( ! empty( $line['meta'] ) ) : ?>
												<span style="display:block;font-size:12px;opacity:.7;"><?php echo wp_kses_post( $line['meta'] ); ?></span>
											<?php endif; ?>
											<span style="display:block;font-size:12px;opacity:.7;">
												<code><?php echo esc_html( $line['code'] ); ?></code>
												<a href="<?php echo esc_url( $line['edit_url'] ); ?>" style="margin-left:8px;"><?php esc_html_e( 'zobrazit produkt', 'nkz-mp-vendor-dashboard' ); ?> →</a>
											</span>
										</span>
										<span class="nkzmp-vd-oi-total" style="margin-left:auto;"><?php echo wp_kses_post( $line['total'] ); ?></span>
									</li>
								<?php endforeach; ?>
							</ul>

							<footer class="nkzmp-vd-order-foot">
								<span><?php esc_html_e( 'Tvoje položky celkem', 'nkz-mp-vendor-dashboard' ); ?></span>
								<strong><?php echo wp_kses_post( $o['vendor_total'] ); ?></strong>
							</footer>

							<?php if ( ! empty( $o['packeta'] ) ) : ?>
								<div class="nkzmp-vd-order-packeta" style="margin-top:12px;padding-top:12px;border-top:1px solid rgba(0,0,0,.1);">
									<?php if ( ! empty( $o['packeta']['barcode'] ) ) : ?>
										<span style="font-size:13px;color:rgba(0,0,0,.55);"><?php esc_html_e( 'Zásilka Zásilkovny:', 'nkz-mp-vendor-dashboard' ); ?> <code><?php echo esc_html( (string) $o['packeta']['barcode'] ); ?></code></span>
										<a class="nkzmp-vd-cancel" href="<?php echo esc_url( $o['packeta']['url'] ); ?>"><?php esc_html_e( 'Stáhnout štítek (PDF)', 'nkz-mp-vendor-dashboard' ); ?> →</a>
										<a class="nkzmp-vd-cancel" href="<?php echo esc_url( $o['packeta']['cancel_url'] ); ?>" style="color:#b00020;" onclick="return confirm('<?php echo esc_js( __( 'Opravdu zrušit tuto zásilku?', 'nkz-mp-vendor-dashboard' ) ); ?>');"><?php esc_html_e( 'Zrušit zásilku', 'nkz-mp-vendor-dashboard' ); ?></a>
									<?php else : ?>
										<a class="nkzmp-vd-cancel" href="<?php echo esc_url( $o['packeta']['url'] ); ?>"><?php esc_html_e( 'Vytvořit štítek Zásilkovny (PDF)', 'nkz-mp-vendor-dashboard' ); ?> →</a>
									<?php endif; ?>
								</div>
							<?php endif; ?>

							<?php if ( ! empty( $o['manual'] ) ) :
								$m = $o['manual'];
								?>
								<div class="nkzmp-vd-order-manual" style="margin-top:12px;padding-top:12px;border-top:1px solid rgba(0,0,0,.1);font-size:13px;">
									<?php if ( ! empty( $m['oversized'] ) ) : ?>
										<p style="margin:0 0 8px;"><strong><?php esc_html_e( 'Doprava dohodou', 'nkz-mp-vendor-dashboard' ); ?></strong> — <?php esc_html_e( 'zboží je nadrozměrné. Ozvi se prosím zákazníkovi a domluvte se na způsobu a ceně dopravy (platí ji přímo tobě).', 'nkz-mp-vendor-dashboard' ); ?></p>
										<p style="margin:0 0 8px;line-height:1.6;">
											<?php echo esc_html( $m['contact']['name'] ); ?><?php echo $m['contact']['city'] !== '' ? ', ' . esc_html( $m['contact']['city'] ) : ''; ?><br>
											<?php if ( $m['contact']['email'] !== '' ) : ?>
												<a href="mailto:<?php echo esc_attr( $m['contact']['email'] ); ?>"><?php echo esc_html( $m['contact']['email'] ); ?></a>
											<?php endif; ?>
											<?php if ( $m['contact']['phone'] !== '' ) : ?>
												· <a href="tel:<?php echo esc_attr( preg_replace( '/\s+/', '', $m['contact']['phone'] ) ); ?>"><?php echo esc_html( $m['contact']['phone'] ); ?></a>
											<?php endif; ?>
										</p>
									<?php else : ?>
										<p style="margin:0 0 8px;"><?php esc_html_e( 'Zákazník nevybral Zásilkovnu, zásilku pošli jiným dopravcem.', 'nkz-mp-vendor-dashboard' ); ?></p>
									<?php endif; ?>

									<?php if ( ! empty( $m['record'] ) ) : ?>
										<span style="color:#1b5e20;font-weight:500;">✓ <?php echo esc_html( sprintf( /* translators: %s: datum */ __( 'Odeslání potvrzeno %s', 'nkz-mp-vendor-dashboard' ), wp_date( 'j. n. Y H:i', (int) ( $m['record']['at'] ?? 0 ) ) ) ); ?></span>
										<?php if ( ! empty( $m['record']['note'] ) ) : ?>
											<span style="opacity:.7;">— <?php echo esc_html( (string) $m['record']['note'] ); ?></span>
										<?php endif; ?>
									<?php elseif ( ! in_array( $o['status'], [ 'completed', 'cancelled', 'refunded' ], true ) ) : ?>
										<form method="post" action="<?php echo esc_url( \NKZMP\Dashboard\ManualShipment::url() ); ?>" style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;">
											<input type="hidden" name="action" value="nkzmp_vd_mark_shipped" />
											<input type="hidden" name="order_id" value="<?php echo (int) $o['order_id']; ?>" />
											<?php wp_nonce_field( 'nkzmp_vd_mark_shipped_' . (int) $o['order_id'] ); ?>
											<input type="text" name="shipment_note" placeholder="<?php esc_attr_e( 'např. Česká pošta, podací číslo… (nepovinné)', 'nkz-mp-vendor-dashboard' ); ?>" style="flex:1 1 220px;min-width:0;" />
											<button type="submit" class="nkzmp-vd-cta" onclick="return confirm('<?php echo esc_js( __( 'Potvrzuješ, že jsi zásilku odeslal/a? Od teď poběží ochranná lhůta na výplatu.', 'nkz-mp-vendor-dashboard' ) ); ?>');"><?php esc_html_e( 'Označit jako odesláno', 'nkz-mp-vendor-dashboard' ); ?></button>
										</form>
									<?php endif; ?>
								</div>
							<?php endif; ?>

							<?php do_action( 'nkzmp/v1/dashboard/order_after', (int) $o['order_id'], (int) $vendor['id'] ); ?>
						</article>
					<?php endforeach; ?>
				</div>

					<?php if ( $result['pages'] > 1 ) : ?>
						<nav class="nkzmp-vd-pagination" style="display:flex;gap:16px;align-items:center;margin-top:24px;">
							<?php if ( $result['page'] > 1 ) : ?>
								<a class="nkzmp-vd-cancel" href="<?php echo esc_url( add_query_arg( 'vorders_page', $result['page'] - 1 ) ); ?>">← <?php esc_html_e( 'Novější', 'nkz-mp-vendor-dashboard' ); ?></a>
							<?php endif; ?>
							<span style="font-size:13px;color:rgba(0,0,0,.55);"><?php echo esc_html( sprintf( __( 'Strana %1$d z %2$d', 'nkz-mp-vendor-dashboard' ), $result['page'], $result['pages'] ) ); ?></span>
							<?php if ( $result['page'] < $result['pages'] ) : ?>
								<a class="nkzmp-vd-cancel" href="<?php echo esc_url( add_query_arg( 'vorders_page', $result['page'] + 1 ) ); ?>"><?php esc_html_e( 'Starší', 'nkz-mp-vendor-dashboard' ); ?> →</a>
							<?php endif; ?>
						</nav>
					<?php endif; ?>
			<?php endif; ?>

		</div>
		<?php
	}

	private const PER_PAGE = 20;

	/**
	 * Stránkovaný seznam objednávek vendora. Primárně přes index
	 * (_nkzmp_order_vendor) s reálnou paginací; fallback sken posledních
	 * objednávek + lazy backfill indexu.
	 *
	 * @return array{orders:array,page:int,pages:int}
	 */
	private static function query_orders( int $vendor_id ): array {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return [ 'orders' => [], 'page' => 1, 'pages' => 1 ];
		}

		$page    = isset( $_GET['vorders_page'] ) ? max( 1, (int) $_GET['vorders_page'] ) : 1;
		$statuses = [ 'wc-processing', 'wc-completed', 'wc-on-hold', 'wc-refunded' ];

		// 1) Indexovaná, stránkovaná query.
		if ( class_exists( OrderVendorIndex::class ) ) {
			$res = wc_get_orders( [
				'limit'      => self::PER_PAGE,
				'paged'      => $page,
				'paginate'   => true,
				'orderby'    => 'date',
				'order'      => 'DESC',
				'status'     => $statuses,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query' => [ [ 'key' => OrderVendorIndex::META, 'value' => $vendor_id ] ],
			] );
			if ( is_object( $res ) && (int) $res->total > 0 ) {
				$rows = [];
				foreach ( $res->orders as $order ) {
					if ( $order instanceof \WC_Order ) {
						$row = self::build_row( $order, $vendor_id );
						if ( $row !== null ) {
							$rows[] = $row;
						}
					}
				}
				return [ 'orders' => $rows, 'page' => $page, 'pages' => max( 1, (int) $res->max_num_pages ) ];
			}
		}

		// 2) Fallback: sken posledních objednávek + lazy backfill indexu.
		$orders = wc_get_orders( [
			'limit'   => 80,
			'orderby' => 'date',
			'order'   => 'DESC',
			'status'  => $statuses,
		] );

		$out = [];
		foreach ( $orders as $order ) {
			if ( ! $order instanceof \WC_Order ) {
				continue;
			}
			$row = self::build_row( $order, $vendor_id );
			if ( $row === null ) {
				continue;
			}
			// Lazy backfill indexu pro příští stránkování.
			if ( class_exists( OrderVendorIndex::class ) ) {
				OrderVendorIndex::index( $order );
			}
			$out[] = $row;
		}
		return [ 'orders' => $out, 'page' => 1, 'pages' => 1 ];
	}

	/**
	 * Postaví řádek objednávky pro vendora, nebo null když v ní nemá položku.
	 *
	 * @return array{number:string,date:string,status:string,status_label:string,items:array,vendor_total:string,packeta:?array}|null
	 */
	private static function build_row( \WC_Order $order, int $vendor_id ): ?array {
		$lines          = [];
		$subtotal       = 0.0;
		$needs_shipping = false;
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$pid         = $item->get_product_id();
			$item_vendor = (int) get_post_meta( $pid, '_nkzmp_vendor_id', true );
			if ( $item_vendor <= 0 ) {
				$item_vendor = (int) get_post_meta( $pid, '_nkv_vendor_id', true );
			}
			if ( $item_vendor !== $vendor_id ) {
				continue;
			}
			$product = $item->get_product();
			if ( $product && $product->needs_shipping() ) {
				$needs_shipping = true;
			}
			$line_total = (float) $item->get_total();
			$subtotal  += $line_total;

			// Prodejce musí z objednávky poznat, KTERÝ kus má zabalit. Samotný
			// název nestačí – když má několik produktů se stejným názvem,
			// nemá to podle čeho rozlišit. Proto fotka, kód a odkaz.
			$variation_id = (int) $item->get_variation_id();
			$thumb_src    = '';
			$image_id     = 0;
			if ( $variation_id > 0 ) {
				$variation = wc_get_product( $variation_id );
				if ( $variation ) {
					$image_id = (int) $variation->get_image_id();
				}
			}
			if ( ! $image_id && $product ) {
				$image_id = (int) $product->get_image_id();
			}
			if ( $image_id ) {
				$src       = wp_get_attachment_image_src( $image_id, 'thumbnail' );
				$thumb_src = $src ? (string) $src[0] : '';
			}

			$sku = $product ? (string) $product->get_sku() : '';

			$lines[] = [
				'qty'       => (float) $item->get_quantity(),
				'name'      => $item->get_name(),
				'total'     => wc_price( $line_total, [ 'currency' => $order->get_currency() ] ),
				'thumb'     => $thumb_src,
				// Kód, podle kterého se produkt najde. Vlastní SKU má přednost,
				// jinak ID produktu – to má každý produkt vždycky.
				'code'      => $sku !== '' ? $sku : '#' . ( $variation_id > 0 ? $variation_id : $pid ),
				'edit_url'  => add_query_arg( 'edit', $pid, wc_get_account_endpoint_url( 'vendor-products' ) ),
				'meta'      => wc_display_item_meta( $item, [ 'echo' => false, 'before' => '', 'after' => '', 'separator' => ', ' ] ),
			];
		}
		if ( empty( $lines ) ) {
			return null;
		}
		$packeta = self::packeta_action( $order, $vendor_id );

		// Zásilka mimo Zásilkovnu (nadrozměr / jiná doprava) – štítek
		// Zásilkovny tu nedává smysl, prodejce odeslání potvrdí ručně.
		$manual = null;
		if ( \NKZMP\Dashboard\ManualShipment::needs_manual( $order, $vendor_id ) ) {
			$packeta = null;
			$manual  = [
				'record'    => \NKZMP\Dashboard\ManualShipment::record( $order, $vendor_id ),
				'oversized' => \NKZMP\Dashboard\ManualShipment::all_oversized( $order, $vendor_id ),
				// U dopravy dohodou se prodejce musí zákazníkovi ozvat sám.
				'contact'   => [
					'name'  => trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() ) ?: trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
					'email' => (string) $order->get_billing_email(),
					'phone' => (string) $order->get_billing_phone(),
					'city'  => trim( $order->get_shipping_city() ?: $order->get_billing_city() ),
				],
			];
		}

		// Odstoupení od smlouvy u tohoto prodejce (vrácení řeší on).
		$withdrawal = null;
		if ( class_exists( \NKZMP\Storefront\Withdrawal::class ) ) {
			$withdrawal = \NKZMP\Storefront\Withdrawal::record( $order, $vendor_id );
			if ( $withdrawal && \NKZMP\Storefront\Withdrawal::not_shipped( $order, $vendor_id ) ) {
				$withdrawal['hold_text'] = \NKZMP\Storefront\Withdrawal::vendor_hold_text( $order, $vendor_id );
			}
		}

		return [
			'number'       => $order->get_order_number(),
			'date'         => $order->get_date_created() ? $order->get_date_created()->date_i18n( 'j. n. Y' ) : '',
			'status'       => $order->get_status(),
			'status_label' => wc_get_order_status_name( $order->get_status() ),
			'items'        => $lines,
			'vendor_total' => wc_price( $subtotal, [ 'currency' => $order->get_currency() ] ),
			'packeta'      => $packeta,
			'ship'         => $withdrawal && \NKZMP\Storefront\Withdrawal::stops_shipping( $order, $vendor_id ) ? null : self::ship_deadline( $order, $packeta, $needs_shipping, $vendor_id ),
			'withdrawal'   => $withdrawal,
			'manual'       => $manual,
			'order_id'     => $order->get_id(),
		];
	}

	/**
	 * Odpočet „čas na odeslání". Běží od zaplacení objednávky (fallback vytvoření)
	 * po vytvoření Packeta štítku. Vrací null, když se nemá zobrazit (digitální
	 * zboží, už odesláno, nebo uzavřená objednávka). Čistě informativní – žádná
	 * automatická akce. Lhůta ve dnech je filtrovatelná.
	 *
	 * @param array|null $packeta  Výsledek packeta_action (barcode = odesláno).
	 * @return array{state:string,deadline:string,remain:string,dispatched:bool}|null
	 */
	private static function ship_deadline( \WC_Order $order, ?array $packeta, bool $needs_shipping, int $vendor_id ): ?array {
		// Pozor: samotná existence štítku NEznamená odesláno. Rozhoduje
		// skutečný stav u Zásilkovny – jinak si prodejce vytiskne etiketu,
		// objednávka se tváří jako hotová a odpočet se zastaví, i když balík
		// ještě leží doma.
		$dispatched = \NKZMP\Dashboard\ShipDeadline::is_vendor_dispatched( $order, $vendor_id );

		// Odesláno → krátké potvrzení, žádný odpočet.
		if ( $dispatched ) {
			return [ 'state' => 'done', 'deadline' => '', 'remain' => '', 'dispatched' => true ];
		}

		$label_only = ! empty( $packeta['barcode'] );

		// Odpočet jen u otevřených, fyzických, ještě neodeslaných objednávek.
		if ( ! $needs_shipping || ! $order->has_status( [ 'processing', 'on-hold' ] ) ) {
			return null;
		}

		$deadline_ts = \NKZMP\Dashboard\ShipDeadline::deadline_ts( $order, $vendor_id );
		if ( $deadline_ts <= 0 ) {
			return null;
		}
		$now    = time();
		$remain = $deadline_ts - $now;

		if ( $remain < 0 ) {
			$state  = 'overdue';
			/* translators: %s = doba (např. „2 dny") */
			$remain_label = sprintf( __( 'Po termínu o %s', 'nkz-mp-vendor-dashboard' ), human_time_diff( $deadline_ts, $now ) );
		} elseif ( $remain < DAY_IN_SECONDS ) {
			$state        = 'soon';
			$remain_label = sprintf( __( 'Zbývá %s', 'nkz-mp-vendor-dashboard' ), human_time_diff( $now, $deadline_ts ) );
		} else {
			$state        = 'ok';
			$remain_label = sprintf( __( 'Zbývá %s', 'nkz-mp-vendor-dashboard' ), human_time_diff( $now, $deadline_ts ) );
		}

		return [
			'state'      => $state,
			'deadline'   => wp_date( 'j. n. Y H:i', $deadline_ts ),
			'remain'     => $remain_label,
			'dispatched' => false,
			'label_only' => $label_only,
		];
	}

	/**
	 * Data pro tlačítko štítku Zásilkovny, nebo null (modul neaktivní /
	 * objednávka nemá výdejní místo / nevyplněné API heslo).
	 *
	 * @return array{url:string,barcode:string}|null
	 */
	private static function packeta_action( \WC_Order $order, int $vendor_id ): ?array {
		if ( ! class_exists( \NKZMP\Packeta\LabelService::class ) || ! \NKZMP\Packeta\Settings::api_configured() ) {
			return null;
		}
		if ( (string) $order->get_meta( '_nkzmp_packeta_point_id' ) === '' ) {
			return null;
		}
		$packet = \NKZMP\Packeta\LabelService::instance()->get_packet( $order, $vendor_id );
		// Pokud je objednávka uzavřená a štítek neexistuje, akci „Vytvořit"
		// skryjeme (vrátíme null) – uzavřené objednávky se už neexpedují.
		// Filtr stejný jako v admin order display.
		if ( $packet === null
			&& $order->has_status( [ 'completed', 'cancelled', 'refunded' ] )
			&& apply_filters( 'nkzmp/v1/packeta/hide_create_on_closed', true, $order ) ) {
			return null;
		}
		return [
			'url'        => \NKZMP\Packeta\LabelController::label_url( $order->get_id(), $vendor_id ),
			'cancel_url' => \NKZMP\Packeta\LabelController::cancel_url( $order->get_id(), $vendor_id ),
			'barcode'    => $packet !== null ? (string) ( $packet['barcode'] ?? '' ) : '',
		];
	}
}
