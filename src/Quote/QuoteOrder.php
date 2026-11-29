<?php
/**
 * Quote as a native WooCommerce order with a custom, NON-REVENUE status. No custom
 * tables, no CPT — quotes appear in the normal Orders screen, work with HPOS, and
 * never count as revenue. Status/meta are brand-scoped so two factory plugins
 * never collide.
 *
 * @package ErenLabs\PriceVeil
 */

namespace ErenLabs\PriceVeil\Quote;

use ErenLabs\PriceVeil\Bootstrap;

defined( 'ABSPATH' ) || exit;

final class QuoteOrder {

	// WordPress post_status (and the HPOS status column) is varchar(20), so the
	// wc- prefixed key MUST stay <= 20 chars — hence the short brand 'qg'.
	const STATUS     = 'qg-request';     // Logical (no wc- prefix).
	const STATUS_KEY = 'wc-qg-request';  // Registered name (13 chars).
	// The two statuses a quote moves on to once it is answered: sent with prices,
	// and declined. Moving an order INTO them is the paid build's job, but the
	// statuses themselves are registered here, in every build: WooCommerce lists
	// an order only while its status is one it knows (Orders\ListTable asks
	// wc_get_order_statuses() AND the registered post statuses), so a shop whose
	// licence lapsed, or that went back to the free build, would otherwise lose
	// sight of every answered quote in WooCommerce -> Orders.
	// varchar(20) ceiling: 'wc-qg-quoted' = 12 chars, 'wc-qg-declined' = 14.
	const STATUS_QUOTED   = 'qg-quoted';
	const KEY_QUOTED      = 'wc-qg-quoted';
	const STATUS_DECLINED = 'qg-declined';
	const KEY_DECLINED    = 'wc-qg-declined';
	const META_IS_QUOTE   = '_priceveil_is_quote';
	const META_TOKEN      = '_priceveil_token_hash';

	/** Most units one request line may ask for. */
	const MAX_QUANTITY = 9999;

	/** Longest posted option value that is looked at, in bytes. */
	const MAX_CHOICE = 1000;

	/** @var bool|null Whether any order holds an answered status (this request's answer). */
	private static $holds_answered = null;

	/** @var bool The "does any order hold one?" query is running. */
	private static $asking = false;

	public function __construct() {
		add_action( 'init', array( $this, 'register_status' ) );
		add_action( 'woocommerce_order_status_changed', array( $this, 'note_answered' ), 10, 3 );
		add_filter( 'wc_order_statuses', array( $this, 'add_to_status_list' ) );
		add_filter( 'woocommerce_order_is_paid_statuses', array( $this, 'exclude_from_paid' ) );
		add_filter( 'woocommerce_reports_order_statuses', array( $this, 'exclude_from_reports' ) );
		// The filter above is the classic Reports screen. WooCommerce Analytics
		// (Revenue, Orders, Products, Customers...) never reads it: it counts
		// every order whose status is not on ITS excluded list, which holds
		// pending, cancelled and failed and nothing of ours. A request for 40
		// units that nobody had priced was being added to the shop's revenue at
		// catalogue price the moment it arrived.
		add_filter( 'woocommerce_analytics_excluded_order_statuses', array( $this, 'exclude_from_analytics' ) );
		add_filter( 'woocommerce_order_email_verification_required', array( $this, 'skip_email_verification' ), 10, 2 );
		add_filter( 'woocommerce_order_received_verify_known_shoppers', array( $this, 'skip_known_shopper_login' ) );
	}

	/**
	 * Same zero-friction rule for the OTHER WooCommerce wall: when the request
	 * was submitted by a logged-in account, the order-received page normally
	 * demands that account's login — but B2B quote links get forwarded inside
	 * companies, so while the order is in the quote flow the secret key stays
	 * the sole credential. Scoped per-order via the order-received query var.
	 *
	 * @param bool $verify Whether WooCommerce wants a login for known shoppers.
	 * @return bool
	 */
	public function skip_known_shopper_login( $verify ) {
		global $wp;
		$order_id = isset( $wp->query_vars['order-received'] ) ? absint( $wp->query_vars['order-received'] ) : 0;
		$order    = $order_id ? wc_get_order( $order_id ) : false;
		if ( $order && 'yes' === $order->get_meta( self::META_IS_QUOTE ) && $order->has_status( self::statuses() ) ) {
			return false;
		}
		return $verify;
	}

