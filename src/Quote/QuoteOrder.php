<?php
/**
 * Quote as a native WooCommerce order with a custom, NON-REVENUE status. No custom
 * tables, no CPT — quotes appear in the normal Orders screen, work with HPOS, and
 * never count as revenue. Status/meta are brand-scoped so two factory plugins
 * never collide.
 *
 * @package ErenLabs\PriceVeil
 */

namespace ErenLabs\PriceVeil\Quote;

defined( 'ABSPATH' ) || exit;

final class QuoteOrder {

	// WordPress post_status (and the HPOS status column) is varchar(20), so the
	// wc- prefixed key MUST stay <= 20 chars — hence the short brand 'qg'.
	const STATUS        = 'qg-request';     // Logical (no wc- prefix).
	const STATUS_KEY    = 'wc-qg-request';  // Registered name (13 chars).
	const META_IS_QUOTE = '_priceveil_is_quote';
	const META_TOKEN    = '_priceveil_token_hash';

	public function __construct() {
		add_action( 'init', array( $this, 'register_status' ) );
		add_filter( 'wc_order_statuses', array( $this, 'add_to_status_list' ) );
		add_filter( 'woocommerce_order_is_paid_statuses', array( $this, 'exclude_from_paid' ) );
		add_filter( 'woocommerce_reports_order_statuses', array( $this, 'exclude_from_reports' ) );
		add_filter( 'woocommerce_order_email_verification_required', array( $this, 'skip_email_verification' ), 10, 2 );
		add_filter( 'woocommerce_order_received_verify_known_shoppers', array( $this, 'skip_known_shopper_login' ) );
	}

	/**
	 * Same zero-friction rule for the OTHER WooCommerce wall: when the request
	 * was submitted by a logged-in account, the order-received page normally
	 * demands that account's login — but B2B quote links get forwarded inside
	 * companies, so while the order is in the quote flow the secret key stays
	 * the sole credential. Scoped per-order via the order-received query var.
	 *
	 * @param bool $verify Whether WooCommerce wants a login for known shoppers.
	 * @return bool
	 */
	public function skip_known_shopper_login( $verify ) {
		global $wp;
		$order_id = isset( $wp->query_vars['order-received'] ) ? absint( $wp->query_vars['order-received'] ) : 0;
		$order    = $order_id ? wc_get_order( $order_id ) : false;
		if ( $order && 'yes' === $order->get_meta( self::META_IS_QUOTE ) && $order->has_status( array( self::STATUS, 'qg-quoted', 'qg-declined' ) ) ) {
			return false;
		}
		return $verify;
	}

	/**
	 * The quote-tracking link must be zero-friction for the customer: no login,
	 * no "verify your email" form (WooCommerce demands one on guest order pages
	 * after a 10-minute grace period). While the order is still IN THE QUOTE
	 * FLOW the long secret order key in the URL is the credential — the same
	 * trust model as a password-reset link, and the page exposes only items,
	 * prices and a first name. The moment the quote converts to a payable /
	 * paid order, this filter stands down and WooCommerce's normal guest
	 * protections apply again. A DECLINED quote counts as still in the flow: the
	 * customer (or a colleague they forwarded the link to) must be able to reopen
	 * the link and see "you declined this" rather than a verification wall — that
	 * page shows strictly less than the quote itself. ('qg-quoted'/'qg-declined'
	 * are data written by the Pro build; free merely recognises them for
	 * compatibility.)
	 *
	 * @param bool      $required Whether WooCommerce wants email verification.
	 * @param \WC_Order $order    Order being viewed.
	 * @return bool
	 */
	public function skip_email_verification( $required, $order ) {
		if ( ! $order instanceof \WC_Order || 'yes' !== $order->get_meta( self::META_IS_QUOTE ) ) {
			return $required;
		}
		return $order->has_status( array( self::STATUS, 'qg-quoted', 'qg-declined' ) ) ? false : $required;
	}

	public function register_status(): void {
		register_post_status(
			self::STATUS_KEY,
			array(
				'label'                     => _x( 'Quote Request', 'Order status', 'priceveil-for-woocommerce' ),
				'public'                    => false,
				'internal'                  => false,
				'exclude_from_search'       => false,
				'show_in_admin_all_list'    => true,
				'show_in_admin_status_list' => true,
				/* translators: %s: order count */
				'label_count'               => _n_noop( 'Quote Request <span class="count">(%s)</span>', 'Quote Requests <span class="count">(%s)</span>', 'priceveil-for-woocommerce' ),
			)
		);
	}

	/**
	 * @param array $statuses Registered order statuses.
	 * @return array
	 */
	public function add_to_status_list( $statuses ) {
		$new = array();
		foreach ( $statuses as $key => $label ) {
			$new[ $key ] = $label;
			if ( 'wc-pending' === $key ) {
				$new[ self::STATUS_KEY ] = _x( 'Quote Request', 'Order status', 'priceveil-for-woocommerce' );
			}
		}
		if ( ! isset( $new[ self::STATUS_KEY ] ) ) {
			$new[ self::STATUS_KEY ] = _x( 'Quote Request', 'Order status', 'priceveil-for-woocommerce' );
		}
		return $new;
	}

