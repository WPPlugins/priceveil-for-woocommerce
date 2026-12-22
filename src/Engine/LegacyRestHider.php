<?php
/**
 * Legacy REST API (wc/v3, wc/v2, wc/v1, wc-analytics) price hiding. Auth-gated (consumer key), so not an
 * anonymous leak — but a read-scoped key handed to a third-party service would
 * otherwise expose prices. Uses the clean, SUPPORTED
 * woocommerce_rest_prepare_product_object filter.
 *
 * The shop's own staff and tools are not that third party: Gate::legacy_rest_active()
 * leaves a caller who may edit products with real prices.
 *
 * @package ErenLabs\PriceVeil
 */

namespace ErenLabs\PriceVeil\Engine;

use ErenLabs\PriceVeil\Support\Gate;

defined( 'ABSPATH' ) || exit;

final class LegacyRestHider {

	/** @var Gate */
	private $gate;

	public function __construct( Gate $gate ) {
		$this->gate = $gate;
		add_filter( 'woocommerce_rest_prepare_product_object', array( $this, 'blank' ), 9999 );
		add_filter( 'woocommerce_rest_prepare_product_variation_object', array( $this, 'blank' ), 9999 );
		// wc/v1 is still served, under a filter name of its own.
		add_filter( 'woocommerce_rest_prepare_product', array( $this, 'blank' ), 9999 );
		// The product reports of WooCommerce Analytics accept the same keys and
		// carry each product's price beside its sales (extended_info).
		add_filter( 'woocommerce_rest_prepare_report_products', array( $this, 'blank_report' ), 9999 );
		add_filter( 'woocommerce_rest_prepare_report_variations', array( $this, 'blank_report' ), 9999 );
	}

	/**
	 * One row of a product report: { product_id, items_sold, ..., extended_info }.
	 *
	 * @param mixed $response Report row.
	 * @return mixed
	 */
	public function blank_report( $response ) {
		if ( ! $this->gate->legacy_rest_active() || ! is_object( $response ) || ! method_exists( $response, 'get_data' ) ) {
			return $response;
		}
		$data = $response->get_data();
		if ( ! is_array( $data ) || ! is_array( $data['extended_info'] ?? null ) || ! array_key_exists( 'price', $data['extended_info'] ) ) {
			return $response;
		}
		$id = (int) ( $data['product_id'] ?? 0 );
		if ( $id <= 0 || $this->gate->hides_price( $id ) ) {
			$data['extended_info']['price'] = '';
			$response->set_data( $data );
		}
		return $response;
	}

	/**
	 * @param \WP_REST_Response $response Product response.
	 * @return \WP_REST_Response
	 */
	public function blank( $response ) {
		if ( ! $this->gate->legacy_rest_active() || ! is_object( $response ) || ! method_exists( $response, 'get_data' ) ) {
			return $response;
		}
		$data = $response->get_data();
		if ( ! is_array( $data ) ) {
			return $response;
		}
		if ( isset( $data['id'] ) ) {
			$parent = isset( $data['parent_id'] ) ? (int) $data['parent_id'] : 0;
			if ( ! $this->gate->hides_price( $parent > 0 ? $parent : (int) $data['id'] ) ) {
				return $response;
			}
		}
		foreach ( array( 'price', 'regular_price', 'sale_price', 'price_html', 'min_price', 'max_price' ) as $field ) {
			if ( array_key_exists( $field, $data ) ) {
				$data[ $field ] = '';
			}
		}
		if ( isset( $data['variations'] ) && is_array( $data['variations'] ) ) {
			foreach ( $data['variations'] as $i => $v ) {
				if ( is_array( $v ) ) {
					foreach ( array( 'price', 'regular_price', 'sale_price', 'price_html' ) as $field ) {
						if ( array_key_exists( $field, $v ) ) {
							$data['variations'][ $i ][ $field ] = '';
						}
					}
				}
			}
		}
		$response->set_data( $data );
		return $response;
	}
}