	/**
	 * The quote-tracking link must be zero-friction for the customer: no login,
	 * no "verify your email" form (WooCommerce demands one on guest order pages
	 * after a 10-minute grace period). While the order is still IN THE QUOTE
	 * FLOW the long secret order key in the URL is the credential — the same
	 * trust model as a password-reset link, and the page exposes only items,
	 * prices and a first name. The moment the quote converts to a payable /
	 * paid order, this filter stands down and WooCommerce's normal guest
	 * protections apply again. A DECLINED quote counts as still in the flow: the
	 * customer (or a colleague they forwarded the link to) must be able to reopen
	 * the link and see "you declined this" rather than a verification wall — that
	 * page shows strictly less than the quote itself. ('qg-quoted'/'qg-declined'
	 * are data written by the Pro build; free merely recognises them for
	 * compatibility.)
	 *
	 * @param bool      $required Whether WooCommerce wants email verification.
	 * @param \WC_Order $order    Order being viewed.
	 * @return bool
	 */
	public function skip_email_verification( $required, $order ) {
		if ( ! $order instanceof \WC_Order || 'yes' !== $order->get_meta( self::META_IS_QUOTE ) ) {
			return $required;
		}
		return $order->has_status( self::statuses() ) ? false : $required;
	}

	/**
	 * The three statuses a quote order can be in before it becomes an ordinary
	 * order (logical names, no wc- prefix).
	 *
	 * @return string[]
	 */
	public static function statuses(): array {
		return array( self::STATUS, self::STATUS_QUOTED, self::STATUS_DECLINED );
	}

	/**
	 * Registered status key => label, in the order they are listed.
	 *
	 * @return array<string,string>
	 */
	public static function labels(): array {
		return array(
			self::STATUS_KEY   => _x( 'Quote Request', 'Order status', 'priceveil-for-woocommerce' ),
			self::KEY_QUOTED   => _x( 'Quote Sent', 'Order status', 'priceveil-for-woocommerce' ),
			self::KEY_DECLINED => _x( 'Quote Declined', 'Order status', 'priceveil-for-woocommerce' ),
		);
	}

	public function register_status(): void {
		$counts = array(
			/* translators: %s: order count */
			self::STATUS_KEY   => _n_noop( 'Quote Request <span class="count">(%s)</span>', 'Quote Requests <span class="count">(%s)</span>', 'priceveil-for-woocommerce' ),
			/* translators: %s: order count */
			self::KEY_QUOTED   => _n_noop( 'Quote Sent <span class="count">(%s)</span>', 'Quote Sent <span class="count">(%s)</span>', 'priceveil-for-woocommerce' ),
			/* translators: %s: order count */
			self::KEY_DECLINED => _n_noop( 'Quote Declined <span class="count">(%s)</span>', 'Quote Declined <span class="count">(%s)</span>', 'priceveil-for-woocommerce' ),
		);
		foreach ( self::labels() as $key => $label ) {
			register_post_status(
				$key,
				array(
					'label'                     => $label,
					'public'                    => false,
					'internal'                  => false,
					'exclude_from_search'       => false,
					'show_in_admin_all_list'    => true,
					'show_in_admin_status_list' => true,
					'label_count'               => $counts[ $key ],
				)
			);
		}
	}

	/**
	 * @param array $statuses Registered order statuses.
	 * @return array
	 */
	public function add_to_status_list( $statuses ) {
		$ours = self::labels();
		// "Quote Sent" and "Quote Declined" are offered here where an order holds
		// one of them (a licence that lapsed, a shop that went back to the free
		// build). A shop that never sent a quote is not shown two statuses
		// nothing of its can ever be in. Code that moves orders INTO them lists
		// them itself, with place().
		if ( ! self::lists_answered() ) {
			unset( $ours[ self::KEY_QUOTED ], $ours[ self::KEY_DECLINED ] );
		}
		return self::place( (array) $statuses, $ours );
	}

