<?php
/**
 * Legacy REST API (wc/v3, wc/v2) price hiding. Auth-gated (consumer key), so not an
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
			if ( ! $this->gate->hides_product( $parent > 0 ? $parent : (int) $data['id'] ) ) {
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
