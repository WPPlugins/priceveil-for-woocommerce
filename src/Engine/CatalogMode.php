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
		add_action( 'woocommerce_single_product_summary', array( $this, 'guard_product_type' ), 1 );
		// That covers CLASSIC themes, which reach the form through the summary
		// action. A block theme does not: the add-to-cart-form block calls
		// do_action( 'woocommerce_' . $type . '_add_to_cart' ) itself
		// (Blocks/BlockTypes/AddToCartForm.php:224), so removing the summary
		// callback never runs. Measured on a hidden variable product with catalog
		// mode on and is_purchasable already false: the classic path rendered
		// nothing, the block path rendered the whole variations_form with a
		// single_add_to_cart_button in it.
		foreach ( array( 'simple', 'variable', 'grouped', 'external' ) as $type ) {
			$this->guard_type( $type );
		}
		// ...and every type another plugin has registered by the time WordPress is
		// up. The block path above asks for the type action directly, so a type
		// first met on a product page (guard_product_type) would be too late there.
		add_action( 'init', array( $this, 'guard_registered_types' ), 99 );
		add_filter( 'render_block_woocommerce/product-button', array( $this, 'drop_form_button' ), 9999, 3 );
	}

	/**
	 * The newer add-to-cart form is built from blocks and has a button block of
	 * its own. WooCommerce leaves that button out for a product that cannot be
	 * bought, but never asks the question for a grouped product: a hidden set
	 * listed its items with "Request a quote" and ended in "Add to cart".
	 *
	 * @param mixed $html     Rendered button block.
	 * @param mixed $block    Parsed block (unused).
	 * @param mixed $instance Block instance, which knows the product and the form.
	 * @return mixed
	 */
	public function drop_form_button( $html, $block = array(), $instance = null ) {
		$context = $instance instanceof \WP_Block ? (array) $instance->context : array();
		if ( empty( $context['woocommerce/isDescendantOfAddToCartWithOptions'] ) || ! $this->gate->catalog_active() ) {
			return $html;
		}
		$product = ! empty( $context['postId'] ) ? wc_get_product( (int) $context['postId'] ) : ( $GLOBALS['product'] ?? null );
		if ( ! $product instanceof \WC_Product ) {
			return $html;
		}
		$parent = (int) $product->get_parent_id();
		return $this->gate->hides_product( $parent > 0 ? $parent : (int) $product->get_id() ) ? '' : $html;
	}

	public function guard_registered_types(): void {
		if ( ! function_exists( 'wc_get_product_types' ) ) {
			return;
		}
		foreach ( array_keys( (array) wc_get_product_types() ) as $type ) {
			$this->guard_type( (string) $type );
		}
	}

	/**
	 * Buffer the add-to-cart output of one product type (once per type).
	 *
	 * @param string $type Product type slug.
	 */
	private function guard_type( string $type ): void {
		$hook = 'woocommerce_' . $type . '_add_to_cart';
		if ( '' !== $type && false === has_action( $hook, array( $this, 'open_buffer' ) ) ) {
			add_action( $hook, array( $this, 'open_buffer' ), 1 );
		}
	}

	/**
	 * Swallow the type-specific add-to-cart output for a hidden product, whichever
	 * template layer asked for it.
	 *
	 * Buffered rather than unhooked. remove_action() would have taken the renderer
	 * out of the GLOBAL registry, so the first hidden product in a request would
	 * silently kill the add-to-cart form of every product rendered after it --
	 * including the ones this shop still sells. The buffer is scoped to this one
	 * do_action run and leaves the hooks exactly as it found them.
	 */
	public function open_buffer(): void {
		if ( ! $this->gate->catalog_active() ) {
			return;
		}
		$product = isset( $GLOBALS['product'] ) && $GLOBALS['product'] instanceof \WC_Product
			? $GLOBALS['product']
			: wc_get_product( get_the_ID() );
		if ( ! $product instanceof \WC_Product ) {
			return;
		}
		$parent = (int) $product->get_parent_id();
		if ( ! $this->gate->hides_product( $parent > 0 ? $parent : (int) $product->get_id() ) ) {
			return;
		}
		ob_start();
		// WP_Hook re-sorts a running iteration, so a callback added here at a later
		// priority still runs in this same pass.
		add_action( (string) current_action(), array( $this, 'discard_buffer' ), PHP_INT_MAX );
	}

	/** Close the buffer opened by open_buffer() and throw its contents away. */
	public function discard_buffer(): void {
		ob_end_clean();
		remove_action( (string) current_action(), array( $this, 'discard_buffer' ), PHP_INT_MAX );
	}

	/**
	 * Make sure the product about to be rendered is covered, whatever its type.
	 *
	 * The four core types are guarded from the start; a type another plugin
	 * registers (a bundle, a subscription) fires its own
	 * woocommerce_{type}_add_to_cart, which nothing here was listening to.
	 *
	 * This used to do something else: it took WooCommerce's add-to-cart template
	 * off the summary hook with remove_action(). open_buffer() says why that is
	 * wrong — the removal is GLOBAL, so the first hidden product rendered in a
	 * request took the add-to-cart form away from every product rendered after
	 * it, the ones this shop still sells included — and it had been made
	 * redundant by the buffer, which swallows the same output for this product
	 * alone. It stayed behind as the one copy that never got the fix.
	 */
	public function guard_product_type(): void {
		if ( ! $this->gate->catalog_active() ) {
			return;
		}
		$product = isset( $GLOBALS['product'] ) && $GLOBALS['product'] instanceof \WC_Product
			? $GLOBALS['product']
			: wc_get_product( get_the_ID() );
		if ( $product instanceof \WC_Product ) {
			$this->guard_type( (string) $product->get_type() );
		}
	}

	/**
	 * @param bool             $purchasable Whether the product can be bought.
	 * @param \WC_Product|null $product     Product being decided.
	 * @return bool
	 */
	public function not_purchasable( $purchasable, $product = null ) {
		// The shop's own tools on wc/v3 see real prices (Gate::legacy_rest_active()),
		// and with them the product's own answer: told "not for sale", the phone
		// app and the till leave out every product of the catalogue.
		if ( ! $this->gate->catalog_active() || PriceQuery::serves_staff_rest() ) {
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
