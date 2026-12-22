<?php
/**
 * THE CRUX — Store API price hiding.
 *
 * WooCommerce exposes NUMERIC price fields (prices.price / regular_price /
 * sale_price / price_range, minor units) + price_html in the Store API. Block
 * themes render from this JSON client-side, so blanking price_html in PHP is not
 * enough — the raw numbers must be removed from the response. There is no supported
 * filter; the only working interception points are the late response filters
 * rest_request_after_callbacks + woocommerce_hydration_request_after_callbacks
 * (WooCommerce discourages this — covered by the `wp priceveil selftest`
 * regression guard, which must be re-run after every WooCommerce update).
 *
 * The response `prices` node + product items arrive as stdClass OBJECTS, not arrays,
 * so blanking handles both shapes (array-only silently misses the numbers).
 *
 * @package ErenLabs\PriceVeil
 */

namespace ErenLabs\PriceVeil\Engine;

use ErenLabs\PriceVeil\Support\Gate;

defined( 'ABSPATH' ) || exit;

final class StoreApiHider {

	/** @var Gate */
	private $gate;

	/** @var int Nodes blanked this request (read by the Health scanner). */
	public static $blanked = 0;

	/** @var string[] */
	private static $price_fields = array( 'price', 'regular_price', 'sale_price' );

	public function __construct( Gate $gate ) {
		$this->gate = $gate;
		add_filter( 'rest_request_after_callbacks', array( $this, 'filter_response' ), 100, 3 );
		add_filter( 'woocommerce_hydration_request_after_callbacks', array( $this, 'filter_response' ), 100, 3 );
	}

	/**
	 * @param \WP_REST_Response|\WP_Error $response Dispatched response.
	 * @param array                       $handler  Route handler (unused).
	 * @param \WP_REST_Request            $request  Original request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function filter_response( $response, $handler, $request ) {
		if ( ! ( $request instanceof \WP_REST_Request ) ) {
			return $response;
		}
		$route = $request->get_route();
		// /order/{id} is a customer's own order, so it follows the quote-order
		// rule the emails and My Account follow (EmailHider), not the visitor
		// audience: a quote nobody has priced yet stays unpriced on every view.
		if ( preg_match( '#^/wc/store(?:/v\d+)?/order/(\d+)#', $route, $m ) ) {
			return $this->filter_order( $response, (int) $m[1] );
		}
		if ( ! $this->gate->api_active() ) {
			return $response;
		}
		if ( 0 === strpos( $route, '/wc/ucp/' ) ) {
			return $this->filter_ucp( $response );
		}
		if ( false === strpos( $route, '/wc/store/' ) ) {
			return $response;
		}
		$is_products = false !== strpos( $route, '/products' );
		$is_cart     = false !== strpos( $route, '/cart' );
		// Saved lists (wishlist, saved for later): each row is a product with a
		// live `prices` node read straight off the product, in a route of its own
		// that the two tests above never matched.
		$is_lists = false !== strpos( $route, '/shopper-lists' );
		// The checkout route answers with the customer's cart inside it
		// (`__experimentalCart`), which the Checkout block reads — every line and
		// total of it, priced, in a route that is neither /cart nor /products.
		$is_checkout = (bool) preg_match( '#/checkout(/|$)#', $route );
		if ( ! $is_products && ! $is_cart && ! $is_lists && ! $is_checkout ) {
			return $response;
		}
		if ( ! is_object( $response ) || ! method_exists( $response, 'get_data' ) ) {
			return $response;
		}

		$data = $response->get_data();

		if ( $this->has_member( $data, 'code' ) && $this->has_member( $data, 'data' ) ) {
			$data = $this->blank_refusal( $data );
		} elseif ( $is_checkout ) {
			$data = $this->blank_carried_carts( $data );
		} elseif ( preg_match( '#/cart/coupons(/|$)#', $route ) ) {
			$data = $this->blank_coupons( $data );
		} elseif ( $is_lists ) {
			$data = $this->blank_nested( $data, 0 );
		} elseif ( $is_cart && $this->has_member( $data, 'items' ) ) {
			$data = $this->blank_cart( $data );
		} elseif ( $this->is_product_node( $data ) ) {
			$data = $this->blank_product( $data );
		} elseif ( $this->has_member( $data, 'price_range' ) && ! $this->is_product_node( $data ) ) {
			$data = $this->blank_collection_data( $data );
		} elseif ( is_array( $data ) ) {
			foreach ( $data as $key => $item ) {
				if ( $this->is_product_node( $item ) ) {
					$data[ $key ] = $this->blank_product( $item );
				}
			}
		}

		$response->set_data( $data );
		return $response;
	}

	/**
	 * Blank every cart a response carries as one of its members. A cart is
	 * recognised by what it is — a node with `items` and `totals` — not by the
	 * name of the member holding it, which WooCommerce still calls experimental.
	 *
	 * @param mixed $data Response data.
	 * @return mixed
	 */
	private function blank_carried_carts( $data ) {
		if ( ! is_array( $data ) && ! is_object( $data ) ) {
			return $data;
		}
		foreach ( $data as $key => $member ) {
			if ( ( is_array( $member ) || is_object( $member ) ) && $this->has_member( $member, 'items' ) && $this->has_member( $member, 'totals' ) ) {
				$this->set_member( $data, $key, $this->blank_cart( $member ) );
			}
		}
		return $data;
	}

