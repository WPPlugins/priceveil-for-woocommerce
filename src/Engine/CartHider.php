<?php
/**
 * Cart / mini-cart / checkout price hiding (classic surfaces). The Store API cart
 * endpoint is handled by StoreApiHider; this covers the PHP-rendered cart.
 * With catalog mode on the cart is normally empty anyway — this engine protects
 * merchants who allow the cart but still hide prices.
 *
 * @package ErenLabs\PriceVeil
 */

namespace ErenLabs\PriceVeil\Engine;

use ErenLabs\PriceVeil\Support\Gate;

defined( 'ABSPATH' ) || exit;

final class CartHider {

	/** @var Gate */
	private $gate;

	public function __construct( Gate $gate ) {
		$this->gate = $gate;

		// PER-LINE surfaces know which product they are printing: core passes
		// ( $html, $cart_item, $cart_item_key ) at every call site (cart.php:137
		// and :169, mini-cart.php:52 and :81, review-order.php:53). Registered
		// with one argument these threw that away and hid EVERY line, so a shop
		// targeting one wholesale category found its ordinary products priceless
		// in the cart as well.
		add_filter( 'woocommerce_cart_item_price', array( $this, 'line_label' ), 9999, 2 );
		add_filter( 'woocommerce_cart_item_subtotal', array( $this, 'line_label' ), 9999, 2 );
		add_filter( 'woocommerce_widget_cart_item_quantity', array( $this, 'mini_cart_qty' ), 9999, 2 );
		// AGGREGATE surfaces cannot narrow per product -- one number covers the
		// whole cart. They hide when the cart holds at least one hidden line,
		// because a visible total minus the visible lines is the hidden price.
		add_filter( 'woocommerce_cart_subtotal', array( $this, 'label' ), 9999 );
		add_filter( 'woocommerce_cart_totals_order_total_html', array( $this, 'label' ), 9999 );
		add_filter( 'woocommerce_cart_contents_total', array( $this, 'label' ), 9999 );
		// DERIVED rows are the same money by another name. A 20% tax row, or a
		// percentage coupon's discount, divides straight back into the subtotal
		// this engine just hid -- so they follow the same rule as the totals.
		// Note which coupon hook: filtering woocommerce_coupon_discount_amount_html
		// blanks the amount BEFORE core builds the row around it, so the
		// [Remove] link survives; filtering woocommerce_cart_totals_coupon_html
		// would have taken the link with it (wc-cart-functions.php:319 and :323).
		add_filter( 'woocommerce_cart_totals_taxes_total_html', array( $this, 'label' ), 9999 );
		add_filter( 'woocommerce_cart_totals_fee_html', array( $this, 'label' ), 9999 );
		add_filter( 'woocommerce_coupon_discount_amount_html', array( $this, 'label' ), 9999 );
		// The itemized tax display prints $tax->formatted_amount straight from the
		// template with no filter of its own (cart-totals.php:80), so that branch
		// has to be blanked at the source.
		add_filter( 'woocommerce_cart_tax_totals', array( $this, 'blank_tax_totals' ), 9999 );
		// The Mini-Cart block works its amount out for itself. Its drawer is made
		// while the block is, and filled in before the block is handed out, so the
		// part of the drawer that prints the amount is a moment of its own.
		add_filter( 'render_block_woocommerce/mini-cart-footer-block', array( $this, 'mini_cart_block' ), 9999 );
		add_filter( 'render_block_woocommerce/mini-cart', array( $this, 'mini_cart_block' ), 9999 );
	}

	/**
	 * The Mini-Cart block writes the cart's subtotal into the page four times: the
	 * amount beside the icon, the button's name for screen readers, the foot of
	 * the drawer, and the state its script starts from. None passes a price filter.
	 *
	 * The state is emptied here, before WordPress fills the markup from it, and
	 * the button is named by its item count alone — also in the template the
	 * script renames it from, which would otherwise end in "Total price of".
	 *
	 * @param mixed $html Rendered block.
	 * @return mixed
	 */
	public function mini_cart_block( $html ) {
		// On the cart and checkout pages the block prints a placeholder without
		// amounts, and its script does not run.
		$live = false !== strpos( (string) $html, 'data-wp-interactive="woocommerce/mini-cart"' )
			|| false !== strpos( (string) $html, 'woocommerce/mini-cart::state.formattedSubtotal' );
		if ( ! $live || ! $this->gate->front_active() || ! $this->cart_has_hidden() ) {
			return $html;
		}
		// WordPress 6.5. The block has carried this state only since it needed that
		// version, so on an older one there is nothing to empty.
		$state  = 'wp_interactivity_state';
		$config = 'wp_interactivity_config';
		if ( ! function_exists( $state ) || ! function_exists( $config ) ) {
			return $html;
		}
		/* translators: %d: number of items in the cart */
		$label = __( 'Number of items in the cart: %d', 'priceveil-for-woocommerce' );
		$state(
			'woocommerce/mini-cart',
			array(
				'formattedSubtotal' => '',
				'buttonAriaLabel'   => sprintf( $label, WC()->cart ? (int) WC()->cart->get_cart_contents_count() : 0 ),
			)
		);
		$config( 'woocommerce/mini-cart', array( 'buttonAriaLabelTemplate' => $label ) );
		return $html;
	}