	/**
	 * @param string[] $statuses Paid statuses.
	 * @return string[]
	 */
	public function exclude_from_paid( $statuses ) {
		return array_values( array_diff( (array) $statuses, array( self::STATUS ) ) );
	}

	/**
	 * @param string[] $statuses Report statuses.
	 * @return string[]
	 */
	public function exclude_from_reports( $statuses ) {
		return array_values( array_diff( (array) $statuses, array( self::STATUS, self::STATUS_KEY ) ) );
	}

	/**
	 * Create a quote order via the CRUD API (HPOS-safe).
	 *
	 * @param array $args {
	 *     Sanitized quote request data.
	 *
	 *     @type int    $product_id Product (single-item shorthand).
	 *     @type int    $quantity   Requested quantity (default 1).
	 *     @type array  $items      Alternative: list of {product_id, quantity} rows.
	 *     @type string $name       Customer name.
	 *     @type string $email      Customer email.
	 *     @type string $message    Customer message.
	 * }
	 * @return array|\WP_Error Result payload with order_id + raw token, or an error.
	 */
	public static function create_quote( array $args ) {
		$items = array();
		$rows  = isset( $args['items'] ) && is_array( $args['items'] ) && $args['items']
			? $args['items']
			: array(
				array(
					'product_id' => $args['product_id'] ?? 0,
					'quantity'   => $args['quantity'] ?? 1,
				),
			);
		foreach ( $rows as $row ) {
			$product_id = isset( $row['product_id'] ) ? absint( $row['product_id'] ) : 0;
			$product    = $product_id ? wc_get_product( $product_id ) : false;
			if ( ! $product || 'publish' !== $product->get_status() ) {
				return new \WP_Error( 'qg_product_not_found', __( 'This product is not available for quotes.', 'priceveil-for-woocommerce' ) );
			}
			$items[] = array(
				'product'  => $product,
				'quantity' => isset( $row['quantity'] ) ? max( 1, min( 9999, absint( $row['quantity'] ) ) ) : 1,
			);
		}

		$name    = isset( $args['name'] ) ? sanitize_text_field( (string) $args['name'] ) : '';
		$email   = isset( $args['email'] ) ? sanitize_email( (string) $args['email'] ) : '';
		$message = isset( $args['message'] ) ? sanitize_textarea_field( (string) $args['message'] ) : '';

		$order = wc_create_order( array( 'customer_id' => get_current_user_id() ) );
		if ( is_wp_error( $order ) ) {
			return $order;
		}

		foreach ( $items as $item ) {
			$order->add_product( $item['product'], $item['quantity'] );
		}
		$order->set_billing_email( $email );
		if ( '' !== $name ) {
			$parts = explode( ' ', $name, 2 );
			$order->set_billing_first_name( $parts[0] );
			$order->set_billing_last_name( $parts[1] ?? '' );
		}
		if ( '' !== $message ) {
			$order->set_customer_note( $message );
		}

		// Token: raw goes to the customer only; the DB stores the sha256 hash.
		$raw_token  = bin2hex( random_bytes( 32 ) );
		$token_hash = hash( 'sha256', $raw_token );

		$order->update_meta_data( self::META_IS_QUOTE, 'yes' );
		$order->update_meta_data( self::META_TOKEN, $token_hash );
		$order->update_status( self::STATUS, __( 'PriceVeil: created from a quote request.', 'priceveil-for-woocommerce' ) );
		$order->calculate_totals();
		$order->save();

		return array(
			'ok'        => true,
			'order_id'  => $order->get_id(),
			'raw_token' => $raw_token,
		);
	}

	/**
	 * Create a throwaway quote order for the CLI self-test.
	 *
	 * @param int $product_id Product to quote.
	 * @param int $qty        Quantity.
	 * @return array
	 */
	public static function create_test_quote( $product_id, $qty = 1 ): array {
		$result = self::create_quote(
			array(
				'product_id' => $product_id,
				'quantity'   => $qty,
				'name'       => 'PriceVeil Selftest',
				'email'      => get_option( 'admin_email' ),
				'message'    => 'PriceVeil test quote request',
			)
		);
		if ( is_wp_error( $result ) ) {
			return array(
				'ok'    => false,
				'error' => $result->get_error_code(),
			);
		}

		$fresh = wc_get_order( $result['order_id'] );

		return array(
			'ok'             => (bool) $fresh,
			'order_id'       => $result['order_id'],
			'status'         => $fresh ? $fresh->get_status() : null,
			'is_quote_meta'  => $fresh ? $fresh->get_meta( self::META_IS_QUOTE ) : null,
			'token_hash_len' => $fresh ? strlen( (string) $fresh->get_meta( self::META_TOKEN ) ) : 0,
			'is_paid'        => $fresh ? $fresh->is_paid() : null,
			'total'          => $fresh ? $fresh->get_total() : null,
		);
	}
}
