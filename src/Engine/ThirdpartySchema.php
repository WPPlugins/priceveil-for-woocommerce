<?php
/**
 * Third-party SEO schema — detection + best-effort price neutralization. SEO plugins
 * emit their OWN product Offer schema, bypassing WooCommerce core filters. Where a
 * clean filter exists (Rank Math, Yoast, AIOSEO, SASWP) we strip price/offers; the
 * Health scanner reports detected sources that we cannot strip automatically.
 *
 * @package ErenLabs\PriceVeil
 */

namespace ErenLabs\PriceVeil\Engine;

use ErenLabs\PriceVeil\Support\Gate;

defined( 'ABSPATH' ) || exit;

final class ThirdpartySchema {

	/** @var Gate */
	private $gate;

	public function __construct( Gate $gate ) {
		$this->gate = $gate;
		add_filter( 'rank_math/snippet/rich_snippet_product_entity', array( $this, 'rankmath_strip' ), 9999 );
		add_filter( 'wpseo_schema_graph', array( $this, 'yoast_strip' ), 9999 );
		add_filter( 'aioseo_schema_output', array( $this, 'aioseo_strip' ), 9999 );
		add_filter( 'saswp_modify_product_schema_output', array( $this, 'saswp_strip' ), 9999 );
	}

	/**
	 * Should these callbacks strip on THIS page?
	 *
	 * front_active() answers the global question; targeting can narrow hiding to
	 * a few categories, and every price surface narrows itself with
	 * Gate::hides_product(). WooCommerce's own structured data already does --
	 * these third-party callbacks kept the old shape and asked only the global
	 * one, so a product the shop sells normally rendered its real price on the
	 * page while its schema carried no offers at all.
	 *
	 * The filters fire while a page is rendered, so the product in context is
	 * the queried object. On anything that is not a single product -- a shop or
	 * category archive -- the offers are still stripped, which is the same
	 * fail-closed choice the other engines make when they cannot identify the
	 * product.
	 */
	private function strips_here(): bool {
		if ( ! $this->gate->front_active() ) {
			return false;
		}
		$qg_id = (int) get_queried_object_id();
		if ( $qg_id <= 0 || 'product' !== get_post_type( $qg_id ) ) {
			return true;
		}
		return $this->gate->hides_product( $qg_id );
	}

	/**
	 * @param array $entity Rank Math product entity.
	 * @return array
	 */
	public function rankmath_strip( $entity ) {
		if ( $this->strips_here() && is_array( $entity ) ) {
			unset( $entity['offers'], $entity['priceSpecification'] );
		}
		return $entity;
	}

	/**
	 * @param array $graph Yoast schema graph.
	 * @return array
	 */
	public function yoast_strip( $graph ) {
		if ( ! $this->strips_here() || ! is_array( $graph ) ) {
			return $graph;
		}
		foreach ( $graph as $i => $piece ) {
			if ( ! is_array( $piece ) ) {
				continue;
			}
			$types = (array) ( $piece['@type'] ?? '' );
			if ( array_intersect( array( 'Offer', 'AggregateOffer' ), $types ) ) {
				unset( $graph[ $i ] );
				continue;
			}
			if ( in_array( 'Product', $types, true ) ) {
				unset( $graph[ $i ]['offers'] );
			}
		}
		return array_values( $graph );
	}

	/**
	 * AIOSEO emits the same graph shape as Yoast.
	 *
	 * @param array $graph AIOSEO schema graph.
	 * @return array
	 */
	public function aioseo_strip( $graph ) {
		return $this->yoast_strip( $graph );
	}

	/**
	 * @param array $schema SASWP product schema.
	 * @return array
	 */
	public function saswp_strip( $schema ) {
		if ( $this->strips_here() && is_array( $schema ) ) {
			unset( $schema['offers'], $schema['priceSpecification'] );
		}
		return $schema;
	}

	/**
	 * Which third-party schema sources are active (for the Health scanner warning).
	 *
	 * @return string[]
	 */
	public static function detect(): array {
		$found = array();
		$map   = array(
			'Rank Math'                       => array(
				'class' => 'RankMath',
				'const' => 'RANK_MATH_VERSION',
			),
			'Yoast SEO'                       => array( 'const' => 'WPSEO_VERSION' ),
			'Yoast WooCommerce SEO'           => array( 'const' => 'WPSEO_WOO_VERSION' ),
			'All in One SEO'                  => array( 'const' => 'AIOSEO_VERSION' ),
			'Schema Pro'                      => array( 'class' => 'BSF_AIOSRS_Pro' ),
			'SEOPress'                        => array( 'const' => 'SEOPRESS_VERSION' ),
			'Schema & Structured Data for WP' => array(
				'const' => 'SASWP_VERSION',
				'class' => 'saswp_output_service',
			),
			'The SEO Framework'               => array( 'const' => 'THE_SEO_FRAMEWORK_VERSION' ),
			'Slim SEO'                        => array( 'const' => 'SLIM_SEO_VER' ),
		);
		foreach ( $map as $name => $sig ) {
			$hit = ( ! empty( $sig['const'] ) && defined( $sig['const'] ) ) || ( ! empty( $sig['class'] ) && class_exists( $sig['class'] ) );
			if ( $hit ) {
				$found[] = $name;
			}
		}
		return $found;
	}
}