	/**
	 * @param string $html Price markup.
	 * @return string
	 */
	public function label( $html ) {
		if ( ! $this->gate->front_active() ) {
			return $html;
		}
		return $this->cart_has_hidden() ? $this->gate->hidden_label_html() : $html;
	}

	/**
	 * Itemized tax rows, whose amounts the cart template prints unfiltered.
	 *
	 * @param mixed $totals Tax total objects keyed by rate code.
	 * @return mixed
	 */
	public function blank_tax_totals( $totals ) {
		if ( ! is_array( $totals ) || ! $this->gate->front_active() || ! $this->cart_has_hidden() ) {
			return $totals;
		}
		foreach ( $totals as $code => $tax ) {
			if ( ! is_object( $tax ) || ! property_exists( $tax, 'formatted_amount' ) ) {
				continue;
			}
			// Clone: these objects can be handed out again, and the merchant's own
			// screens must not inherit a blanked amount.
			$row                   = clone $tax;
			$row->formatted_amount = $this->gate->hidden_label_html();
			$totals[ $code ]       = $row;
		}
		return $totals;
	}

	/**
	 * A single cart line, narrowed by the same rule every other engine applies.
	 *
	 * @param string     $html      Price markup.
	 * @param array|null $cart_item Cart line, when the caller passes one.
	 * @return string
	 */
	public function line_label( $html, $cart_item = null ) {
		if ( ! $this->gate->front_active() ) {
			return $html;
		}
		return $this->hides_line( $cart_item ) ? $this->gate->hidden_label_html() : $html;
	}

	/**
	 * Whether this cart line's price is hidden. A caller that passes no line at
	 * all gets the safe answer -- never open a hole to be tidy.
	 *
	 * @param mixed $cart_item Cart line.
	 */
	private function hides_line( $cart_item ): bool {
		if ( ! is_array( $cart_item ) ) {
			return true;
		}
		$product = $cart_item['data'] ?? null;
		if ( $product instanceof \WC_Product ) {
			$parent = (int) $product->get_parent_id();
			return $this->gate->hides_product( $parent > 0 ? $parent : (int) $product->get_id() );
		}
		$id = (int) ( $cart_item['product_id'] ?? 0 );
		return $id > 0 ? $this->gate->hides_product( $id ) : true;
	}

	/**
	 * Whether the cart holds at least one hidden line. When the cart cannot be
	 * read -- no WC()->cart in this request -- we cannot prove every line is
	 * visible, so we answer the safe way.
	 */
	private function cart_has_hidden(): bool {
		$cart = ( function_exists( 'WC' ) && WC() ) ? WC()->cart : null;
		if ( ! $cart instanceof \WC_Cart ) {
			return true;
		}
		$lines = $cart->get_cart_contents();
		if ( empty( $lines ) ) {
			// A readable and provably EMPTY cart hides nothing: there is no line
			// whose price a total could give away. Answering "hidden" here put
			// "Price on request" where the cart total goes in the header of EVERY
			// page for every visitor who had not added anything -- measured in a
			// browser on the test shop, cart count 0 and the header reading
			// "CART / PRICE ON REQUEST". That is over-hiding, the same shape this
			// class was already fixed for. The unreadable case above keeps the
			// safe default and must: there we cannot prove the cart is empty.
			return false;
		}
		foreach ( $lines as $line ) {
			if ( $this->hides_line( $line ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Mini-cart line: strip the price amount span, keep the quantity.
	 *
	 * @param string $html Quantity markup ("2 × <span ...>price</span>").
	 * @param array|null $cart_item Cart line.
	 * @return string
	 */
	public function mini_cart_qty( $html, $cart_item = null ) {
		if ( ! $this->gate->front_active() || ! $this->hides_line( $cart_item ) ) {
			return $html;
		}
		return preg_replace( '#<span class="woocommerce-Price-amount[^>]*>.*?</span>\s*</span>#s', $this->gate->hidden_label_html(), $html );
	}
}
