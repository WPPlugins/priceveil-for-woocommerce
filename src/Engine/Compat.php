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
		// Both pass the product third: ( price html, their own item, product ).
		add_filter( 'tinvwl_wishlist_item_price', array( $this, 'label' ), 9999, 3 );
		add_filter( 'yith_wcwl_item_formatted_price', array( $this, 'label' ), 9999, 3 );

		// CURCY – Multi Currency: blank converted price at source (covers JSON mode).
		add_filter( 'wmc_get_price', array( $this, 'blank' ), 9999 );
		add_filter( 'wmc_price_filter', array( $this, 'blank' ), 9999 );
	}

	/**
	 * A wishlist row, narrowed by the same rule every other engine applies: with
	 * one category hidden, the rest of the list keeps its prices.
	 *
	 * @param string           $html    Price markup.
	 * @param mixed            $item    The wishlist plugin's own item (unused).
	 * @param \WC_Product|null $product Product of the row; without one the price is hidden.
	 * @return string
	 */
	public function label( $html, $item = null, $product = null ) {
		if ( ! $this->gate->front_active() ) {
			return $html;
		}
		if ( $product instanceof \WC_Product ) {
			$parent = (int) $product->get_parent_id();
			if ( ! $this->gate->hides_price( $parent > 0 ? $parent : (int) $product->get_id() ) ) {
				return $html;
			}
		}
		return $this->gate->hidden_label_html();
	}

	/**
	 * CURCY converts a bare number and names no product, so it is blanked only
	 * when every price is hidden. Where targeting hides a part, blanking would
	 * also empty the products the shop sells openly — on their pages and in the
	 * cart's sums.
	 *
	 * @param mixed $value Numeric price.
	 * @return mixed
	 */
	public function blank( $value ) {
		return $this->gate->front_active() && 'all' === $this->gate->hidden_scope()['mode'] ? '' : $value;
	}
}
