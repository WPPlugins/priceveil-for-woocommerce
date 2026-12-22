<?php
/**
 * Hide-decision gate. The single place every engine asks "should I hide for this
 * request?" — one audience-aware answer instead of ten copies of the same check.
 * Pro rule targeting (roles / categories / per-product) later extends this class;
 * the engines never need to change.
 *
 * @package ErenLabs\PriceVeil
 */

namespace ErenLabs\PriceVeil\Support;

use ErenLabs\PriceVeil\Vendor\Hakki\WooCore\Core;

defined( 'ABSPATH' ) || exit;

final class Gate {

	/** @var Core */
	private $core;

	/** @var Settings */
	private $settings;

	public function __construct( Core $core, Settings $settings ) {
		$this->core     = $core;
		$this->settings = $settings;
	}

	/** Slug-scoped identifier passthrough (engines hook option-change events). */
	public function id( string $suffix ): string {
		return $this->core->id( $suffix );
	}

	public function hide_enabled(): bool {
		return (bool) $this->settings->get( 'hide_enabled' );
	}

	public function catalog_enabled(): bool {
		return (bool) $this->settings->get( 'catalog_enabled' );
	}

	public function quote_button_enabled(): bool {
		return (bool) $this->settings->get( 'quote_button' );
	}

	/**
	 * Does hiding apply to the CURRENT visitor? Master switch + audience.
	 * Works identically for page loads, admin-ajax, REST and GraphQL requests
	 * (cookie auth resolves the user in all of them).
	 */
	public function active_for_visitor(): bool {
		if ( ! $this->hide_enabled() || $this->builds_pos_catalog() ) {
			return false;
		}
		if ( 'guests' === $this->settings->get( 'hide_for' ) && is_user_logged_in() ) {
			return false;
		}
		/**
		 * Final say on whether prices are hidden for this request — Pro rule
		 * targeting (roles, categories, per-product) hooks here.
		 *
		 * @param bool $active Whether hiding applies to the current visitor.
		 */
		return (bool) apply_filters( $this->core->id( 'active' ), true );
	}

