<?php
/**
 * Plugin Name:       PriceVeil – Hide Prices & Request a Quote for WooCommerce
 * Plugin URI:        https://erenlabs.net/plugins/priceveil/
 * Description:       Leak-tested price hiding for WooCommerce: hides prices across the storefront, Store API, structured data and more, and lets customers request a quote instead of buying.
 * Version:           1.0.10
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            Eren Labs
 * Author URI:        https://erenlabs.net
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       priceveil-for-woocommerce
 * Domain Path:       /languages
 * WC requires at least: 8.0
 * WC tested up to:   11.2
 *
 * @package ErenLabs\PriceVeil
 *
 */

defined( 'ABSPATH' ) || exit;

// defined()/function_exists() guards throughout this file: the free and Pro builds
// are separate installable artifacts of the SAME plugin. While Freemius switches a
// site from free to Pro, both can briefly be installed together; the guards keep
// that window free of redeclaration fatals and "already defined" notices so the
// plugins_loaded yield (Core::should_boot) can run.
if ( ! defined( 'PRICEVEIL_VERSION' ) ) {
	define( 'PRICEVEIL_VERSION', '1.0.10' );
	define( 'PRICEVEIL_FILE', __FILE__ );
	define( 'PRICEVEIL_DIR', plugin_dir_path( __FILE__ ) );
	define( 'PRICEVEIL_URL', plugin_dir_url( __FILE__ ) );
	define( 'PRICEVEIL_BASENAME', plugin_basename( __FILE__ ) );
}



// Composer autoload (built artifact ships its own; dev uses monorepo vendor).
$priceveil_autoload = __DIR__ . '/vendor/autoload.php';
if ( is_readable( $priceveil_autoload ) ) {
	require $priceveil_autoload;
} else {
	// A build without vendor/ would otherwise be a silent no-op — say so.
	add_action(
		'admin_notices',
		static function () {
			if ( current_user_can( 'manage_options' ) ) {
				printf(
					'<div class="notice notice-error"><p>%s</p></div>',
					esc_html__( 'PriceVeil for WooCommerce: vendor/autoload.php is missing — this is an incomplete build. Reinstall the plugin from a release zip (or run composer install in development).', 'priceveil-for-woocommerce' )
				);
			}
		}
	);
}

// Uninstall cleanup. The free build also ships uninstall.php (WordPress.org
// runs it standalone); the pro build ships none — the Freemius deployment
// processor requires uninstall.php be absent — so it cleans up through the
// SDK's after_uninstall hook instead. The routine is idempotent. Loaded in
// BOTH builds because the free uninstall.php needs the function too.
require_once __DIR__ . '/includes/uninstall-cleanup.php';

/**
 * Shipped translation languages (native names), in display order. The plugin
 * ships catalogs for these; WordPress serves any additional community language
 * pack too, and untranslated strings fall back to the English source.
 *
 * @return array<string,string> locale => native label
 */
if ( ! function_exists( 'priceveil_locales' ) ) :
	function priceveil_locales() {
		return (array) apply_filters(
			'priceveil_locales',
			array(
				'en_US' => 'English',
				'tr_TR' => 'Türkçe',
				'es_ES' => 'Español',
				'de_DE' => 'Deutsch',
				'fr_FR' => 'Français',
				'it_IT' => 'Italiano',
				'pt_BR' => 'Português (Brasil)',
				'ar'    => 'العربية',
			)
		);
	}
endif;

/**
 * Switcher options: 'auto' (follow the site/browser) plus every shipped locale.
 *
 * @return array<string,string>
 */
if ( ! function_exists( 'priceveil_available_locales' ) ) :
	function priceveil_available_locales() {
		return array_merge( array( 'auto' => __( 'Automatic', 'priceveil-for-woocommerce' ) ), priceveil_locales() );
	}
endif;

/**
 * Reduce any locale to the closest SHIPPED locale, or 'en_US' when nothing
 * matches — this is the "understand the language automatically, else English"
 * rule. Exact match wins, then a two-letter language match (de_AT -> de_DE).
 *
 * @param string $locale Locale code (e.g. de_DE, es_MX, ja).
 * @return string A shipped locale.
 */
if ( ! function_exists( 'priceveil_match_locale' ) ) :
	function priceveil_match_locale( $locale ) {
		$known = array_keys( priceveil_locales() );
		if ( in_array( $locale, $known, true ) ) {
			return $locale;
		}
		$lang = strtolower( substr( (string) $locale, 0, 2 ) );
		foreach ( $known as $k ) {
			if ( strtolower( substr( $k, 0, 2 ) ) === $lang ) {
				return $k;
			}
		}
		return 'en_US';
	}
