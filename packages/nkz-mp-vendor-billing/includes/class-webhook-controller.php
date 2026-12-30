<?php
/**
 * WebhookController – Stripe Billing webhooks.
 *
 * REST: POST /wp-json/nkzmp/v1/billing/webhook
 *
 * Eventy:
 *  - checkout.session.completed (mode=subscription) → billing active +
 *    vendor active (pokud byl pending/awaiting)
 *  - invoice.paid                                   → billing active, reactivate
 *  - invoice.payment_failed                         → past_due; po grace → suspend
 *  - customer.subscription.deleted                  → canceled → suspend
 *
 * Vendor se najde podle metadata.vendor_id nebo podle customer ID v meta.
 *
 * @package NKZMP\Billing
 */

namespace NKZMP\Billing;

use NKZMP\Vendor\Status;
use NKZMP\Vendor\StatusService;

defined( 'ABSPATH' ) || exit;

final class WebhookController {

	private static ?WebhookController $instance = null;

	public static function instance(): WebhookController {
		return self::$instance ??= new self();
	}

	public function init(): void {
		add_action( 'rest_api_init', [ $this, 'register' ] );
	}

	public function register(): void {
		register_rest_route( 'nkzmp/v1', '/billing/webhook', [
			'methods'             => 'POST',
			'callback'            => [ $this, 'handle' ],
			'permission_callback' => '__return_true',
		] );
	}

	public function handle( \WP_REST_Request $req ) {
		$payload = $req->get_body();

		// Signature verification – hard fail bez secretu (chrání produkci před
		// zapomenutou konfigurací). V dev prostředí (WP_DEBUG nebo filtr) lze
		// fallback povolit, ale jen explicitně.
		$secret      = (string) Settings::get()['webhook_secret'];
		$allow_unsig = (bool) apply_filters(
			'nkzmp/v1/billing/webhook/allow_unsigned',
			defined( 'WP_DEBUG' ) && WP_DEBUG && ( ! defined( 'WP_ENV' ) || 'production' !== WP_ENV )
		);
		if ( '' === $secret ) {
			if ( ! $allow_unsig ) {
				error_log( '[NKZMP Billing] webhook secret not configured – rejecting' );
				return new \WP_REST_Response( [ 'ok' => false, 'error' => 'webhook_secret_not_configured' ], 503 );
			}
			// dev fallback – jen warning
			error_log( '[NKZMP Billing] webhook running WITHOUT signature verification (dev mode)' );
		} else {
			$sig = (string) $req->get_header( 'stripe_signature' );
			if ( ! Signature::verify( $payload, $sig, $secret ) ) {
				error_log( '[NKZMP Billing] webhook signature mismatch' );
				return new \WP_REST_Response( [ 'ok' => false, 'error' => 'invalid_signature' ], 400 );
			}
		}

		$event = json_decode( $payload, true );
		if ( ! is_array( $event ) || empty( $event['type'] ) ) {
			return new \WP_REST_Response( [ 'ok' => false ], 400 );
		}

		$type   = (string) $event['type'];
		$object = $event['data']['object'] ?? [];

		switch ( $type ) {
			case 'checkout.session.completed':
				if ( ( $object['mode'] ?? '' ) === 'subscription' ) {
					$this->on_subscription_started( $object );
				}
				break;
			case 'invoice.paid':
				$this->on_invoice_paid( $object );
				break;
			case 'invoice.payment_failed':
				$this->on_invoice_failed( $object );
				break;
			case 'customer.subscription.deleted':
				$this->on_subscription_deleted( $object );
				break;
		}

		return new \WP_REST_Response( [ 'ok' => true ], 200 );
	}

	private function on_subscription_started( array $session ): void {
		$vendor_id = $this->resolve_vendor( $session );
		if ( $vendor_id <= 0 ) {
			return;
		}
		if ( ! empty( $session['subscription'] ) ) {
			update_post_meta( $vendor_id, NKZMP_BILLING_SUBSCRIPTION_META, (string) $session['subscription'] );
		}
		update_post_meta( $vendor_id, NKZMP_BILLING_STATUS_META, 'active' );
		delete_post_meta( $vendor_id, '_nkzmp_billing_failed_at' );
		BillingEmails::reset( $vendor_id );
		$this->maybe_reactivate( $vendor_id );
		$this->audit( 'billing.subscription_started', $vendor_id, 'Subscription active' );
	}