	/**
	 * Put quote statuses into WooCommerce's list, in one piece, after "Pending
	 * payment" (at the end when there is none).
	 *
	 * @param array                $statuses WooCommerce's order statuses, key => label.
	 * @param array<string,string> $ours     The quote statuses to place, key => label.
	 * @return array
	 */
	public static function place( array $statuses, array $ours ): array {
		$new = array();
		foreach ( $statuses as $key => $label ) {
			if ( isset( $ours[ $key ] ) ) {
				continue; // Placed below, in one piece.
			}
			$new[ $key ] = $label;
			if ( 'wc-pending' === $key ) {
				$new = array_merge( $new, $ours );
			}
		}
		return array_merge( $new, $ours );
	}

	/** Drop this request's answer (the test suites move orders under it). */
	public static function forget(): void {
		self::$holds_answered = null;
	}

	/** Where the answer is kept between requests. */
	private static function answered_key(): string {
		return Bootstrap::core()->id( 'answered_quotes' );
	}

	/**
	 * Are "Quote Sent" and "Quote Declined" among the statuses WooCommerce
	 * offers and lists?
	 *
	 * Asked on most requests, so the answer is remembered: for the request, and
	 * in an autoloaded option between requests — a day when there are such
	 * orders, twelve hours when there are none — which makes it one small query
	 * twice a day for a shop that never had any.
	 */
	private static function lists_answered(): bool {
		// While the question below is being asked the statuses have to be known,
		// or the query asking for them finds nothing.
		if ( self::$asking ) {
			return true;
		}
		if ( null !== self::$holds_answered ) {
			return self::$holds_answered;
		}
		$known = get_option( self::answered_key() );
		if ( is_array( $known ) && isset( $known['has'], $known['at'] ) ) {
			$age = time() - (int) $known['at'];
			if ( $age >= 0 && $age < ( $known['has'] ? DAY_IN_SECONDS : 12 * HOUR_IN_SECONDS ) ) {
				self::$holds_answered = (bool) $known['has'];
				return self::$holds_answered;
			}
		}
		// Too early to ask WooCommerce about orders: say yes, remember nothing.
		if ( ! did_action( 'woocommerce_after_register_post_type' ) || ! function_exists( 'wc_get_orders' ) ) {
			return true;
		}
		self::$asking = true;
		$found        = wc_get_orders(
			array(
				'status' => array( self::KEY_QUOTED, self::KEY_DECLINED ),
				'limit'  => 1,
				'return' => 'ids',
			)
		);
		self::$asking = false;

		self::$holds_answered = ! empty( $found );
		update_option(
			self::answered_key(),
			array(
				'has' => self::$holds_answered,
				'at'  => time(),
			),
			true
		);
		return self::$holds_answered;
	}

	/**
	 * An order has just moved into an answered status: the status is listed
	 * from now on, without waiting for the remembered answer to run out.
	 *
	 * @param mixed $order_id Order (unused).
	 * @param mixed $from     Status it left (unused).
	 * @param mixed $to       Status it entered, without the wc- prefix.
	 */
	public function note_answered( $order_id, $from, $to ): void {
		unset( $order_id, $from );
		if ( ! in_array( $to, array( self::STATUS_QUOTED, self::STATUS_DECLINED ), true ) || true === self::$holds_answered ) {
			return;
		}
		self::$holds_answered = true;
		$known                = get_option( self::answered_key() );
		if ( ! is_array( $known ) || empty( $known['has'] ) ) {
			update_option(
				self::answered_key(),
				array(
					'has' => true,
					'at'  => time(),
				),
				true
			);
		}
	}

	/**
	 * @param string[] $statuses Paid statuses.
	 * @return string[]
	 */
	public function exclude_from_paid( $statuses ) {
		return array_values( array_diff( (array) $statuses, self::statuses() ) );
	}

