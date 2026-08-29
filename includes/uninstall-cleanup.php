<?php
/**
 * Shared uninstall cleanup: removes the plugin's options, user meta, capability
 * and scheduled events. Called from two places so it runs no matter how the
 * plugin is removed:
 *
 *   - the free build's uninstall.php (WordPress fires it standalone), and
 *   - the Freemius `after_uninstall` hook (the pro build ships no uninstall.php,
 *     because the Freemius deployment processor requires it be absent).
 *
 * Runs standalone (plugin not bootstrapped), so it must NOT reference the scoped
 * core namespace — identifiers are derived from the literal slug prefix, matching
 * Core::id()/prefix() exactly. The function is idempotent, so running it twice is
 * harmless.
 *
 * @package PriceVeil
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'priceveil_sibling_install_exists' ) ) {
	/**
	 * Free/Pro co-install guard (ledger S-4): is another on-disk install of this
	 * plugin (the separately distributed free or pro build, in a different
	 * folder) present besides THIS one? The shared options/caps/cron still belong
	 * to it, so cleanup falls to the LAST uninstall. Disk presence,
	 * realpath-normalized, is the signal (not the active_plugins list, which bulk
	 * deactivation can confuse); a symlinked sole install can never read as its
	 * own sibling.
	 *
	 * @return bool
	 */
	function priceveil_sibling_install_exists() {
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			return false;
		}
		$priceveil_self = realpath( dirname( __DIR__ ) );
		if ( ! $priceveil_self ) {
			return false;
		}
		$priceveil_mains = glob( WP_PLUGIN_DIR . '/*/priceveil-for-woocommerce.php' );
		if ( ! is_array( $priceveil_mains ) ) {
			return false;
		}
		foreach ( $priceveil_mains as $priceveil_main ) {
			$priceveil_dir = realpath( dirname( $priceveil_main ) );
			if ( $priceveil_dir && $priceveil_dir !== $priceveil_self ) {
				return true;
			}
		}
		return false;
	}
}

if ( ! function_exists( 'priceveil_uninstall_cleanup' ) ) {
	/**
	 * Remove every trace of the plugin from the database for the CURRENT site.
	 * The multisite fan-out lives in the callers (uninstall.php loops per site;
	 * the Freemius after_uninstall hook fires in the network context). Order and
	 * product meta written into WooCommerce data stays — it documents real
	 * transactions.
	 */
	function priceveil_uninstall_cleanup() {
		// Free/Pro co-install: the sibling build shares options/caps/cron — the
		// LAST uninstall cleans up.
		if ( priceveil_sibling_install_exists() ) {
			return;
		}

		global $wpdb;
		$prefix = 'priceveil_for_woocommerce_';

		// Every option this plugin ever wrote is slug-prefixed (Core::id()).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall-scope cleanup by prefix.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) );

		// User meta (e.g. the Pro customer-group assignment) is prefixed the same way.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall-scope cleanup by prefix.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) );

		// Capabilities granted on activation (slug-scoped — matches Core::id()).
		foreach ( array_keys( (array) wp_roles()->roles ) as $role_key ) {
			$role = get_role( $role_key );
			if ( $role && $role->has_cap( $prefix . 'manage' ) ) {
				$role->remove_cap( $prefix . 'manage' );
			}
		}

		// Scheduled events: clear EVERY cron hook carrying our prefix (no guessed names).
		foreach ( (array) _get_cron_array() as $timestamp => $hooks ) {
			foreach ( (array) $hooks as $hook => $events ) {
				if ( 0 === strpos( (string) $hook, $prefix ) ) {
					wp_clear_scheduled_hook( $hook );
				}
			}
		}

		wp_cache_flush(); // The direct DELETE bypassed the options cache.
	}
}
