<?php
/**
 * Cart / mini-cart / checkout price hiding (classic surfaces). The Store API cart
 * endpoint is handled by StoreApiHider; this covers the PHP-rendered cart.
 * With catalog mode on the cart is normally empty anyway — this engine protects
 * merchants who allow the cart but still hide prices.
 *
 * @package ErenLabs\PriceVeil
 */

namespace ErenLabs\PriceVeil\Engine;

use ErenLabs\PriceVeil\Support\Gate;

defined( 'ABSPATH' ) || exit;

final class CartHider {

	/** @var Gate */
	private $gate;

	public function __construct( Gate $gate ) {
		$this->gate = $gate;

		add_filter( 'woocommerce_cart_item_price', array( $this, 'label' ), 9999 );
		add_filter( 'woocommerce_cart_item_subtotal', array( $this, 'label' ), 9999 );
		add_filter( 'woocommerce_cart_subtotal', array( $this, 'label' ), 9999 );
		add_filter( 'woocommerce_cart_totals_order_total_html', array( $this, 'label' ), 9999 );
		add_filter( 'woocommerce_cart_contents_total', array( $this, 'label' ), 9999 );
		add_filter( 'woocommerce_widget_cart_item_quantity', array( $this, 'mini_cart_qty' ), 9999 );
	}

	/**
	 * @param string $html Price markup.
	 * @return string
	 */
	public function label( $html ) {
		return $this->gate->front_active() ? $this->gate->hidden_label_html() : $html;
	}

	/**
	 * Mini-cart line: strip the price amount span, keep the quantity.
	 *
	 * @param string $html Quantity markup ("2 × <span ...>price</span>").
	 * @return string
	 */
	public function mini_cart_qty( $html ) {
		if ( ! $this->gate->front_active() ) {
			return $html;
		}
		return preg_replace( '#<span class="woocommerce-Price-amount[^>]*>.*?</span>\s*</span>#s', $this->gate->hidden_label_html(), $html );
	}
}