	/**
	 * @param string[] $statuses Report statuses.
	 * @return string[]
	 */
	public function exclude_from_reports( $statuses ) {
		return array_values( array_diff( (array) $statuses, self::statuses(), array_keys( self::labels() ) ) );
	}

	/**
	 * A quote is not a sale until the customer accepts it, at which point it
	 * leaves these statuses for WooCommerce's own and is counted like any order.
	 *
	 * @param mixed $statuses Statuses WooCommerce Analytics leaves out (no wc- prefix).
	 * @return mixed
	 */
	public function exclude_from_analytics( $statuses ) {
		if ( ! is_array( $statuses ) ) {
			return $statuses;
		}
		return array_values( array_unique( array_merge( $statuses, self::statuses() ) ) );
	}

	/**
	 * Whether a product can be asked about at all: published, and — for a
	 * variation — the child of a published product. A variation keeps its own
	 * "publish" status when its parent is moved to draft or made private, so
	 * testing the variation alone let a request through for a product the shop
	 * had withdrawn.
	 *
	 * @param mixed $product Candidate product.
	 */
	public static function is_quotable( $product ): bool {
		if ( ! $product instanceof \WC_Product || 'publish' !== $product->get_status() ) {
			return false;
		}
		$parent_id = (int) $product->get_parent_id();
		if ( $parent_id > 0 && $product->is_type( 'variation' ) ) {
			return 'publish' === get_post_status( $parent_id );
		}
		return true;
	}

	/**
	 * A whole number of units between 1 and MAX_QUANTITY, or null.
	 *
	 * @param mixed $value Typed or posted quantity.
	 */
	public static function valid_quantity( $value ): ?int {
		if ( is_int( $value ) ) {
			return ( $value >= 1 && $value <= self::MAX_QUANTITY ) ? $value : null;
		}
		$value = is_scalar( $value ) ? trim( (string) $value ) : '';
		if ( ! preg_match( '/^[0-9]{1,6}$/', $value ) ) {
			return null;
		}
		$qty = (int) $value;
		return ( $qty >= 1 && $qty <= self::MAX_QUANTITY ) ? $qty : null;
	}

	/**
	 * The attribute choices a variable product asks for, as the form posts them:
	 * request key ("attribute_pa_colour") => [ label, [ value => label ] ].
	 *
	 * @param \WC_Product $product A variable product.
	 * @return array<string,array{label:string,options:array<string,string>}>
	 */
	public static function variation_choices( \WC_Product $product ): array {
		$out = array();
		if ( ! $product->is_type( 'variable' ) ) {
			return $out;
		}
		foreach ( $product->get_attributes() as $attribute ) {
			if ( ! $attribute instanceof \WC_Product_Attribute || ! $attribute->get_variation() ) {
				continue;
			}
			$options = array();
			if ( $attribute->is_taxonomy() ) {
				foreach ( (array) $attribute->get_terms() as $term ) {
					if ( $term instanceof \WP_Term ) {
						$options[ (string) $term->slug ] = (string) $term->name;
					}
				}
			} else {
				foreach ( (array) $attribute->get_options() as $option ) {
					$options[ (string) $option ] = (string) $option;
				}
			}
			if ( ! $options ) {
				continue;
			}
			$out[ 'attribute_' . sanitize_title( $attribute->get_name() ) ] = array(
				'label'   => wc_attribute_label( $attribute->get_name(), $product ),
				'options' => $options,
			);
		}
		return $out;
	}

