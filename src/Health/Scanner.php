<?php
/**
 * Leak Scanner / Health Check. Scope-bounded self-test: inspects the surfaces it
 * can reach server-side (price_html, core structured data, the internal Store API,
 * and — in the self-test — the product page, a product grid and the Mini-Cart as
 * WooCommerce really prints them) and reports exposure — never claims "all clear", always lists what it cannot
 * inspect. Ships the `wp priceveil selftest` regression guardrail (non-zero exit
 * on any leak) — run it after every WooCommerce update, because the Store API
 * interception relies on discouraged filters.
 *
 * @package ErenLabs\PriceVeil
 */

namespace ErenLabs\PriceVeil\Health;

use ErenLabs\PriceVeil\Engine\ThirdpartySchema;
use ErenLabs\PriceVeil\Quote\QuoteOrder;
use ErenLabs\PriceVeil\Support\Gate;

defined( 'ABSPATH' ) || exit;

final class Scanner {

	/** Hidden products whose real page and grid card the self-test reads. */
	private const PAGES = 10;

	/** @var Gate */
	private $gate;

	public function __construct( Gate $gate ) {
		$this->gate = $gate;
		if ( defined( 'WP_CLI' ) && \WP_CLI ) {
			\WP_CLI::add_command( 'priceveil scan', array( $this, 'cli_scan' ) );
			\WP_CLI::add_command( 'priceveil quote', array( $this, 'cli_quote' ) );
			\WP_CLI::add_command( 'priceveil selftest', array( $this, 'cli_selftest' ) );
		}
	}

	/**
	 * Surfaces the engines actively protect (shown on the settings screen).
	 *
	 * @return string[]
	 */
	public static function covered_surfaces(): array {
		return array(
			__( 'Storefront price HTML: single product, shop loop, related, grouped, variable ranges and the inline variation JSON.', 'priceveil-for-woocommerce' ),
			__( 'Store API (block themes): product prices, price_html, collection price-range and cart totals — numeric fields included.', 'priceveil-for-woocommerce' ),
			__( 'Structured data: WooCommerce core JSON-LD offers, plus Rank Math, Yoast, All in One SEO and SASWP product schema.', 'priceveil-for-woocommerce' ),
			__( 'Link previews (Open Graph tags), sale badges, product grid blocks, and the catalog WooCommerce offers to AI assistants.', 'priceveil-for-woocommerce' ),
			__( 'WooCommerce REST API (wc/v3, wc/v2): product and variation price fields, for every read-only API key and every caller who is not allowed to edit products.', 'priceveil-for-woocommerce' ),
			__( 'GraphQL (WPGraphQL / WooGraphQL) product price fields.', 'priceveil-for-woocommerce' ),
			__( 'Cart, mini-cart and checkout price output; quote-order emails and My Account views.', 'priceveil-for-woocommerce' ),
			__( 'Catalog mode: add-to-cart removed and Store API cart writes rejected while quoting is on.', 'priceveil-for-woocommerce' ),
		);
	}

	/**
	 * Surfaces this scanner can NOT fully verify — always shown, never implied safe.
	 *
	 * @return string[]
	 */
	public static function out_of_scope(): array {
		$notes = array(
			__( 'Product feed plugins (CTX Feed, Google Product Feed, Merchant integrations) export prices on purpose — disable product feeds while in quote mode.', 'priceveil-for-woocommerce' ),
			__( 'Theme or custom code that calls $product->get_price() directly bypasses display filters — check custom templates once.', 'priceveil-for-woocommerce' ),
			__( 'Page-builder or object caches can re-serve markup rendered before activation — purge them once after enabling.', 'priceveil-for-woocommerce' ),
		);
		// One entry per filter ThirdpartySchema actually registers -- and no more.
		// 'The SEO Framework' and 'Slim SEO' used to sit here with nothing behind
		// them: this method exists to be "always shown, never implied safe", yet a
		// shop running either was told "price/offers actively stripped" while its
		// schema kept printing the Offer. Slim SEO emits through
		// slim_seo_schema_graph, which nothing here hooks. They now fall to the
		// "NOT auto-stripped" branch, which is what the merchant needs in order to
		// go and check.
		$neutralized = array(
			'Rank Math',
			'Yoast SEO',
			'Yoast WooCommerce SEO',
			'All in One SEO',
			'Schema & Structured Data for WP',
		);
		foreach ( ThirdpartySchema::detect() as $name ) {
			$notes[] = in_array( $name, $neutralized, true )
				/* translators: %s: plugin name */
				? sprintf( __( 'Third-party schema: %s detected — price/offers actively stripped.', 'priceveil-for-woocommerce' ), $name )
				/* translators: %s: plugin name */
				: sprintf( __( 'Third-party schema: %s detected — NOT auto-stripped; verify its product schema manually.', 'priceveil-for-woocommerce' ), $name );
		}
		return $notes;
	}

