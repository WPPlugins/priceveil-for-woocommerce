<?php
/**
 * Plugin bootstrap. The ONLY place that wires the shared core to this plugin.
 * Core references here are rewritten to the prefixed namespace by Strauss at build.
 *
 * @package ErenLabs\PriceVeil
 */

namespace ErenLabs\PriceVeil;

use ErenLabs\PriceVeil\Engine\Cache;
use ErenLabs\PriceVeil\Support\Settings;
use ErenLabs\PriceVeil\Vendor\Hakki\WooCore\Core;
use ErenLabs\PriceVeil\Vendor\Hakki\WooCore\Migration\Runner;

defined( 'ABSPATH' ) || exit;

final class Bootstrap {

	private const SLUG = 'priceveil-for-woocommerce';

	/** @var Core|null */
	private static $core = null;

	/**
	 * Build (or fetch) the shared core for this plugin. Core::boot() also
	 * declares HPOS + checkout-blocks compatibility.
	 */
	public static function core(): Core {
		if ( null === self::$core ) {
			self::$core = Core::boot(
				array(
					'slug'         => self::SLUG,
					'file'         => defined( 'PRICEVEIL_FILE' ) ? PRICEVEIL_FILE : __FILE__,
					'version'      => defined( 'PRICEVEIL_VERSION' ) ? PRICEVEIL_VERSION : '0.0.0',
					'group'        => 'b2b',
					'requires_woo' => true,
					'min_woo'      => '8.0',
					// Freemius later supplies the 'can' resolver (licence check).
				)
			);
		}
		return self::$core;
	}

	/**
	 * Is PriceVeil running as a module inside another product, rather than as
	 * a plugin of its own?
	 *
	 * A host that bundles this code and loads it itself defines
	 * PRICEVEIL_EMBEDDED before including the main file. The module then leaves
	 * to the host everything that belongs to a product, not to the price-hiding
	 * engine: licensing (the SDK is not loaded, and the licence question is the
	 * host's to answer on the `can` filter), the Upgrade and Help screens, the
	 * review request, and the links to this plugin's own product and support
	 * pages. The engine itself runs exactly as it does standalone, and the host
	 * shapes it through the documented filters (docs/EMBEDDING.md) - never by
	 * editing it.
	 */
	public static function embedded(): bool {
		return defined( 'PRICEVEIL_EMBEDDED' ) && PRICEVEIL_EMBEDDED;
	}

	/**
	 * Does this install show the Help & FAQ screen?
	 *
	 * Always as a plugin of its own. As a module only when the host asks for
	 * it: a host has its own help and support, but may want these answers too,
	 * in its own words (priceveil_help_faq) and with its own support address
	 * (priceveil_support_url).
	 */
	public static function has_help(): bool {
		if ( ! self::embedded() ) {
			return true;
		}

		/**
		 * Whether the Help & FAQ screen exists while PriceVeil runs as a module.
		 *
		 * @param bool $show Hidden by default.
		 */
		return (bool) apply_filters( 'priceveil_embedded_help', false );
	}

	/**
	 * Entry point called from the main plugin file.
	 */
	public static function init(): void {
		$core = self::core();

		// Free self-guard: if the pro counterpart is active, do not bootstrap at all.
		if ( ! $core->should_boot() ) {
			return;
		}

		// Boot the product only when WooCommerce is present and recent enough.
		$core->guard()->boot_when_ready(
			static function ( Core $core ) {
				( new Plugin( $core ) )->run();
			}
		);
	}

	/**
	 * Activation: grant capabilities, seed defaults, purge caches primed before
	 * activation, run migrations. HPOS-safe, idempotent.
	 */
	public static function activate(): void {
		$core = self::core();
		$core->caps()->grant( array( $core->id( 'manage' ) ) );
		// When this shop started using the plugin. The review engine measures days
		// of use against it, and an install that predates the stamp backfills it
		// from its first quote request rather than starting the clock again.
		// add_option, not update_option: re-activating must not restart the clock.
		$first = add_option( $core->id( 'activated_at' ), time(), '', false );
		// The first activation takes every price and the buy buttons off the shop.
		// The admin says so until somebody has seen it (SettingsPage).
		if ( $first && ! self::embedded() ) {
			add_option( $core->id( 'first_run' ), '1', '', false );
		}
		( new Settings( $core ) )->seed_defaults();
		Cache::purge_all();
		self::migrations( $core )->run();
	}

	/**
	 * Migration registry. Add one step per schema change; steps run in version
	 * order, exactly once, under an atomic lock.
	 */
	public static function migrations( Core $core ): Runner {
		return $core->migrations()->add(
			'0.1.0',
			static function () {
				// First release: options only, no schema to migrate.
				return true;
			}
		);
	}
}