	/**
	 * Blank a refusal. When a cart or checkout request is turned down because the
	 * cart changed, WooCommerce sends the whole cart along inside the error — and
	 * a checkout sent with too low an "expected_total" is told the real one, in
	 * figures and in the message.
	 *
	 * @param mixed $data Error body: { code, message, data }.
	 * @return mixed
	 */
	private function blank_refusal( $data ) {
		$detail = $this->blank_carried_carts( $this->get_member( $data, 'data' ) );
		if ( $this->has_member( $detail, 'actual_total' ) && $this->cart_hides_a_line() ) {
			$this->set_member( $detail, 'actual_total', '' );
			$this->set_member( $data, 'message', __( 'The order total changed while you were checking out. Please review your order and place it again.', 'priceveil-for-woocommerce' ) );
		}
		$this->set_member( $data, 'data', $detail );
		return $data;
	}

	/**
	 * WooCommerce's catalogue, cart and checkout for AI assistants (UCP, WooCommerce
	 * 11.4). They are public like the Store API, but build their answers from the
	 * product itself, so nothing above has blanked them: products carry their
	 * amounts in price nodes of their own, a cart in its lines, totals and coupons.
	 *
	 * @param mixed $response Dispatched response.
	 * @return mixed
	 */
	private function filter_ucp( $response ) {
		$data = is_object( $response ) && method_exists( $response, 'get_data' ) ? $response->get_data() : null;
		if ( ! is_array( $data ) ) {
			return $response;
		}
		if ( is_array( $data['product'] ?? null ) && $this->hides_node( $data['product'] ) ) {
			$data['product'] = $this->blank_amounts( $data['product'] );
		}
		foreach ( is_array( $data['products'] ?? null ) ? $data['products'] : array() as $i => $product ) {
			if ( $this->hides_node( $product ) ) {
				$data['products'][ $i ] = $this->blank_amounts( $product );
			}
		}
		$hidden = false;
		foreach ( is_array( $data['line_items'] ?? null ) ? $data['line_items'] : array() as $i => $line ) {
			if ( $this->hides_node( $line['item'] ?? null ) ) {
				$hidden                   = true;
				$line                     = $this->blank_amounts( $line );
				$line['item']['price']    = null;
				$data['line_items'][ $i ] = $line;
			}
		}
		// Totals and discounts cover the whole cart: see blank_cart().
		foreach ( $hidden ? array( 'totals', 'discounts' ) : array() as $sum ) {
			if ( isset( $data[ $sum ] ) ) {
				$data[ $sum ] = $this->blank_amounts( $data[ $sum ] );
			}
		}
		$response->set_data( $data );
		return $response;
	}

