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
	/**
	 * The product id behind a resolved GraphQL source, or 0 when there is none.
	 *
	 * WooGraphQL's model exposes databaseId and ID; a plain object or a
	 * WC_Product is accepted too, so this does not depend on WPGraphQL's classes
	 * being loaded (they are absent on a shop that never installed it, and this
	 * file is written to be harmless there).
	 *
	 * @param mixed $source Resolved field source.
	 */
	private static function source_id( $source ): int {
		if ( ! is_object( $source ) ) {
			return 0;
		}
		foreach ( array( 'databaseId', 'ID', 'id' ) as $qg_prop ) {
			if ( isset( $source->$qg_prop ) && (int) $source->$qg_prop > 0 ) {
				return (int) $source->$qg_prop;
			}
		}
		if ( method_exists( $source, 'get_id' ) ) {
			return (int) $source->get_id();
		}
		return 0;
	}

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
		// Narrow per product, like every other price surface. Rule targeting
		// rides entirely on Gate::hides_product(), and the two machine-readable
		// siblings ask it in one line; this one never did, so a merchant who
		// targeted a single category got a headless storefront with no prices on
		// the whole catalogue while REST and the Store API returned the real ones
		// for everything outside it.
		$qg_id = self::source_id( $source );
		if ( $qg_id > 0 ) {
			$qg_parent = (int) wp_get_post_parent_id( $qg_id );
			if ( ! $this->gate->hides_product( $qg_parent > 0 ? $qg_parent : $qg_id ) ) {
				return $result;
			}
		}
		// No id to decide on: blank it. LegacyRestHider makes the same
		// fail-closed choice on a payload with no id, and withholding is the safe
		// direction for a feature whose job is withholding.
		return '';
	}
}
