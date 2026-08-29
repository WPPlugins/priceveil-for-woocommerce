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

		add_filter( 'woocommerce_structured_data_product_offer', array( $this, 'empty_offer' ), 9999 );
		add_filter( 'woocommerce_structured_data_product', array( $this, 'strip_product_offers' ), 9999 );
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
	public function empty_offer( $markup ) {
		return $this->gate->front_active() ? array() : $markup;
	}

	/**
	 * @param array $markup Product node of the core JSON-LD.
	 * @return array
	 */
	public function strip_product_offers( $markup ) {
		if ( $this->gate->front_active() && is_array( $markup ) ) {
			unset( $markup['offers'] );
		}
		return $markup;
	}
}