	/**
	 * Empty every `amount` in a node. Null, not 0: to a machine 0 means free.
	 *
	 * @param mixed $node Part of a UCP answer.
	 * @return mixed
	 */
	private function blank_amounts( $node ) {
		if ( ! is_array( $node ) ) {
			return $node;
		}
		foreach ( $node as $key => $value ) {
			$node[ $key ] = 'amount' === $key ? null : $this->blank_amounts( $value );
		}
		return $node;
	}

	/**
	 * Blank what the coupon routes answer with: /cart/coupons lists the coupons
	 * on the cart and /cart/coupons/{code} gives one, each with the discount it
	 * takes off THIS cart. A percentage coupon's discount is a fixed share of
	 * the price — ten times a 10% discount is the hidden price — and the cart
	 * route already withholds it (blank_cart()); these two answered with the
	 * same figure in a payload that is not a cart.
	 *
	 * As there: blanked while at least one line of the cart is hidden, left
	 * alone when none is.
	 *
	 * @param mixed $data A coupon node, or a list of them.
	 * @return mixed
	 */
	private function blank_coupons( $data ) {
		if ( ! $this->cart_hides_a_line() ) {
			return $data;
		}
		if ( $this->has_member( $data, 'totals' ) ) {
			$this->set_member( $data, 'totals', $this->blank_totals( $this->get_member( $data, 'totals' ) ) );
			++self::$blanked;
			return $data;
		}
		if ( is_array( $data ) ) {
			foreach ( $data as $key => $coupon ) {
				if ( $this->has_member( $coupon, 'totals' ) ) {
					$this->set_member( $coupon, 'totals', $this->blank_totals( $this->get_member( $coupon, 'totals' ) ) );
					$data[ $key ] = $coupon;
					++self::$blanked;
				}
			}
		}
		return $data;
	}

