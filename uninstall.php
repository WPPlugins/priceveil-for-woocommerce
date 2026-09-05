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

// The multisite fan-out used to live here. It moved into the routine itself,
// because the pro build ships no uninstall.php and reaches that routine through
// Freemius's after_uninstall hook -- so the loop in this file never ran for the
// build most customers have. Looping here as well would fan out N x N.
priceveil_uninstall_cleanup();