	/**
	 * The posted option choices, made fit to be compared: request key => value.
	 *
	 * The caller has already read them off the request through wp_kses_post()
	 * — a core sanitizer, and the one that changes an option's text least: it
	 * leaves "A+", "+1.00" and "%100" exactly as they were typed. Here the
	 * values are checked for valid UTF-8 and for length, and the keys reduced to
	 * the form an attribute's request key has. A value is only ever COMPARED
	 * with the product's own options (match_option()); it is never stored and
	 * never printed.
	 *
	 * @param array $posted Posted key => value pairs.
	 * @return array<string,string>
	 */
	public static function clean_choices( array $posted ): array {
		$out = array();
		foreach ( $posted as $key => $value ) {
			$value = is_scalar( $value ) ? wp_check_invalid_utf8( (string) $value ) : '';
			if ( '' === $value || strlen( $value ) > self::MAX_CHOICE ) {
				continue;
			}
			$out[ sanitize_title( (string) $key ) ] = $value;
		}
		return $out;
	}

	/**
	 * The product's own option a posted choice stands for, or null.
	 *
	 * The choice is compared EXACTLY first: as the value itself, then as the
	 * value in the form the request delivers it in (clean_choices()). Only when
	 * neither names an option is it compared in sanitize_title() form — the
	 * form a hand-written link or an older page may carry — and then only if
	 * that singles out ONE option.
	 *
	 * It used to be compared in sanitize_title() form straight away, and the
	 * first option with the same slug won. "A", "A+" and "A++" all reduce to
	 * "a", and "-1.00" and "+1.00" to "1-00": a customer who chose A++ was
	 * quoted — and, with automatic quotes on, e-mailed a price — for A.
	 *
	 * A choice that fits more than one option is refused, never guessed. What is
	 * USED afterwards is always the product's own value, never the posted text.
	 *
	 * @param array<string,string> $options   Option value => label.
	 * @param mixed                $posted    Posted choice.
	 * @param bool|null            $ambiguous Set to true when the choice fits more than one option.
	 */
	private static function match_option( array $options, $posted, &$ambiguous = null ): ?string {
		$ambiguous = false;
		if ( ! is_scalar( $posted ) || '' === trim( (string) $posted ) ) {
			return null;
		}
		$posted = (string) $posted;
		$values = array_map( 'strval', array_keys( $options ) );
		if ( in_array( $posted, $values, true ) ) {
			return $posted;
		}
		foreach ( array( 'wp_kses_post', 'sanitize_title' ) as $form ) {
			// The request's own form is compared as it stands; the slug form is
			// taken of both sides.
			$wanted = 'sanitize_title' === $form ? sanitize_title( $posted ) : $posted;
			if ( '' === $wanted ) {
				continue;
			}
			$same = array();
			foreach ( $values as $value ) {
				if ( (string) call_user_func( $form, $value ) === $wanted ) {
					$same[] = $value;
				}
			}
			if ( 1 === count( $same ) ) {
				return $same[0];
			}
			if ( $same ) {
				$ambiguous = true;
				return null;
			}
		}
		return null;
	}

	/**
	 * Turn a variable product and the customer's choices into the variation
	 * they mean.
	 *
	 * A quote for "the T-shirt" is not a quote: the shop cannot price it (the
	 * parent's own price is merely its cheapest variation) and, once accepted
	 * and paid, WooCommerce has no variation whose stock to reduce. So the
	 * request names one, completely, or it is refused.
	 *
	 * @param \WC_Product $product A variable product.
	 * @param array       $chosen  Posted choices, request key => value.
	 * @return array{0:\WC_Product,1:array<string,string>}|\WP_Error The variation and its attributes.
	 */
	public static function resolve_variation( \WC_Product $product, array $chosen ) {
		$choices    = self::variation_choices( $product );
		$attributes = array();
		$missing    = array();
		$unclear    = false;
		foreach ( $choices as $key => $choice ) {
			$value = self::match_option( $choice['options'], $chosen[ $key ] ?? '', $ambiguous );
			if ( null === $value ) {
				$missing[] = $choice['label'];
				$unclear   = $unclear || $ambiguous;
				continue;
			}
			$attributes[ $key ] = $value;
		}
		if ( $missing || ! $choices ) {
			return new \WP_Error(
				// Same words either way — the customer is asked to choose — but a
				// choice that fitted several options is told apart from none.
				$unclear ? 'qg_variation_ambiguous' : 'qg_variation_required',
				sprintf(
					/* translators: 1: product name, 2: comma-separated option names, e.g. "Size, Colour" */
					__( 'Please choose the options for “%1$s” (%2$s) before sending your request.', 'priceveil-for-woocommerce' ),
					$product->get_name(),
					implode( ', ', $missing ? $missing : array( __( 'Options', 'priceveil-for-woocommerce' ) ) )
				)
			);
		}
		$variation_id = (int) \WC_Data_Store::load( 'product' )->find_matching_product_variation( $product, $attributes );
		$variation    = $variation_id ? wc_get_product( $variation_id ) : false;
		if ( ! $variation instanceof \WC_Product || ! $variation->is_type( 'variation' ) || (int) $variation->get_parent_id() !== (int) $product->get_id() || ! self::is_quotable( $variation ) ) {
			return new \WP_Error(
				'qg_variation_unavailable',
				sprintf(
					/* translators: %s: product name */
					__( 'That combination of options is not available for “%s”. Please choose a different one.', 'priceveil-for-woocommerce' ),
					$product->get_name()
				)
			);
		}
		return array( $variation, $attributes );
	}