	/**
	 * Does the visitor's cart hold a line whose price is hidden? With no cart
	 * to ask, the safe answer.
	 */
	private function cart_hides_a_line(): bool {
		if ( ! function_exists( 'WC' ) || ! ( WC()->cart instanceof \WC_Cart ) ) {
			return true;
		}
		foreach ( WC()->cart->get_cart() as $line ) {
			// A cart line names the product (the parent, for a variation).
			$product_id = (int) ( $line['product_id'] ?? 0 );
			if ( $product_id <= 0 || $this->gate->hides_product( $product_id ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Blank an OrderSchema payload: items and coupons carry the same prices and
	 * totals nodes a cart does, fees carry totals, and the order totals add
	 * subtotal and total_refund to the cart's set.
	 *
	 * @param \WP_REST_Response|\WP_Error $response Dispatched response.
	 * @param int                         $order_id Order id from the route.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function filter_order( $response, int $order_id ) {
		if ( ! is_object( $response ) || ! method_exists( $response, 'get_data' ) ) {
			return $response;
		}
		if ( ! EmailHider::hides_order( $this->gate, wc_get_order( $order_id ) ) ) {
			return $response;
		}
		// An unquoted request is unpriced as a whole: every line and every total,
		// whatever targeting says about the products on it today.
		$response->set_data( $this->blank_cart( $response->get_data(), true ) );
		return $response;
	}

	/**
	 * Blank every product-shaped node found in a payload, however it is nested:
	 * a list, a list of lists, a bare row. The gate still decides per product.
	 *
	 * @param mixed $data  Response data.
	 * @param int   $depth Recursion guard.
	 * @return mixed
	 */
	private function blank_nested( $data, int $depth ) {
		if ( $depth > 6 || ( ! is_array( $data ) && ! is_object( $data ) ) ) {
			return $data;
		}
		if ( $this->is_product_node( $data ) ) {
			return $this->blank_product( $data );
		}
		foreach ( $data as $key => $value ) {
			if ( ! is_array( $value ) && ! is_object( $value ) ) {
				continue;
			}
			$this->set_member( $data, $key, $this->blank_nested( $value, $depth + 1 ) );
		}
		return $data;
	}

	/**
	 * The product whose rule decides a response node: its parent when the node
	 * is a variation. A product node says so itself (`parent`), a saved-list
	 * row carries `product_id`, and a CART line carries neither — only the
	 * variation's own id — so that one is looked up.
	 *
	 * @param mixed $node Response node carrying an `id`.
	 */
	private function rule_id( $node ): int {
		$id     = (int) $this->get_member( $node, 'id' );
		$parent = (int) $this->get_member( $node, 'parent' );
		if ( $parent <= 0 ) {
			$owner  = (int) $this->get_member( $node, 'product_id' );
			$parent = ( $owner > 0 && $owner !== $id ) ? $owner : 0;
		}
		if ( $parent <= 0 && $id > 0 && 'product_variation' === get_post_type( $id ) ) {
			$parent = (int) wp_get_post_parent_id( $id );
		}
		return $parent > 0 ? $parent : $id;
	}

	/**
	 * Whether this node's price is hidden. A node that names no product gets
	 * the safe answer.
	 *
	 * @param mixed $node Response node.
	 */
	private function hides_node( $node ): bool {
		$id = $this->rule_id( $node );
		return $id > 0 ? $this->gate->hides_price( $id ) : true;
	}

	/**
	 * @param mixed $node Response node.
	 */
	private function is_product_node( $node ): bool {
		if ( is_array( $node ) ) {
			return isset( $node['id'] ) && isset( $node['prices'] );
		}
		if ( is_object( $node ) ) {
			return isset( $node->id ) && isset( $node->prices );
		}
		return false;
	}

	/**
	 * @param mixed  $node Response node (array or object).
	 * @param string $key  Member name.
	 */
	private function has_member( $node, $key ): bool {
		if ( is_array( $node ) ) {
			return array_key_exists( $key, $node );
		}
		if ( is_object( $node ) ) {
			return property_exists( $node, $key );
		}
		return false;
	}

	/**
	 * @param mixed $data collection-data payload.
	 * @return mixed
	 */
	private function blank_collection_data( $data ) {
		// With part of the catalogue hidden, PriceQuery had this range worked out
		// over the priced products alone: it is theirs, and it stays.
		if ( PriceQuery::answers_visible_range() ) {
			return $data;
		}
		// A rule that hides nothing from this visitor ("only these", with an
		// empty list) has no range to withhold: every price in it is one they see.
		$scope = $this->gate->hidden_scope();
		if ( 'none' === ( $scope['mode'] ?? '' ) ) {
			return $data;
		}
		if ( is_array( $data ) ) {
			$data['price_range'] = null;
		} elseif ( is_object( $data ) ) {
			$data->price_range = null;
		}
		++self::$blanked;
		return $data;
	}

	/**
	 * Blank a cart (or order) payload.
	 *
	 * PER-LINE members know which product they belong to, so the gate decides
	 * line by line. The classic cart was fixed for exactly this (CartHider):
	 * blanking every line because one category is hidden left a shop that
	 * targets its wholesale range with a block Cart and Checkout that showed no
	 * price for anything, on products it sells openly.
	 *
	 * AGGREGATE members — the cart totals, coupon discounts, fee lines — cannot
	 * be narrowed, and a visible total minus the visible lines is the hidden
	 * price. They are blanked when at least one line is hidden, and left alone
	 * when none is.
	 *
	 * @param mixed $cart Cart payload.
	 * @param bool  $all  Blank every line whatever the gate says (an unquoted request).
	 * @return mixed
	 */
	private function blank_cart( $cart, bool $all = false ) {
		$items  = $this->get_member( $cart, 'items' );
		$hidden = $all;
		if ( is_array( $items ) ) {
			foreach ( $items as $k => $item ) {
				if ( ! $all && ! $this->hides_node( $item ) ) {
					continue;
				}
				$hidden = true;
				if ( $this->has_member( $item, 'prices' ) ) {
					$this->set_member( $item, 'prices', $this->blank_prices( $this->get_member( $item, 'prices' ) ) );
				}
				if ( $this->has_member( $item, 'totals' ) ) {
					$this->set_member( $item, 'totals', $this->blank_totals( $this->get_member( $item, 'totals' ) ) );
				}
				if ( $this->has_member( $item, 'price_html' ) ) {
					$this->set_member( $item, 'price_html', '' );
				}
				$items[ $k ] = $item;
			}
			$this->set_member( $cart, 'items', $items );
		}
		// cross_sells are full product nodes (CartCrossSellsSchema extends the
		// product schema: prices + price_html) that the Cart block renders under
		// the cart. Same rule as /products: the gate decides per product.
		$cross_sells = $this->get_member( $cart, 'cross_sells' );
		if ( is_array( $cross_sells ) ) {
			foreach ( $cross_sells as $k => $product ) {
				if ( $this->is_product_node( $product ) ) {
					$cross_sells[ $k ] = $this->blank_product( $product );
				}
			}
			$this->set_member( $cart, 'cross_sells', $cross_sells );
		}
		if ( ! $hidden ) {
			// Every line is one the visitor may see priced: so are its totals.
			return $cart;
		}
		if ( $this->has_member( $cart, 'totals' ) ) {
			$this->set_member( $cart, 'totals', $this->blank_totals( $this->get_member( $cart, 'totals' ) ) );
		}
		// A percentage coupon's discount is a fixed share of the hidden price.
		$coupons = $this->get_member( $cart, 'coupons' );
		if ( is_array( $coupons ) ) {
			foreach ( $coupons as $k => $coupon ) {
				if ( $this->has_member( $coupon, 'totals' ) ) {
					$this->set_member( $coupon, 'totals', $this->blank_totals( $this->get_member( $coupon, 'totals' ) ) );
				}
				$coupons[ $k ] = $coupon;
			}
			$this->set_member( $cart, 'coupons', $coupons );
		}
		// Fee lines ({total, total_tax}) on both /cart and /order: a percentage
		// handling fee gives the hidden subtotal straight back, and it is the
		// same money as total_fees, which blank_totals() already withholds.
		$fees = $this->get_member( $cart, 'fees' );
		if ( is_array( $fees ) ) {
			foreach ( $fees as $k => $fee ) {
				if ( $this->has_member( $fee, 'totals' ) ) {
					$this->set_member( $fee, 'totals', $this->blank_totals( $this->get_member( $fee, 'totals' ) ) );
				}
				$fees[ $k ] = $fee;
			}
			$this->set_member( $cart, 'fees', $fees );
		}
		++self::$blanked;
		return $cart;
	}

	/**
	 * @param mixed $totals Totals node.
	 * @return mixed
	 */
	private function blank_totals( $totals ) {
		if ( ! $totals ) {
			return $totals;
		}
		$money = array(
			'line_subtotal',
			'line_subtotal_tax',
			'line_total',
			'line_total_tax',
			'total_items',
			'total_items_tax',
			'total_price',
			'total_tax',
			'total_shipping',
			'total_shipping_tax',
			'total_discount',
			'total_discount_tax',
			'total_fees',
			'total_fees_tax',
			// Order-only: OrderSchema totals and a fee line's {total, total_tax}.
			'subtotal',
			'total_refund',
			'total',
		);
		foreach ( $money as $f ) {
			if ( is_array( $totals ) && array_key_exists( $f, $totals ) ) {
				$totals[ $f ] = '';
			} elseif ( is_object( $totals ) && isset( $totals->$f ) ) {
				$totals->$f = '';
			}
		}
		// The cart totals also itemise tax per rate ({name, price, rate}); with
		// the rate in the same row, that price gives the line total straight back.
		// The classic cart side (CartHider) already blanks these rows.
		$tax_lines = $this->get_member( $totals, 'tax_lines' );
		if ( is_array( $tax_lines ) ) {
			foreach ( $tax_lines as $k => $line ) {
				if ( $this->has_member( $line, 'price' ) ) {
					$this->set_member( $line, 'price', '' );
				}
				$tax_lines[ $k ] = $line;
			}
			$this->set_member( $totals, 'tax_lines', $tax_lines );
		}
		return $totals;
	}

	/**
	 * @param mixed  $node Response node.
	 * @param string $key  Member name.
	 * @return mixed
	 */
	private function get_member( $node, $key ) {
		if ( is_array( $node ) ) {
			return $node[ $key ] ?? null;
		}
		if ( is_object( $node ) ) {
			return $node->$key ?? null;
		}
		return null;
	}

	/**
	 * @param mixed  $node  Response node (by reference).
	 * @param string $key   Member name.
	 * @param mixed  $value New value.
	 */
	private function set_member( &$node, $key, $value ): void {
		if ( is_array( $node ) ) {
			$node[ $key ] = $value;
		} elseif ( is_object( $node ) ) {
			$node->$key = $value;
		}
	}

	/**
	 * @param mixed $product Product node.
	 * @return mixed
	 */
	private function blank_product( $product ) {
		// rule_id(), not `parent` alone: a bare cart line (/cart/items) carries no
		// `parent`, so a variation was being decided on its own id and a rule
		// aimed at the parent product never reached it.
		if ( (int) $this->get_member( $product, 'id' ) > 0 && ! $this->hides_node( $product ) ) {
			return $product;
		}
		if ( is_array( $product ) ) {
			if ( isset( $product['prices'] ) ) {
				$product['prices'] = $this->blank_prices( $product['prices'] );
			}
			if ( array_key_exists( 'price_html', $product ) ) {
				$product['price_html'] = '';
			}
			// A CART LINE also lands here: /cart/items and /cart/items/{key}
			// return bare item nodes, which carry id+prices and so satisfy
			// is_product_node(). blank_cart() clears their totals for the /cart
			// payload; without this the same money shipped unblanked one route
			// over -- measured at totals.line_total '1560' while /cart returned
			// ''. A product node has no totals member, so this is inert there.
			if ( array_key_exists( 'totals', $product ) ) {
				$product['totals'] = $this->blank_totals( $product['totals'] );
			}
		} elseif ( is_object( $product ) ) {
			if ( isset( $product->prices ) ) {
				$product->prices = $this->blank_prices( $product->prices );
			}
			if ( property_exists( $product, 'price_html' ) ) {
				$product->price_html = '';
			}
			if ( property_exists( $product, 'totals' ) ) {
				$product->totals = $this->blank_totals( $product->totals );
			}
		}
		++self::$blanked;
		return $product;
	}

	/**
	 * @param mixed $prices Prices node (array or stdClass).
	 * @return mixed
	 */
	private function blank_prices( $prices ) {
		if ( is_array( $prices ) ) {
			foreach ( self::$price_fields as $field ) {
				if ( array_key_exists( $field, $prices ) ) {
					$prices[ $field ] = '';
				}
			}
			if ( array_key_exists( 'price_range', $prices ) ) {
				$prices['price_range'] = null;
			}
			if ( isset( $prices['raw_prices'] ) ) {
				$prices['raw_prices'] = $this->blank_prices( $prices['raw_prices'] );
			}
		} elseif ( is_object( $prices ) ) {
			foreach ( self::$price_fields as $field ) {
				if ( isset( $prices->$field ) ) {
					$prices->$field = '';
				}
			}
			if ( property_exists( $prices, 'price_range' ) ) {
				$prices->price_range = null;
			}
			// A CART LINE's prices carry a second copy of the same three numbers
			// at extra precision (raw_prices: precision, price, regular_price,
			// sale_price). Blanking only the first copy left /cart, which the
			// Cart, Checkout and Mini-Cart blocks all read, quoting the exact unit
			// price. Recursing keeps `precision` and clears the rest.
			if ( isset( $prices->raw_prices ) ) {
				$prices->raw_prices = $this->blank_prices( $prices->raw_prices );
			}
		}
		return $prices;
	}
}
