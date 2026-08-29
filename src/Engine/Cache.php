<?php
/**
 * Cache safety. Hiding is cache-SAFE by design (prices are stripped server-side, so
 * cached HTML/JSON never contains a price). The only risk is STALE cache from before
 * activation / a settings change, so we flush the common layers on those events.
 * Edge caches (Cloudflare APO, Varnish) live outside WP — surfaced via edge_notes().
 *
 * @package ErenLabs\PriceVeil
 */

namespace ErenLabs\PriceVeil\Engine;

use ErenLabs\PriceVeil\Support\Gate;

defined( 'ABSPATH' ) || exit;

final class Cache {

	public function __construct( Gate $gate ) {
		// Flush whenever the settings change (the admin screen fires this).
		add_action( $gate->id( 'settings_saved' ), array( __CLASS__, 'purge_all' ) );
	}

	/**
	 * Purge page caches + WooCommerce product/transient caches. Safe to repeat.
	 */
	public static function purge_all(): void {
		if ( function_exists( 'wc_delete_product_transients' ) ) {
			wc_delete_product_transients();
		}
		if ( class_exists( 'WC_Cache_Helper' ) ) {
			\WC_Cache_Helper::get_transient_version( 'product', true );
		}
		do_action( 'litespeed_purge_all' );
		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
		}
		if ( function_exists( 'w3tc_flush_all' ) ) {
			w3tc_flush_all();
		}
		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			wp_cache_clear_cache();
		}
		do_action( 'sg_cachepress_purge_cache' );
		do_action( 'cloudflare_purge_everything' );
		wp_cache_flush();
	}

	/**
	 * Surfaces that live outside WP and must be configured manually.
	 *
	 * @return string[]
	 */
	public static function edge_notes(): array {
		return array(
			__( 'Cloudflare APO / "Cache Everything": exclude /wp-json/wc/store/* and product pages, or rely on the WooCommerce cookie bypass — verify a primed page is not served to anonymous visitors.', 'priceveil-for-woocommerce' ),
			__( 'Varnish / host FastCGI cache: ensure product + Store API responses are purged after activating or changing settings.', 'priceveil-for-woocommerce' ),
			__( 'Hiding is applied server-side, so a freshly cached page never contains a price; the only risk is cache primed BEFORE activation — purge once after enabling.', 'priceveil-for-woocommerce' ),
		);
	}
}
