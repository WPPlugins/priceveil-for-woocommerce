<?php
/**
 * Uninstall (free build; WordPress runs this standalone). The pro build ships
 * no uninstall.php — Freemius' deployment processor rejects it — and cleans up
 * through the SDK's after_uninstall hook instead. Both paths call the same
 * idempotent routine in includes/uninstall-cleanup.php.
 *
 * @package PriceVeil
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/includes/uninstall-cleanup.php';

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $priceveil_site_id ) {
		switch_to_blog( (int) $priceveil_site_id );
		priceveil_uninstall_cleanup();
		restore_current_blog();
	}
} else {
	priceveil_uninstall_cleanup();
}