	/**
	 * Inspect one product across the server-reachable surfaces.
	 *
	 * @param int $product_id Product to scan.
	 * @return array
	 */
	public static function scan_product( $product_id ): array {
		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			return array(
				'product_id' => $product_id,
				'error'      => 'not_found',
			);
		}

		$result = array(
			'product_id' => $product_id,
			'name'       => $product->get_name(),
			'type'       => $product->get_type(),
			'surfaces'   => array(),
		);

		$price_html                       = $product->get_price_html();
		$result['surfaces']['price_html'] = array(
			'exposed' => self::has_number( wp_strip_all_tags( (string) $price_html ) ),
			'sample'  => mb_substr( wp_strip_all_tags( (string) $price_html ), 0, 40 ),
		);

		$req         = new \WP_REST_Request( 'GET', '/wc/store/v1/products/' . $product_id );
		$res         = rest_do_request( $req );
		$data        = json_decode( wp_json_encode( $res->get_data() ), true );
		$prices      = ( is_array( $data ) && isset( $data['prices'] ) && is_array( $data['prices'] ) ) ? $data['prices'] : array();
		$api_numbers = self::has_number( (string) ( $prices['price'] ?? '' ) )
			|| self::has_number( wp_json_encode( $prices['price_range'] ?? '' ) )
			|| self::has_number( wp_strip_all_tags( (string) ( $data['price_html'] ?? '' ) ) );

		$result['surfaces']['store_api'] = array(
			'exposed'        => (bool) $api_numbers,
			'price'          => $prices['price'] ?? null,
			'price_range'    => $prices['price_range'] ?? null,
			'is_purchasable' => $data['is_purchasable'] ?? null,
			'status'         => $res->get_status(),
		);

		$offer = apply_filters( 'woocommerce_structured_data_product_offer', array( 'price' => $product->get_price() ), $product );

		$result['surfaces']['structured_data'] = array(
			'exposed' => ! empty( $offer ) && self::has_number( wp_json_encode( $offer ) ),
		);