endif;

/**
 * The current admin user's per-plugin language preference ('auto' = site).
 *
 * @return string
 */
if ( ! function_exists( 'priceveil_user_locale_pref' ) ) :
	function priceveil_user_locale_pref() {
		$pref = get_user_meta( get_current_user_id(), 'priceveil_locale', true );
		return ( $pref && array_key_exists( $pref, priceveil_available_locales() ) ) ? $pref : 'auto';
	}
endif;

/**
 * The locale actually shown for this plugin in wp-admin: the user's explicit
 * choice, or the closest shipped match to the site language.
 *
 * @return string
 */
if ( ! function_exists( 'priceveil_effective_locale' ) ) :
	function priceveil_effective_locale() {
		$pref = priceveil_user_locale_pref();
		// determine_locale(), not get_locale(): WordPress's OWN per-user profile
		// language is what actually renders wp-admin, and get_locale() cannot see it.
		// Reading the site language left an admin whose profile is Arabic reading
		// Arabic strings -- the just-in-time loader resolves them under
		// determine_locale() -- inside a left-to-right layout, and told them the
		// wrong language in the switcher. Measured: site en_US, profile ar,
		// get_locale() en_US and determine_locale() ar. The sibling plugin fixed
		// this in the same function.
		$site = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
		return ( 'auto' !== $pref ) ? $pref : priceveil_match_locale( $site );
	}
endif;

/**
 * @param string $locale Locale code.
 * @return bool Whether the locale is right-to-left.
 */
if ( ! function_exists( 'priceveil_is_rtl_locale' ) ) :
	function priceveil_is_rtl_locale( $locale ) {
		return in_array( strtolower( substr( (string) $locale, 0, 2 ) ), array( 'ar', 'he', 'fa', 'ur', 'ps' ), true );
	}
endif;

// Apply the per-user language override to OUR text domain only — the rest of
// wp-admin and every other plugin keep the site language.
add_filter(
	'plugin_locale',
	static function ( $locale, $domain ) {
		if ( 'priceveil-for-woocommerce' === $domain ) {
			$pref = priceveil_user_locale_pref();
			if ( 'auto' !== $pref ) {
				return $pref;
			}
		}
		return $locale;
	},
	10,
	2
);

// Load translations. 'auto' lets WordPress pick (site/user locale, with wp.org
// language packs); an explicit choice loads the matching bundled/pack catalog
// under the current locale key so lookups hit it (WP 6.5+ stores per-locale).
add_action(
	'init',
	static function () {
		$domain = 'priceveil-for-woocommerce';
		$pref   = priceveil_user_locale_pref();
		if ( 'auto' === $pref ) {
			// Deliberately NOT the wp.org-discouraged plugin-textdomain auto-loader
			// (WordPress serves directory translations just in time since WP 4.6).
			// One explicit load_textdomain() at init does the same job — WP_LANG_DIR/plugins
			// first so an official language pack always wins over a bundled
			// catalog (the pro build's), filed under the current locale key so
			// WP 6.5+ per-locale lookups hit it.
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- 'plugin_locale' is a core hook, re-applied here because we no longer call the loader that would.
			$locale = apply_filters( 'plugin_locale', determine_locale(), $domain );
			if ( 'en_US' === $locale ) {
				return; // English IS the source text; there is no catalog to load.
			}
			$current = determine_locale();
			foreach ( array(
				WP_LANG_DIR . '/plugins/' . $domain . '-' . $locale . '.mo',
				PRICEVEIL_DIR . 'languages/' . $domain . '-' . $locale . '.mo',
			) as $mofile ) {
				if ( file_exists( $mofile ) ) {
					load_textdomain( $domain, $mofile, $current );
					break;
				}
			}
			return;
		}
		unload_textdomain( $domain );
		if ( 'en_US' !== $pref ) {
			$current = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
			foreach ( array(
				PRICEVEIL_DIR . 'languages/' . $domain . '-' . $pref . '.mo',
				WP_LANG_DIR . '/plugins/' . $domain . '-' . $pref . '.mo',
			) as $mofile ) {
				if ( file_exists( $mofile ) ) {
					load_textdomain( $domain, $mofile, $current );
					break;
				}
			}
		}
	},
	0
);

// Only this plugin's own namespace is referenced here, so the scoper never has to
// touch the main file. All core references live under src/ (which Strauss rewrites).
if ( class_exists( '\\ErenLabs\\PriceVeil\\Bootstrap' ) ) {
	register_activation_hook( __FILE__, array( '\\ErenLabs\\PriceVeil\\Bootstrap', 'activate' ) );
	\ErenLabs\PriceVeil\Bootstrap::init();
}
