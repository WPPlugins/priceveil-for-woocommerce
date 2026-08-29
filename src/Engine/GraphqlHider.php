<?php
/**
 * GraphQL price hiding (WPGraphQL + WooGraphQL). WooGraphQL exposes product price
 * fields via POST /graphql to ANONYMOUS requests through wc_graphql_price() / raw
 * getters — NOT woocommerce_get_price_html — so we blank them at field resolution.
 * Harmless when WPGraphQL is absent (the filter never fires).
 *
 * @package ErenLabs\PriceVeil
 */

namespace ErenLabs\PriceVeil\Engine;

use ErenLabs\PriceVeil\Support\Gate;

defined( 'ABSPATH' ) || exit;

final class GraphqlHider {

	/** @var Gate */
	private $gate;

	/** @var string[] Price-bearing GraphQL field keys on product / variation types. */
	private static $price_fields = array(
		'price',
		'regularPrice',
		'salePrice',
		'rawPrice',
		'rawRegularPrice',
		'rawSalePrice',
		'priceHtml',
	);

	public function __construct( Gate $gate ) {
		$this->gate = $gate;
		add_filter( 'graphql_resolve_field', array( $this, 'blank_field' ), 9999, 7 );
	}

	/**
	 * @param mixed  $result    Resolved field value.
	 * @param mixed  $source    Source object (unused).
	 * @param array  $args      Field args (unused).
	 * @param mixed  $context   AppContext (unused).
	 * @param mixed  $info      ResolveInfo (unused).
	 * @param string $type_name GraphQL type name.
	 * @param string $field_key Field key.
	 * @return mixed
	 */
	public function blank_field( $result, $source, $args, $context, $info, $type_name, $field_key ) {
		if ( ! $this->gate->api_active() ) {
			return $result;
		}
		if ( ! in_array( $field_key, self::$price_fields, true ) ) {
			return $result;
		}
		if ( false === stripos( (string) $type_name, 'product' ) && false === stripos( (string) $type_name, 'variation' ) ) {
			return $result;
		}
		return '';
	}
}
