<?php
/**
 * Engine A — front-end + structured-data price hiding.
 *
 * Covers the server-rendered surfaces:
 *  - price_html on single / loop / related / grouped (woocommerce_get_price_html)
 *  - variable range html (woocommerce_variable_price_html / _empty / _sale)
 *  - per-variation JSON blob (woocommerce_available_variation) + wc-ajax get_variation
 *  - core structured data offers (woocommerce_structured_data_product[_offer])
 *
 * Admin screens are never hidden. The Store API surface is handled by StoreApiHider.
 *
 * @package ErenLabs\PriceVeil
 */

namespace ErenLabs\PriceVeil\Engine;

use ErenLabs\PriceVeil\Support\Gate;

defined( 'ABSPATH' ) || exit;

final class PriceHider {

	/** @var Gate */
	private $gate;

	public function __construct( Gate $gate ) {
		$this->gate = $gate;

		add_filter( 'woocommerce_get_price_html', array( $this, 'hide_price_html' ), 9999, 2 );
		add_filter( 'woocommerce_grouped_price_html', array( $this, 'hide_price_html' ), 9999, 2 );

		add_filter( 'woocommerce_variable_price_html', array( $this, 'hide_price_html' ), 9999, 2 );
		add_filter( 'woocommerce_variable_empty_price_html', array( $this, 'hide_price_html' ), 9999, 2 );
		add_filter( 'woocommerce_variable_sale_price_html', array( $this, 'hide_price_html' ), 9999, 2 );

		add_filter( 'woocommerce_available_variation', array( $this, 'hide_variation' ), 9999, 2 );

		// The classic Price Filter widget prints the catalogue's cheapest and
		// dearest items -- the two most telling numbers about a price list this
		// plugin is hiding item by item. Core suppresses the widget entirely when
		// min and max come back equal (class-wc-widget-price-filter.php:115, and
		// it returns BEFORE widget_start(), so nothing is left on the page), so
		// flattening the range is the whole fix. The block "Filter by price" reads
		// the Store API instead, and StoreApiHider already nulls price_range
		// there.
		add_filter( 'woocommerce_price_filter_widget_min_amount', array( $this, 'flatten_filter_range' ), 9999 );
		add_filter( 'woocommerce_price_filter_widget_max_amount', array( $this, 'flatten_filter_range' ), 9999 );

		add_filter( 'woocommerce_structured_data_product_offer', array( $this, 'empty_offer' ), 9999, 2 );
		add_filter( 'woocommerce_structured_data_product', array( $this, 'strip_product_offers' ), 9999, 2 );
	}

	/**
	 * Collapse the price-filter range so core drops the widget.
	 *
	 * This one cannot narrow per product the way the other engines do: the
	 * filter is a catalogue-wide aggregate and the hook is handed no product.
	 * Core computes the range across every product in the result set, hidden
	 * ones included, so a narrowed rule could have its extremes read straight
	 * off the slider. The cost of collapsing it is a filter widget that a shop
	 * hiding every price has no use for; the cost of leaving it is the top and
	 * bottom of the price list.
	 *
	 * The one case in which the range stands: targeting hides PART of the
	 * catalogue, and PriceQuery has just had the widget work its range out over
	 * the priced products alone.
	 *
	 * @param mixed $amount Range end computed by core.
	 * @return mixed
	 */
	public function flatten_filter_range( $amount ) {
		if ( ! $this->gate->front_active() || 'none' === $this->gate->hidden_scope()['mode'] ) {
			return $amount;
		}
		return PriceQuery::widget_range_is_visible_only() ? $amount : 0;
	}

	/**
	 * @param string           $price_html Rendered price markup.
	 * @param \WC_Product|null $product    Product being rendered.
	 * @return string
	 */
	public function hide_price_html( $price_html, $product = null ) {
		if ( ! $this->gate->front_active() ) {
			return $price_html;
		}
		if ( $product instanceof \WC_Product && ! $this->gate->hides_product( $this->target_id( $product ) ) ) {
			return $price_html;
		}
		return $this->gate->hidden_label_html();
	}

	/** Rule targeting keys on the PARENT product for variations. */
	private function target_id( \WC_Product $product ): int {
		$parent = (int) $product->get_parent_id();
		return $parent > 0 ? $parent : (int) $product->get_id();
	}

	/**
	 * Blank the per-variation price payload — the NUMERIC fields, not just price_html,
	 * since those numbers are the real leak in the inline available_variations JSON.
	 *
	 * @param array                     $data    Variation payload.
	 * @param \WC_Product_Variable|null $product Parent product.
	 * @return array
	 */
	public function hide_variation( $data, $product = null ) {
		if ( ! $this->gate->front_active() ) {
			return $data;
		}
		if ( $product instanceof \WC_Product && ! $this->gate->hides_product( (int) $product->get_id() ) ) {
			return $data;
		}
		$data['display_price']         = '';
		$data['display_regular_price'] = '';
		$data['price_html']            = $this->gate->hidden_label_html();
		if ( $this->gate->catalog_active() ) {
			$data['is_purchasable']      = false;
			$data['variation_is_active'] = true;
		}
		return $data;
	}

	/**
	 * @param array $markup Offer node of the core JSON-LD.
	 * @return array
	 */
	public function empty_offer( $markup, $product = null ) {
		if ( ! $this->gate->front_active() ) {
			return $markup;
		}
		// Same narrowing every other engine applies. Without it, targeting that
		// hides ONE category stripped the offer node from the whole catalogue --
		// including products whose price is rendering normally on the page.
		if ( $product instanceof \WC_Product && ! $this->gate->hides_product( $this->target_id( $product ) ) ) {
			return $markup;
		}
		return array();
	}

	/**
	 * @param array $markup Product node of the core JSON-LD.
	 * @return array
	 */
	public function strip_product_offers( $markup, $product = null ) {
		if ( ! $this->gate->front_active() || ! is_array( $markup ) ) {
			return $markup;
		}
		if ( $product instanceof \WC_Product && ! $this->gate->hides_product( $this->target_id( $product ) ) ) {
			return $markup;
		}
		unset( $markup['offers'] );
		return $markup;
	}
}