	private function on_invoice_paid( array $invoice ): void {
		$vendor_id = $this->resolve_vendor( $invoice );
		if ( $vendor_id <= 0 ) {
			return;
		}
		update_post_meta( $vendor_id, NKZMP_BILLING_STATUS_META, 'active' );
		delete_post_meta( $vendor_id, '_nkzmp_billing_failed_at' );
		BillingEmails::reset( $vendor_id );
		$this->maybe_reactivate( $vendor_id );
		$this->audit( 'billing.invoice_paid', $vendor_id, 'Invoice paid' );

		/**
		 * Zaplacená faktura za členství (Stripe invoice objekt). Fakturační
		 * modul na to vystaví vlastní doklad Art of život prodejci.
		 *
		 * @param int   $vendor_id
		 * @param array $invoice
		 */
		do_action( 'nkzmp/v1/billing/invoice_paid', $vendor_id, $invoice );
	}

	private function on_invoice_failed( array $invoice ): void {
		$vendor_id = $this->resolve_vendor( $invoice );
		if ( $vendor_id <= 0 ) {
			return;
		}
		update_post_meta( $vendor_id, NKZMP_BILLING_STATUS_META, 'past_due' );
		if ( ! get_post_meta( $vendor_id, '_nkzmp_billing_failed_at', true ) ) {
			update_post_meta( $vendor_id, '_nkzmp_billing_failed_at', time() );
		}
		$this->audit( 'billing.payment_failed', $vendor_id, 'Payment failed → past_due' );
		BillingEmails::payment_failed( $vendor_id );

		// Grace period: pokud uplynula, suspend hned. Jinak nech cron/další fail.
		$grace = (int) Settings::get()['grace_days'] * DAY_IN_SECONDS;
		$failed_at = (int) get_post_meta( $vendor_id, '_nkzmp_billing_failed_at', true );
		if ( $grace <= 0 || ( time() - $failed_at ) >= $grace ) {
			$this->suspend( $vendor_id, 'billing_grace_elapsed' );
		}
	}

	private function on_subscription_deleted( array $subscription ): void {
		$vendor_id = $this->resolve_vendor( $subscription );
		if ( $vendor_id <= 0 ) {
			return;
		}
		update_post_meta( $vendor_id, NKZMP_BILLING_STATUS_META, 'canceled' );
		Checkout::forget_interval( $vendor_id );
		$this->suspend( $vendor_id, 'billing_subscription_canceled' );
		$this->audit( 'billing.subscription_deleted', $vendor_id, 'Subscription canceled → suspend' );
	}

	private function maybe_reactivate( int $vendor_id ): void {
		$status = ( new \NKZMP\Vendor\Repository() )->status( $vendor_id );
		if ( $status === Status::SUSPENDED ) {
			try {
				( new StatusService() )->transition( $vendor_id, Status::ACTIVE, [ 'source' => 'billing_reactivate' ] );
			} catch ( \Throwable $e ) {
				// Fallback: nastav meta přímo.
				update_post_meta( $vendor_id, '_nkzmp_vendor_status', 'active' );
			}
		}
	}

	private function suspend( int $vendor_id, string $reason ): void {
		$status = ( new \NKZMP\Vendor\Repository() )->status( $vendor_id );
		if ( $status === Status::ACTIVE ) {
			try {
				( new StatusService() )->transition( $vendor_id, Status::SUSPENDED, [ 'source' => $reason ] );
			} catch ( \Throwable $e ) {
				update_post_meta( $vendor_id, '_nkzmp_vendor_status', 'suspended' );
			}
			BillingEmails::suspended( $vendor_id );
		}
	}

	/**
	 * Najde vendor_id z metadata nebo podle customer ID.
	 */
	private function resolve_vendor( array $object ): int {
		// 1) metadata.vendor_id (na session / subscription).
		$meta_vid = (int) ( $object['metadata']['vendor_id'] ?? 0 );
		if ( $meta_vid > 0 ) {
			return $meta_vid;
		}
		// 2) customer ID → meta lookup.
		$customer = (string) ( $object['customer'] ?? '' );
		if ( $customer !== '' ) {
			global $wpdb;
			$vid = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s LIMIT 1",
				NKZMP_BILLING_CUSTOMER_META,
				$customer
			) );
			if ( $vid > 0 ) {
				return $vid;
			}
		}
		return 0;
	}

	private function audit( string $action, int $vendor_id, string $summary ): void {
		if ( class_exists( \NKZMP\Audit\Recorder::class ) ) {
			( new \NKZMP\Audit\Recorder() )->record(
				action:      $action,
				entity_type: 'vendor',
				entity_id:   $vendor_id,
				summary:     $summary,
				actor_label: 'stripe_billing',
			);
		}
	}
}
