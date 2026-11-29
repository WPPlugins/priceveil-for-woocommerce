<?php
/**
 * Leak Scanner / Health Check. Scope-bounded self-test: inspects the surfaces it
 * can reach server-side (price_html, core structured data, the internal Store API)
 * and reports exposure — never claims "all clear", always lists what it cannot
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
	 * collection-data price range must be gone.
	 *
	 * A product that targeting leaves priced is not a leak. The loop used to
	 * walk the whole catalogue and call every visible price one, so a shop that
	 * hides a single category was told its regression guard had failed on every
	 * product it sells openly — and learned to ignore the one command meant to
	 * be run after each WooCommerce update.
	 *
	 * @return array{failures:string[],checked:int,skipped:int,active:bool}
	 */
	public function selftest(): array {
		$failures = array();
		$checked  = 0;
		$skipped  = 0;
		$active   = $this->gate->api_active();
		$ids      = wc_get_products(
			array(
				'limit'  => -1,
				'return' => 'ids',
			)
		);
		foreach ( $ids as $id ) {
			if ( ! $active || ! $this->gate->hides_product( (int) $id ) ) {
				++$skipped;
				continue;
			}
			++$checked;
			$r = self::scan_product( $id );
			foreach ( $r['surfaces'] as $surface => $info ) {
				if ( ! empty( $info['exposed'] ) ) {
					$failures[] = "product {$id} ({$r['name']}): {$surface} exposed";
				}
			}
		}

		if ( $active ) {
			$req = new \WP_REST_Request( 'GET', '/wc/store/v1/products/collection-data' );
			$req->set_param( 'calculate_price_range', true );
			$cd = json_decode( wp_json_encode( rest_do_request( $req )->get_data() ), true );
			if ( is_array( $cd ) && ! empty( $cd['price_range'] ) ) {
				$failures[] = 'collection-data: price_range still exposed (' . wp_json_encode( $cd['price_range'] ) . ')';
			}
		}

		return array(
			'failures' => $failures,
			'checked'  => $checked,
			'skipped'  => $skipped,
			'active'   => $active,
		);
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
