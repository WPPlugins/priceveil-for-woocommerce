<?php
/**
 * The product. Everything here runs only after the activation guard confirmed
 * WooCommerce is present and recent enough. One Gate drives every hide decision;
 * ten engines cover the leak surfaces; the quote flow turns hidden prices into
 * inquiries instead of dead ends.
 *
 * @package ErenLabs\PriceVeil
 */

namespace ErenLabs\PriceVeil;

use ErenLabs\PriceVeil\Admin\HelpPage;
use ErenLabs\PriceVeil\Admin\Notices;
use ErenLabs\PriceVeil\Admin\Review;
use ErenLabs\PriceVeil\Admin\SettingsPage;
use ErenLabs\PriceVeil\Engine\Cache;
use ErenLabs\PriceVeil\Engine\CartHider;
use ErenLabs\PriceVeil\Engine\CatalogMode;
use ErenLabs\PriceVeil\Engine\Compat;
use ErenLabs\PriceVeil\Engine\EmailHider;
use ErenLabs\PriceVeil\Engine\GraphqlHider;
use ErenLabs\PriceVeil\Engine\LegacyRestHider;
use ErenLabs\PriceVeil\Engine\PriceHider;
use ErenLabs\PriceVeil\Engine\PriceQuery;
use ErenLabs\PriceVeil\Engine\StoreApiHider;
use ErenLabs\PriceVeil\Engine\ThirdpartySchema;
use ErenLabs\PriceVeil\Health\Scanner;
use ErenLabs\PriceVeil\Quote\QuoteOrder;
use ErenLabs\PriceVeil\Quote\RequestForm;
use ErenLabs\PriceVeil\Support\Gate;
use ErenLabs\PriceVeil\Support\Settings;
use ErenLabs\PriceVeil\Vendor\Hakki\WooCore\Core;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	/** @var Core */
	private $core;

	public function __construct( Core $core ) {
		$this->core = $core;
	}

	public function run(): void {
		// Ensure migrations are current even if the activation hook was bypassed
		// (manual FTP upload, site clone).
		Bootstrap::migrations( $this->core )->run();

		$settings = new Settings( $this->core );
		$gate     = new Gate( $this->core, $settings );

		// Quote order status must exist before anything renders or dispatches.
		new QuoteOrder();

		// Price-hiding engines (the actual product). One Gate drives every decision.
		new PriceHider( $gate );
		new PriceQuery( $gate );
		new StoreApiHider( $gate );
		new CartHider( $gate );
		new CatalogMode( $gate );
		new EmailHider( $gate );
		new LegacyRestHider( $gate );
		new ThirdpartySchema( $gate );
		new GraphqlHider( $gate );
		new Compat( $gate );
		new Cache( $gate );

		// Quote request flow (button + form + secured public endpoint).
		new RequestForm( $this->core, $gate );

		// Admin: settings + coverage panel, Help & FAQ.
		new SettingsPage( $this->core, $settings );
		new HelpPage( $this->core );

		// Keep our own branded screens free of third-party notice clutter.
		if ( is_admin() ) {
			new Notices( $this->core );
			// Bundled in a host product there is no plugin of this name to review
			// on WordPress.org: the ask is the host's to make, on its own listing.
			if ( ! Bootstrap::embedded() ) {
				new Review( $this->core );
			}
		}

		// Health scanner + WP-CLI regression guard.
		new Scanner( $gate );

	}
}