	/**
	 * Is WooCommerce writing the catalogue its point-of-sale app reads?
	 *
	 * Only shop staff can order that file and only they can fetch it, but a
	 * background job writes it, and there nobody is signed in: the job looked
	 * like a guest, so the till received every product without a price and not
	 * for sale. The switch that hides prices from the shop's own tools
	 * (legacy_rest_active()) still applies here.
	 */
	private function builds_pos_catalog(): bool {
		return doing_action( 'woocommerce_product_feed_generation' )
			&& (bool) apply_filters( $this->core->id( 'rest_prices_for_staff' ), true ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- documented in legacy_rest_active().
	}

	/** Hide on the front end / front-AJAX — never inside wp-admin screens. */
	public function front_active(): bool {
		return $this->active_for_visitor() && ! ( is_admin() && ! wp_doing_ajax() );
	}

	/**
	 * Hide on machine-readable surfaces (Store API, legacy REST, GraphQL).
	 * No is_admin() carve-out: those endpoints are never wp-admin screens.
	 */
	public function api_active(): bool {
		return $this->active_for_visitor();
	}

	/**
	 * Hide on the merchant's own REST API (wc/v3, wc/v2).
	 *
	 * That API is not a storefront: a shopper cannot read it at all. Whoever
	 * calls it holds a key or a login, and the callers that matter most are the
	 * shop's own tools — the stock sync, the ERP, the mobile app. Blanking the
	 * price for them does not protect a price list, it breaks the integration,
	 * and a tool that reads a product, changes one field and writes the product
	 * back would write the blank in as the price. So a caller who is allowed to
	 * edit products or manage the shop gets real prices; hiding stays for every
	 * other caller (a read-only account made for an outside service, a customer
	 * login), which is the case the engine was written for.
	 *
	 * WHO the caller is does not settle it alone: HOW they signed in does too. A
	 * WooCommerce API key carries its own permission, and "Read" is the one a
	 * merchant picks to hand a key to somebody else — a price-comparison service,
	 * an agency — whoever's account it was created under. A read key therefore
	 * never gets real prices, even when it belongs to the shop's administrator.
	 */
	public function legacy_rest_active(): bool {
		if ( ! $this->api_active() ) {
			return false;
		}
		$staff = ( current_user_can( 'edit_products' ) || current_user_can( 'manage_woocommerce' ) )
			&& 'read' !== $this->rest_key_permission();
		/**
		 * Whether this REST API caller is shown real prices while hiding is on.
		 *
		 * Return false to hide prices on wc/v3 and wc/v2 from every caller, the
		 * shop's own staff and tools included.
		 *
		 * @param bool $shown Default: the caller may edit products or manage the
		 *                    shop, and did not sign in with a read-only API key.
		 */
		return ! (bool) apply_filters( $this->core->id( 'rest_prices_for_staff' ), $staff );
	}

	/**
	 * Permission of each consumer key looked up in this request.
	 *
	 * @var array<string,string>
	 */
	private static $key_permissions = array();

	/**
	 * The permission ("read", "write", "read_write") of the WooCommerce API key
	 * this request carries, or '' when it carries none we know.
	 *
	 * WooCommerce keeps the key it authenticated with to itself, so the key is
	 * read from the same three places WooCommerce reads it from: the query
	 * string, HTTP Basic, and the OAuth 1.0a parameters. Only its permission is
	 * looked up; the secret is never read here — WooCommerce has already checked
	 * it. A request that names a read key is treated as read-only even where
	 * WooCommerce went on to ignore the key (a browser session that also sent
	 * one): that errs on the side of hiding.
	 */
	public function rest_key_permission(): string {
		if ( ! function_exists( 'wc_api_hash' ) ) {
			return '';
		}
		// EVERY place a key can be presented is read, not the first one that is
		// set. WooCommerce takes the query-string pair only when key AND secret
		// are both there and otherwise falls back to Basic; reading "the first
		// place" here let `?consumer_key=x` beside a Basic read key point this
		// lookup at a key that does not exist, and the read key got real prices.
		// The key WooCommerce authenticated is always among the candidates, so:
		// if ANY of them is a read key, the request is read-only.
		$candidates = array();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- an API credential, not a form: there is no nonce to check.
		if ( isset( $_GET['consumer_key'] ) ) {
			$candidates[] = sanitize_text_field( wp_unslash( $_GET['consumer_key'] ) );
		}
		if ( isset( $_SERVER['PHP_AUTH_USER'] ) ) {
			$candidates[] = sanitize_text_field( wp_unslash( $_SERVER['PHP_AUTH_USER'] ) );
		}
		if ( isset( $_GET['oauth_consumer_key'] ) ) {
			$candidates[] = sanitize_text_field( wp_unslash( $_GET['oauth_consumer_key'] ) );
		}
		if ( isset( $_POST['oauth_consumer_key'] ) ) {
			$candidates[] = sanitize_text_field( wp_unslash( $_POST['oauth_consumer_key'] ) );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing
		$header = isset( $_SERVER['HTTP_AUTHORIZATION'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_AUTHORIZATION'] ) ) : '';
		if ( '' === $header && function_exists( 'getallheaders' ) ) {
			// Some servers do not hand the header to PHP's $_SERVER; WooCommerce
			// reads it this way too.
			foreach ( (array) getallheaders() as $name => $value ) {
				if ( 'authorization' === strtolower( (string) $name ) ) {
					$header = sanitize_text_field( (string) $value );
				}
			}
		}
		if ( preg_match( '/oauth_consumer_key="?([A-Za-z0-9_]+)/', $header, $named ) ) {
			$candidates[] = $named[1];
		}

		$found = '';
		foreach ( array_unique( $candidates ) as $key ) {
			// Every WooCommerce consumer key starts "ck_"; a login name sent for
			// an application password does not, and is nobody's key.
			if ( 0 !== strpos( $key, 'ck_' ) ) {
				continue;
			}
			$hash = (string) wc_api_hash( $key );
			if ( ! isset( self::$key_permissions[ $hash ] ) ) {
				global $wpdb;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WooCommerce's own key table has no API; one indexed lookup, kept for the request.
				$stored                         = $wpdb->get_var( $wpdb->prepare( 'SELECT permissions FROM %i WHERE consumer_key = %s', $wpdb->prefix . 'woocommerce_api_keys', $hash ) );
				self::$key_permissions[ $hash ] = is_string( $stored ) ? sanitize_key( $stored ) : '';
			}
			if ( 'read' === self::$key_permissions[ $hash ] ) {
				return 'read';
			}
			if ( '' === $found ) {
				$found = self::$key_permissions[ $hash ];
			}
		}
		return $found;
	}

	/**
	 * Which products are hidden from the current visitor, said about the
	 * catalogue as a whole rather than one product at a time.
	 *
	 * hides_product() answers for a product in hand. A QUERY has none: "cheapest
	 * first" and "between 20 and 40" are decided in SQL over the whole list, so
	 * the engine that guards them (PriceQuery) needs the rule itself.
	 *
	 *  - mode "all":    every product is hidden (no targeting, the free build).
	 *  - mode "none":   no product is.
	 *  - mode "only":   the listed products and categories are hidden.
	 *  - mode "except": everything is hidden but the listed ones.
	 *
	 * A category stands for its sub-categories as well, as it does in
	 * hides_product(). Anything that changes hides_product() through its filter
	 * and says nothing here leaves the answer at "all", which is the safe one:
	 * price then neither filters nor sorts.
	 *
	 * @return array{mode:string,product_ids:int[],category_ids:int[]}
	 */
	public function hidden_scope(): array {
		$all = array(
			'mode'         => 'all',
			'product_ids'  => array(),
			'category_ids' => array(),
		);
		/**
		 * The catalogue-wide statement of what is hidden from this visitor.
		 *
		 * @param array $scope { mode: all|none|only|except, product_ids: int[], category_ids: int[] }.
		 */
		$scope = apply_filters( $this->core->id( 'hidden_scope' ), $all );
		if ( ! is_array( $scope ) || ! in_array( $scope['mode'] ?? '', array( 'all', 'none', 'only', 'except' ), true ) ) {
			return $all;
		}
		$clean = array(
			'mode'         => (string) $scope['mode'],
			'product_ids'  => array_values( array_unique( array_filter( array_map( 'absint', (array) ( $scope['product_ids'] ?? array() ) ) ) ) ),
			'category_ids' => array_values( array_unique( array_filter( array_map( 'absint', (array) ( $scope['category_ids'] ?? array() ) ) ) ) ),
		);
		if ( in_array( $clean['mode'], array( 'all', 'none' ), true ) ) {
			return array_merge( $all, array( 'mode' => $clean['mode'] ) );
		}
		if ( ! $clean['product_ids'] && ! $clean['category_ids'] ) {
			// A list with nothing on it: "only these" hides nothing, "all but
			// these" hides everything.
			return array_merge( $all, array( 'mode' => 'only' === $clean['mode'] ? 'none' : 'all' ) );
		}
		return $clean;
	}

	/** Catalog mode (buying disabled) — active wherever hiding is. */
	public function catalog_active(): bool {
		return $this->active_for_visitor() && $this->catalog_enabled();
	}

	/**
	 * Per-product hide decision (engines pass the product they are rendering).
	 * Default: every product follows the global switch. Rule targeting
	 * (categories / products) narrows this via the slug-scoped filter.
	 *
	 * @param int $product_id Product (or variation parent) being decided.
	 */
	public function hides_product( int $product_id ): bool {
		/**
		 * Whether this specific product's price is hidden (global gate already passed).
		 *
		 * @param bool $hidden     Default true.
		 * @param int  $product_id Product ID.
		 */
		return (bool) apply_filters( $this->core->id( 'hide_product' ), true, $product_id );
	}

	/**
	 * Per-product decision about the PRICE: hides_product(), and one case more.
	 *
	 * A grouped product has no price of its own; WooCommerce prints the range over
	 * the products in it ("$39.21 – $52.19"). With one of them hidden that range
	 * names the hidden price, so the group's is hidden as well. Buying is decided
	 * item by item in the group's form, so catalog mode asks hides_product().
	 *
	 * WooCommerce keeps that range over every product in the group, drafts and
	 * private ones included, and a group can hold another group.
	 *
	 * @param int $product_id Product (or variation parent) whose price is printed.
	 */
	public function hides_price( int $product_id ): bool {
		$seen = array();
		return $this->price_is_hidden( $product_id, $seen );
	}

	/**
	 * @param int            $product_id Product being decided.
	 * @param array<int,true> $seen      Products looked at already: two groups can hold each other.
	 */
	private function price_is_hidden( int $product_id, array &$seen ): bool {
		if ( isset( $seen[ $product_id ] ) ) {
			return false;
		}
		$seen[ $product_id ] = true;
		if ( $this->hides_product( $product_id ) ) {
			return true;
		}
		$members = get_post_meta( $product_id, '_children', true );
		if ( ! $members || ! is_array( $members ) || 'grouped' !== \WC_Product_Factory::get_product_type( $product_id ) ) {
			return false;
		}
		foreach ( $members as $member ) {
			if ( 'product' === get_post_type( (int) $member ) && $this->price_is_hidden( (int) $member, $seen ) ) {
				return true;
			}
		}
		return false;
	}

	/** The plain-text placeholder shown where a price used to be. */
	public function hidden_label(): string {
		return (string) apply_filters( $this->core->id( 'hidden_price_label' ), (string) $this->settings->get( 'hidden_label' ) );
	}

	/** The placeholder wrapped for HTML surfaces (price_html and friends). */
	public function hidden_label_html(): string {
		return '<span class="qg-price-hidden">' . esc_html( $this->hidden_label() ) . '</span>';
	}

	public function quote_button_label(): string {
		return (string) apply_filters( $this->core->id( 'quote_button_label' ), (string) $this->settings->get( 'button_label' ) );
	}

	public function notify_email(): string {
		$email = (string) $this->settings->get( 'notify_email' );
		return is_email( $email ) ? $email : (string) get_option( 'admin_email' );
	}
}
