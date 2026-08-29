<?php
/**
 * Third-party compatibility filters (defense in depth). These hooks belong to
 * optional plugins; harmless no-ops when absent. They cover render paths that
 * bypass woocommerce_get_price_html (currency-switcher JSON mode, wishlist
 * price columns).
 *
 * @package ErenLabs\PriceVeil
 */

namespace ErenLabs\PriceVeil\Engine;

use ErenLabs\PriceVeil\Support\Gate;

defined( 'ABSPATH' ) || exit;

final class Compat {

	/** @var Gate */
	private $gate;

	public function __construct( Gate $gate ) {
		$this->gate = $gate;

		// Wishlist plugins (TI WooCommerce Wishlist / YITH Wishlist) item price column.
		add_filter( 'tinvwl_wishlist_item_price', array( $this, 'label' ), 9999 );
		add_filter( 'yith_wcwl_item_formatted_price', array( $this, 'label' ), 9999 );

		// CURCY – Multi Currency: blank converted price at source (covers JSON mode).
		add_filter( 'wmc_get_price', array( $this, 'blank' ), 9999 );
		add_filter( 'wmc_price_filter', array( $this, 'blank' ), 9999 );
	}

	/**
	 * @param string $html Price markup.
	 * @return string
	 */
	public function label( $html ) {
		return $this->gate->front_active() ? $this->gate->hidden_label_html() : $html;
	}

	/**
	 * @param mixed $value Numeric price.
	 * @return mixed
	 */
	public function blank( $value ) {
		return $this->gate->front_active() ? '' : $value;
	}
}