	/**
	 * Create a quote order via the CRUD API (HPOS-safe).
	 *
	 * @param array $args {
	 *     Sanitized quote request data.
	 *
	 *     @type int    $product_id Product (single-item shorthand).
	 *     @type int    $quantity   Requested quantity (default 1).
	 *     @type array  $items      Alternative: list of {product_id, quantity, attributes} rows.
	 *                              `attributes` holds the chosen options of a
	 *                              variable product (request key => value).
	 *     @type string $name       Customer name.
	 *     @type string $email      Customer email.
	 *     @type string $message    Customer message.
	 * }
	 * @return array|\WP_Error Result payload with order_id + raw token, or an error.
	 */
	public static function create_quote( array $args ) {
		$items = array();
		$rows  = isset( $args['items'] ) && is_array( $args['items'] ) && $args['items']
			? $args['items']
			: array(
				array(
					'product_id' => $args['product_id'] ?? 0,
					'quantity'   => $args['quantity'] ?? 1,
					'attributes' => $args['attributes'] ?? array(),
				),
			);
		foreach ( $rows as $row ) {
			$row        = (array) $row;
			$product_id = isset( $row['product_id'] ) ? absint( $row['product_id'] ) : 0;
			$product    = $product_id ? wc_get_product( $product_id ) : false;
			if ( ! self::is_quotable( $product ) ) {
				return new \WP_Error( 'qg_product_not_found', __( 'This product is not available for quotes.', 'priceveil-for-woocommerce' ) );
			}
			$quantity = array_key_exists( 'quantity', $row ) ? self::valid_quantity( $row['quantity'] ) : 1;
			if ( null === $quantity ) {
				return new \WP_Error(
					'qg_quantity_invalid',
					sprintf(
						/* translators: 1: product name, 2: largest quantity allowed */
						__( 'Please enter a quantity for “%1$s” between 1 and %2$s.', 'priceveil-for-woocommerce' ),
						$product->get_name(),
						number_format_i18n( self::MAX_QUANTITY )
					)
				);
			}
			$chosen = isset( $row['attributes'] ) && is_array( $row['attributes'] ) ? $row['attributes'] : array();
			$line   = array();
			if ( $product->is_type( 'variable' ) ) {
				$resolved = self::resolve_variation( $product, $chosen );
				if ( is_wp_error( $resolved ) ) {
					return $resolved;
				}
				list( $product, $line ) = $resolved;
			} elseif ( $product->is_type( 'variation' ) ) {
				// Named directly (the quote list keeps the variation it was given).
				// A variation that leaves an attribute open ("Any size") still has
				// to be told which one is meant.
				$parent = wc_get_product( $product->get_parent_id() );
				$line   = array();
				foreach ( (array) $product->get_attributes() as $name => $value ) {
					$key = 'attribute_' . sanitize_title( (string) $name );
					if ( '' === (string) $value ) {
						$known = $parent instanceof \WC_Product ? self::variation_choices( $parent ) : array();
						$value = isset( $known[ $key ] ) ? self::match_option( $known[ $key ]['options'], $chosen[ $key ] ?? '', $ambiguous ) : null;
						if ( null === $value ) {
							return new \WP_Error(
								! empty( $ambiguous ) ? 'qg_variation_ambiguous' : 'qg_variation_required',
								sprintf(
									/* translators: 1: product name, 2: comma-separated option names, e.g. "Size, Colour" */
									__( 'Please choose the options for “%1$s” (%2$s) before sending your request.', 'priceveil-for-woocommerce' ),
									$product->get_name(),
									isset( $known[ $key ] ) ? $known[ $key ]['label'] : wc_attribute_label( (string) $name )
								)
							);
						}
					}
					$line[ $key ] = (string) $value;
				}
			}
			$items[] = array(
				'product'   => $product,
				'quantity'  => $quantity,
				'variation' => $line,
			);
		}

		$name    = isset( $args['name'] ) ? sanitize_text_field( (string) $args['name'] ) : '';
		$email   = isset( $args['email'] ) ? sanitize_email( (string) $args['email'] ) : '';
		$message = isset( $args['message'] ) ? sanitize_textarea_field( (string) $args['message'] ) : '';

		$order = wc_create_order( array( 'customer_id' => get_current_user_id() ) );
		if ( is_wp_error( $order ) ) {
			return $order;
		}

		foreach ( $items as $item ) {
			// A variation line carries its attributes, as a cart line would: the
			// merchant, the quote and the stock all then speak of the same thing.
			$order->add_product(
				$item['product'],
				$item['quantity'],
				$item['product']->is_type( 'variation' ) ? array( 'variation' => $item['variation'] ) : array()
			);
		}
		$order->set_billing_email( $email );
		if ( '' !== $name ) {
			$parts = explode( ' ', $name, 2 );
			$order->set_billing_first_name( $parts[0] );
			$order->set_billing_last_name( $parts[1] ?? '' );
		}
		if ( '' !== $message ) {
			$order->set_customer_note( $message );
		}

		// Token: raw goes to the customer only; the DB stores the sha256 hash.
		$raw_token  = bin2hex( random_bytes( 32 ) );
		$token_hash = hash( 'sha256', $raw_token );

		$order->update_meta_data( self::META_IS_QUOTE, 'yes' );
		$order->update_meta_data( self::META_TOKEN, $token_hash );
		$order->update_status( self::STATUS, __( 'PriceVeil: created from a quote request.', 'priceveil-for-woocommerce' ) );
		$order->calculate_totals();
		$order->save();

		return array(
			'ok'        => true,
			'order_id'  => $order->get_id(),
			'raw_token' => $raw_token,
		);
	}

