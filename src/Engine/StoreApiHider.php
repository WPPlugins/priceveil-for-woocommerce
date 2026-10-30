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
		if ( false === strpos( $route, '/wc/store/' ) ) {
			return $response;
		}
		$is_products = false !== strpos( $route, '/products' );
		$is_cart     = false !== strpos( $route, '/cart' );
		if ( ! $is_products && ! $is_cart ) {
			return $response;
		}
		if ( ! is_object( $response ) || ! method_exists( $response, 'get_data' ) ) {
			return $response;
		}

		$data = $response->get_data();

		if ( $is_cart && $this->has_member( $data, 'items' ) ) {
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
		$response->set_data( $this->blank_cart( $response->get_data() ) );
		return $response;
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
		if ( is_array( $data ) ) {
			$data['price_range'] = null;
		} elseif ( is_object( $data ) ) {
			$data->price_range = null;
		}
		++self::$blanked;
		return $data;
	}

	/**
	 * @param mixed $cart Cart payload.
	 * @return mixed
	 */
	private function blank_cart( $cart ) {
		$items = $this->get_member( $cart, 'items' );
		if ( is_array( $items ) ) {
			foreach ( $items as $k => $item ) {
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
		$id = (int) $this->get_member( $product, 'id' );
		if ( $id > 0 ) {
			$parent = (int) $this->get_member( $product, 'parent' );
			if ( ! $this->gate->hides_product( $parent > 0 ? $parent : $id ) ) {
				return $product;
			}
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
