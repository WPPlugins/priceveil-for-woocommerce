<?php
/**
 * Catalog mode — remove the ability to buy while in quote mode.
 *
 * woocommerce_is_purchasable => false is the strongest lever: it removes the
 * add-to-cart button in classic + block templates AND flips the Store API
 * is_purchasable field, so the cart/add-item write endpoint rejects the product
 * with a 400 — the API cannot be used as a side door around the missing button.
 *
 * @package ErenLabs\PriceVeil
 */

namespace ErenLabs\PriceVeil\Engine;

use ErenLabs\PriceVeil\Support\Gate;

defined( 'ABSPATH' ) || exit;

final class CatalogMode {

	/** @var Gate */
	private $gate;

	public function __construct( Gate $gate ) {
		$this->gate = $gate;
		add_filter( 'woocommerce_is_purchasable', array( $this, 'not_purchasable' ), 9999, 2 );
		add_filter( 'woocommerce_variation_is_purchasable', array( $this, 'not_purchasable' ), 9999, 2 );
		add_filter( 'woocommerce_loop_add_to_cart_link', array( $this, 'loop_link' ), 9999, 2 );
		// is_purchasable=false hides the button on SIMPLE products, but WooCommerce
		// still renders the variations form + add-to-cart for VARIABLE products.
		// Drop the whole single add-to-cart template on hidden products so no "add
		// to cart" survives — the quote form/basket take its place.
		add_action( 'woocommerce_single_product_summary', array( $this, 'strip_add_to_cart' ), 1 );
	}

	/**
	 * Remove the single-product add-to-cart template for a hidden product while
	 * catalog mode is on (runs before the priority-30 add-to-cart callback).
	 */
	public function strip_add_to_cart(): void {
		if ( ! $this->gate->catalog_active() ) {
			return;
		}
		$product = wc_get_product( get_the_ID() );
		if ( ! $product instanceof \WC_Product || ! $this->gate->hides_product( (int) $product->get_id() ) ) {
			return;
		}
		remove_action( 'woocommerce_single_product_summary', 'woocommerce_template_single_add_to_cart', 30 );
	}

	/**
	 * @param bool             $purchasable Whether the product can be bought.
	 * @param \WC_Product|null $product     Product being decided.
	 * @return bool
	 */
	public function not_purchasable( $purchasable, $product = null ) {
		if ( ! $this->gate->catalog_active() ) {
			return $purchasable;
		}
		if ( $product instanceof \WC_Product ) {
			$parent = (int) $product->get_parent_id();
			$id     = $parent > 0 ? $parent : (int) $product->get_id();
			if ( ! $this->gate->hides_product( $id ) ) {
				return $purchasable;
			}
		}
		return false;
	}

	/**
	 * Replace the loop add-to-cart button with a link to the product page,
	 * where the quote form lives.
	 *
	 * @param string           $html    Button markup.
	 * @param \WC_Product|null $product Product.
	 * @return string
	 */
	public function loop_link( $html, $product = null ) {
		if ( ! $this->gate->catalog_active() || is_admin() ) {
			return $html;
		}
		if ( $product && ! $this->gate->hides_product( (int) $product->get_id() ) ) {
			return $html;
		}
		$url = $product ? get_permalink( $product->get_id() ) : '#';
		return sprintf(
			'<a href="%s" class="button qg-quote-button">%s</a>',
			esc_url( $url ),
			esc_html( $this->gate->quote_button_label() )
		);
	}
}