	/**
	 * Create a throwaway quote order for the CLI self-test.
	 *
	 * @param int $product_id Product to quote.
	 * @param int $qty        Quantity.
	 * @return array
	 */
	public static function create_test_quote( $product_id, $qty = 1 ): array {
		$result = self::create_quote(
			array(
				'product_id' => $product_id,
				'quantity'   => $qty,
				'name'       => 'PriceVeil Selftest',
				'email'      => get_option( 'admin_email' ),
				'message'    => 'PriceVeil test quote request',
			)
		);
		if ( is_wp_error( $result ) ) {
			return array(
				'ok'    => false,
				'error' => $result->get_error_code(),
			);
		}

		$fresh = wc_get_order( $result['order_id'] );

		return array(
			'ok'             => (bool) $fresh,
			'order_id'       => $result['order_id'],
			'status'         => $fresh ? $fresh->get_status() : null,
			'is_quote_meta'  => $fresh ? $fresh->get_meta( self::META_IS_QUOTE ) : null,
			'token_hash_len' => $fresh ? strlen( (string) $fresh->get_meta( self::META_TOKEN ) ) : 0,
			'is_paid'        => $fresh ? $fresh->is_paid() : null,
			'total'          => $fresh ? $fresh->get_total() : null,
		);
	}
}
