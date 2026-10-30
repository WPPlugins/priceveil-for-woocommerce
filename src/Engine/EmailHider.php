<?php
/**
 * Hide prices in quote-order customer-facing views: emails, My Account order
 * detail, order-received page. Scoped to QUOTE orders (meta from QuoteOrder), so
 * normal paid orders are never touched and the merchant's admin keeps full prices.
 *
 * @package ErenLabs\PriceVeil
 */

namespace ErenLabs\PriceVeil\Engine;

use ErenLabs\PriceVeil\Quote\QuoteOrder;
use ErenLabs\PriceVeil\Support\Gate;

defined( 'ABSPATH' ) || exit;

final class EmailHider {

	/** @var Gate */
	private $gate;

	public function __construct( Gate $gate ) {
		$this->gate = $gate;
		add_filter( 'woocommerce_order_formatted_line_subtotal', array( $this, 'line_subtotal' ), 9999, 3 );
		add_filter( 'woocommerce_get_order_item_totals', array( $this, 'order_item_totals' ), 9999, 2 );
		// The orders LIST is a customer-facing view too: myaccount/orders.php prints
		// the order-total column with get_formatted_order_total(). Without this the
		// same request answered "Price on request" when opened and "$60.00" in the
		// list it was opened from -- the catalogue number this plugin exists to
		// withhold until the merchant quotes. Core passes 2 args here.
		add_filter( 'woocommerce_get_formatted_order_total', array( $this, 'formatted_total' ), 9999, 2 );
	}

	/**
	 * Quote orders only, never in wp-admin (the merchant keeps full prices).
	 * Once an order leaves the plain request status (e.g. the merchant sent a
	 * priced quote), the customer is MEANT to see the numbers — stop hiding.
	 *
	 * @param mixed $order Candidate order.
	 */
	private function should_hide( $order ): bool {
		return self::hides_order( $this->gate, $order );
	}

	/**
	 * The quote-order rule itself, shared with StoreApiHider: the Store API's
	 * /order/{id} endpoint (the block order-confirmation and pay-for-order
	 * views) serves the same order as JSON, and must withhold the same numbers.
	 *
	 * @param Gate  $gate  Settings gate.
	 * @param mixed $order Candidate order.
	 */
	public static function hides_order( Gate $gate, $order ): bool {
		if ( ! $gate->hide_enabled() || ! $order instanceof \WC_Order ) {
			return false;
		}
		if ( is_admin() && ! wp_doing_ajax() ) {
			return false;
		}
		if ( ! $order->has_status( QuoteOrder::STATUS ) ) {
			return false;
		}
		return 'yes' === $order->get_meta( QuoteOrder::META_IS_QUOTE );
	}

	/**
	 * @param string         $subtotal Line subtotal markup.
	 * @param \WC_Order_Item $item     Line item (unused).
	 * @param \WC_Order      $order    Order.
	 * @return string
	 */
	public function line_subtotal( $subtotal, $item, $order ) {
		return $this->should_hide( $order ) ? $this->gate->hidden_label_html() : $subtotal;
	}

	/**
	 * The order-total column of My Account -> Orders.
	 *
	 * @param string    $formatted Formatted total markup.
	 * @param \WC_Order $order     Order.
	 * @return string
	 */
	public function formatted_total( $formatted, $order ) {
		return $this->should_hide( $order ) ? $this->gate->hidden_label_html() : $formatted;
	}

	/**
	 * @param array     $total_rows Order totals rows.
	 * @param \WC_Order $order      Order.
	 * @return array
	 */
	public function order_item_totals( $total_rows, $order ) {
		if ( ! $this->should_hide( $order ) ) {
			return $total_rows;
		}
		foreach ( $total_rows as $key => $row ) {
			if ( is_array( $row ) && isset( $row['value'] ) ) {
				$total_rows[ $key ]['value'] = $this->gate->hidden_label_html();
			}
		}
		return $total_rows;
	}
}