		$result['any_exposed'] = (bool) array_filter( wp_list_pluck( $result['surfaces'], 'exposed' ) );
		return $result;
	}

	/**
	 * @param mixed $str Haystack.
	 */
	private static function has_number( $str ): bool {
		return (bool) preg_match( '/[1-9]/', (string) $str );
	}

	/**
	 * Is one of these amounts written anywhere in this markup?
	 *
	 * The checks above ask the filters we know. This one asks the page, so a
	 * surface a WooCommerce update adds is found without anybody naming it first.
	 * An amount counts when it is printed as a price ("$1,234.56"), or as a bare
	 * number, in full or in cents, close behind a word such as "price" — which is
	 * how attributes, meta tags and JSON carry it. A bare number on its own does
	 * not: a page is full of them.
	 *
	 * @param string $html    Rendered markup.
	 * @param array  $amounts Prices to look for.
	 */
	public static function names_price( string $html, array $amounts ): bool {
		$decimals = wc_get_price_decimals();
		$read     = static function ( string $markup ): string {
			return str_replace( "\xc2\xa0", ' ', html_entity_decode( $markup, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		};
		$text     = $read( $html );
		// Without tags twice: a price written in an attribute's data has its tags
		// encoded, and decoding first can let one of those swallow what follows it.
		$plain = wp_strip_all_tags( $text ) . ' ' . $read( wp_strip_all_tags( $html ) );
		foreach ( $amounts as $amount ) {
			if ( ! is_numeric( $amount ) || (float) $amount <= 0 ) {
				continue;
			}
			$shown = str_replace( "\xc2\xa0", ' ', html_entity_decode( wp_strip_all_tags( wc_price( $amount ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			// A "1" or "2" behind a percent sign is a placeholder: scripts are handed
			// the shop's price format, "%1$s%2$s".
			if ( preg_match( '/(?<![\d%])' . preg_quote( $shown, '/' ) . '(?!\d)/u', $text . ' ' . $plain ) ) {
				return true;
			}
			$bare = array_unique(
				array(
					(string) wc_format_decimal( $amount, $decimals ),
					(string) wc_format_decimal( $amount, $decimals, true ),
					(string) round( (float) $amount * pow( 10, $decimals ) ),
				)
			);
			if ( preg_match( '/(?:price|amount|total)[^<>{}]{0,40}?(?<![\d.,%])(?:' . implode( '|', array_map( 'preg_quote', $bare ) ) . ')(?![\d]|[.,]\d)/i', $text ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Every price of a product: its own, or its variations'.
	 *
	 * @param \WC_Product $product Product.
	 * @return string[]
	 */
	private static function prices_of( \WC_Product $product ): array {
		$prices = array( $product->get_price(), $product->get_regular_price() );
		if ( $product instanceof \WC_Product_Variable ) {
			foreach ( array( 'price', 'regular_price' ) as $kind ) {
				$prices = array_merge( $prices, array_values( $product->get_variation_prices()[ $kind ] ?? array() ) );
			}
		}
		return array_values( array_unique( array_filter( array_map( 'strval', $prices ) ) ) );
	}

	/**
	 * The amounts nobody may read for this product. A group has none of its own:
	 * its page lists the products in it, and those of the hidden ones count.
	 *
	 * @param \WC_Product $product Hidden product.
	 * @return string[]
	 */
	private function secrets_of( \WC_Product $product ): array {
		if ( ! $product->is_type( 'grouped' ) ) {
			return self::prices_of( $product );
		}
		$prices = array();
		foreach ( $product->get_children() as $id ) {
			$member = $this->gate->hides_product( (int) $id ) ? wc_get_product( $id ) : null;
			if ( $member instanceof \WC_Product ) {
				$prices = array_merge( $prices, self::prices_of( $member ) );
			}
		}
		return array_values( array_unique( $prices ) );
	}

	/**
	 * A block's markup, together with what it leaves for the foot of the page —
	 * the Mini-Cart prints its drawer there.
	 *
	 * @param string $block Block markup to render.
	 */
	private static function block_with_footer( string $block ): string {
		$waiting = static function (): array {
			$hook  = $GLOBALS['wp_filter']['wp_footer'] ?? null;
			$found = array();
			foreach ( $hook instanceof \WP_Hook ? $hook->callbacks : array() as $priority => $callbacks ) {
				foreach ( $callbacks as $key => $callback ) {
					$found[ $priority . ':' . $key ] = array( $callback['function'], $priority );
				}
			}
			return $found;
		};
		$before  = $waiting();
		$html    = do_blocks( $block );
		foreach ( array_diff_key( $waiting(), $before ) as $left ) {
			// Taken off again: a block that finds it waiting would not make a new one.
			remove_action( 'wp_footer', $left[0], $left[1] );
			ob_start();
			call_user_func( $left[0] );
			$html .= (string) ob_get_clean();
		}
		return $html;
	}

	/**
	 * What WooCommerce really prints for a hidden product: its page as a visitor
	 * gets it, its card in a product grid block, and the Mini-Cart holding it.
	 *
	 * The page is fetched over HTTP without a cookie, so it includes the theme, the
	 * page head and whatever cache answers visitors; a site that cannot call itself
	 * leaves it out. The Mini-Cart needs a cart, so it is tried only for a visitor
	 * (never somebody's saved cart) and only where a hidden product can be bought.
	 *
	 * @param \WC_Product $product  Hidden product.
	 * @param bool        $try_cart Whether to try the Mini-Cart as well.
	 * @return array<string,string> Surface => markup.
	 */
	private static function printed( \WC_Product $product, bool $try_cart ): array {
		$id    = (int) $product->get_id();
		$pages = array( 'grid_block' => do_blocks( '<!-- wp:woocommerce/handpicked-products {"products":[' . $id . ']} /-->' ) );
		if ( 'publish' === $product->get_status() ) {
			$answer = wp_remote_get(
				$product->get_permalink(),
				array(
					'timeout'   => 15,
					'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WooCommerce.Commenting.CommentHooks.MissingHookComment -- WordPress's own filter for a site calling itself.
				)
			);
			if ( 200 === (int) wp_remote_retrieve_response_code( $answer ) ) {
				$pages['product_page'] = (string) wp_remote_retrieve_body( $answer );
			}
		}
		if ( $try_cart && ! is_user_logged_in() && $product->is_type( 'simple' ) && $product->is_purchasable() && $product->is_in_stock() ) {
			wc_load_cart();
			if ( WC()->cart && WC()->cart->is_empty() && WC()->cart->add_to_cart( $id ) ) {
				$pages['mini_cart'] = self::block_with_footer( '<!-- wp:woocommerce/mini-cart {"hasHiddenPrice":false} /-->' );
				WC()->cart->empty_cart();
			}
		}
		return $pages;
	}

	/* ---------------- WP-CLI ---------------- */

	/**
	 * Scan given (or the first 20) products and report per-surface exposure.
	 *
	 * @param array $args Positional product IDs.
	 */
	public function cli_scan( $args ): void {
		$ids = ! empty( $args ) ? array_map( 'intval', $args ) : wc_get_products(
			array(
				'limit'  => 20,
				'return' => 'ids',
			)
		);
		$out = array(
			'hide_enabled'    => $this->gate->hide_enabled(),
			'catalog_enabled' => $this->gate->catalog_enabled(),
			'results'         => array_map( array( __CLASS__, 'scan_product' ), $ids ),
			'not_checked'     => self::out_of_scope(),
		);
		\WP_CLI::log( wp_json_encode( $out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
	}

	/**
	 * Create a test quote order for a product.
	 *
	 * @param array $args Positional: product ID.
	 */
	public function cli_quote( $args ): void {
		$pid = isset( $args[0] ) ? intval( $args[0] ) : 0;
		\WP_CLI::log( wp_json_encode( QuoteOrder::create_test_quote( $pid ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
	}

	/**
	 * The self-test itself, apart from how it is reported: every product whose
	 * price is HIDDEN from the visitor it runs as must be blank on price_html,
	 * structured data and the Store API product response, and the
	 * collection-data price range must be gone. For the first few of them, what
	 * WooCommerce prints is searched for the price itself (printed()).
	 *
	 * A product that targeting leaves priced is not a leak. The loop used to
	 * walk the whole catalogue and call every visible price one, so a shop that
	 * hides a single category was told its regression guard had failed on every
	 * product it sells openly — and learned to ignore the one command meant to
	 * be run after each WooCommerce update.
	 *
	 * @return array{failures:string[],unclear:string[],checked:int,skipped:int,active:bool,printed:string[]}
	 */
	public function selftest(): array {
		$failures = array();
		$unclear  = array();
		$checked  = 0;
		$open     = array();
		$shared   = null;
		$printed  = array();
		$active   = $this->gate->api_active();
		$ids      = wc_get_products(
			array(
				'limit'  => -1,
				'return' => 'ids',
			)
		);
		foreach ( $ids as $id ) {
			if ( ! $active || ! $this->gate->hides_price( (int) $id ) ) {
				$open[] = (int) $id;
			}
		}
		foreach ( array_diff( array_map( 'intval', $ids ), $open ) as $id ) {
			++$checked;
			$r = self::scan_product( $id );
			foreach ( $r['surfaces'] as $surface => $info ) {
				if ( ! empty( $info['exposed'] ) ) {
					$failures[] = "product {$id} ({$r['name']}): {$surface} exposed";
				}
			}
			$product = $checked <= self::PAGES ? wc_get_product( $id ) : null;
			$secrets = $product instanceof \WC_Product ? $this->secrets_of( $product ) : array();
			if ( ! $secrets ) {
				continue;
			}
			foreach ( self::printed( $product, ! in_array( 'mini_cart', $printed, true ) ) as $surface => $html ) {
				$printed[] = $surface;
				if ( ! self::names_price( $html, $secrets ) ) {
					continue;
				}
				// A page shows other products too, and one sold openly may cost the
				// same. That amount proves nothing either way.
				if ( 'product_page' === $surface && $open ) {
					$shared = $shared ?? self::amounts_of( $open );
					$own    = array_filter(
						$secrets,
						static function ( $price ) use ( $shared ) {
							return ! isset( $shared[ wc_format_decimal( $price, wc_get_price_decimals() ) ] );
						}
					);
					if ( ! self::names_price( $html, $own ) ) {
						$unclear[] = "product {$id} ({$r['name']}): its page shows an amount that is also the price of a product you sell openly. Look at the page as a logged-out visitor.";
						continue;
					}
				}
				$failures[] = "product {$id} ({$r['name']}): price printed in {$surface}";
			}
		}

		// With part of the catalogue open the range is the open products' own, and
		// belongs there (PriceQuery works it out over them alone).
		if ( $active && 'all' === $this->gate->hidden_scope()['mode'] ) {
			$req = new \WP_REST_Request( 'GET', '/wc/store/v1/products/collection-data' );
			$req->set_param( 'calculate_price_range', true );
			$cd = json_decode( wp_json_encode( rest_do_request( $req )->get_data() ), true );
			if ( is_array( $cd ) && ! empty( $cd['price_range'] ) ) {
				$failures[] = 'collection-data: price_range still exposed (' . wp_json_encode( $cd['price_range'] ) . ')';
			}
		}

		return array(
			'failures' => $failures,
			'unclear'  => $unclear,
			'checked'  => $checked,
			'skipped'  => count( $open ),
			'active'   => $active,
			'printed'  => array_values( array_unique( $printed ) ),
		);
	}

	/**
	 * Every price of these products, as keys.
	 *
	 * @param int[] $ids Product ids.
	 * @return array<string,true>
	 */
	private static function amounts_of( array $ids ): array {
		$amounts = array();
		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );
			foreach ( $product instanceof \WC_Product ? self::prices_of( $product ) : array() as $price ) {
				$amounts[ wc_format_decimal( $price, wc_get_price_decimals() ) ] = true;
			}
		}
		return $amounts;
	}

	/**
	 * Regression guardrail: assert every hidden product is blanked across
	 * price_html, structured data, the Store API product response AND the
	 * collection-data price-range aggregation. Non-zero exit on any leak — run
	 * per WC update.
	 */
	public function cli_selftest(): void {
		$result   = $this->selftest();
		$failures = $result['failures'];

		if ( ! $result['active'] ) {
			// Not a pass: with hiding off every price is on show, and this command
			// has always answered that with a non-zero exit.
			\WP_CLI::error( 'PriceVeil self-test FAILED — price hiding is switched off, or does not apply to a logged-out visitor, so every price is visible. Nothing was tested.' );
			return;
		}
		if ( $result['checked'] > 0 && ! in_array( 'product_page', $result['printed'], true ) ) {
			\WP_CLI::warning( 'The product pages were not read: this site could not open its own addresses. Look at one hidden product as a logged-out visitor.' );
		}
		foreach ( $result['unclear'] as $note ) {
			\WP_CLI::warning( $note );
		}
		if ( empty( $failures ) ) {
			\WP_CLI::success( sprintf( 'PriceVeil self-test PASSED — %1$d hidden products, 0 leaks across all server-reachable surfaces (%2$d products are not hidden by your rules and were not tested).', $result['checked'], $result['skipped'] ) );
			return;
		}
		foreach ( $failures as $f ) {
			\WP_CLI::warning( $f );
		}
		\WP_CLI::error( sprintf( 'PriceVeil self-test FAILED — %d leak(s).', count( $failures ) ) );
	}
}
