<?php
/**
 * Help & FAQ screen. Answers the questions that otherwise become support
 * tickets — grouped, search-free (native <details> accordions, no JS).
 * The FREE build documents free behaviour only; Pro usage entries live inside
 * a premium region so the free artifact carries zero Pro surface (the Upgrade
 * page is the single allowed pointer).
 *
 * @package ErenLabs\PriceVeil
 */

namespace ErenLabs\PriceVeil\Admin;

use ErenLabs\PriceVeil\Admin\Ui;
use ErenLabs\PriceVeil\Bootstrap;
use ErenLabs\PriceVeil\Vendor\Hakki\WooCore\Core;

defined( 'ABSPATH' ) || exit;

final class HelpPage {

	/** @var Core */
	private $core;

	/** @var string Hook suffix of the help screen (set on admin_menu). */
	private $hook = '';

	public function __construct( Core $core ) {
		$this->core = $core;

		add_action( 'admin_menu', array( $this, 'menu' ), 20 );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
	}

	private function cap(): string {
		return current_user_can( $this->core->id( 'manage' ) ) ? $this->core->id( 'manage' ) : 'manage_woocommerce';
	}

	public function menu(): void {
		// As a module of another product the screen exists only when the host
		// asked for it (Bootstrap::has_help()). Decided here, when the menu is
		// built, so a host may add its filter any time before that.
		if ( ! Bootstrap::has_help() ) {
			return;
		}
		$this->hook = (string) add_submenu_page(
			$this->core->slug(),
			__( 'PriceVeil Help & FAQ', 'priceveil-for-woocommerce' ),
			__( 'Help & FAQ', 'priceveil-for-woocommerce' ),
			$this->cap(),
			$this->core->slug() . '-help',
			array( $this, 'render' )
		);
	}

	/**
	 * @param string $hook Current admin page hook.
	 */
	public function assets( string $hook ): void {
		if ( '' !== $this->hook && $hook === $this->hook ) {
			$assets = $this->core->assets();
			$assets->style( 'admin', 'assets/admin.css' );
			$assets->script( 'admin', 'assets/admin.js' );
		}
	}

	/**
	 * FAQ content: section title => list of [question, answer] pairs.
	 * Answers are plain text (escaped on output); keep them complete enough
	 * that the reader never needs a second source.
	 *
	 * @return array<string,array<int,array{0:string,1:string}>>
	 */
	private function sections(): array {
		$sections = array();

		$sections[ __( 'Getting started', 'priceveil-for-woocommerce' ) ] = array(
			array(
				__( 'What happens right after I activate the plugin?', 'priceveil-for-woocommerce' ),
				__( 'Price hiding and catalog mode switch ON immediately for the whole catalog: prices disappear from the storefront and every machine-readable surface, add-to-cart buttons are removed, and a "Request a quote" button with a form appears on product pages. Every switch lives under WooCommerce → PriceVeil.', 'priceveil-for-woocommerce' ),
			),
			array(
				__( 'How do I change the text shown instead of the price?', 'priceveil-for-woocommerce' ),
				__( 'WooCommerce → PriceVeil → "Hidden price label". The quote button text is configurable on the same screen. Both are translatable strings, so multilingual plugins can translate them too.', 'priceveil-for-woocommerce' ),
			),
			array(
				__( 'Can logged-in customers see prices while guests cannot?', 'priceveil-for-woocommerce' ),
				__( 'Yes. Set "Hide prices for" to "Guests only" — visitors see the hidden-price label, while any logged-in user gets normal prices and can buy as usual.', 'priceveil-for-woocommerce' ),
			),
			array(
				__( 'Does it work with my theme and with block themes?', 'priceveil-for-woocommerce' ),
				__( 'Yes. Classic themes render prices through WooCommerce template filters, which we cover. Block themes fetch prices as raw JSON from the Store API — PriceVeil blanks the numeric fields inside those responses on the server, which is exactly the surface most price-hiding plugins miss. The engine is verified against Storefront, Twenty Twenty-Four/Five, Astra, GeneratePress, Kadence, OceanWP, Botiga, Flatsome and Elementor.', 'priceveil-for-woocommerce' ),
			),
		);

		$sections[ __( 'What exactly is hidden (coverage)', 'priceveil-for-woocommerce' ) ] = array(
			array(
				__( 'Which surfaces does PriceVeil cover?', 'priceveil-for-woocommerce' ),
				__( 'Storefront price HTML (single product, shop loop, related, grouped, variable ranges, the inline variation JSON), the Store API used by block themes (product prices, price_html, collection price-range, cart totals), WooCommerce core JSON-LD structured data plus Rank Math / Yoast / All in One SEO / SASWP product schema, the WooCommerce REST API (wc/v3 and wc/v2), GraphQL (WPGraphQL / WooGraphQL), the classic cart, mini-cart and checkout, and quote-order emails and My Account views. The full live list is on the settings screen under "Coverage & health".', 'priceveil-for-woocommerce' ),
			),
			array(
				__( 'Are the numbers really removed, or just hidden with CSS?', 'priceveil-for-woocommerce' ),
				__( 'Removed server-side, before the HTML or JSON leaves your server. View-source, cached copies and API responses contain no price at all. CSS-based hiding (what many plugins do) leaves the numbers one right-click away — PriceVeil never relies on it.', 'priceveil-for-woocommerce' ),
			),
			array(
				__( 'Can someone read prices through the REST API with an API key?', 'priceveil-for-woocommerce' ),
				__( 'The WooCommerce REST API (wc/v3 and wc/v2) is your own back-office API, not a storefront. A caller who can edit products and signs in with a Read/Write or Write API key, an application password or their own login — you, your staff, your stock or accounting software — gets real prices, so those tools keep working. A Read-only API key gets blank price fields whoever it belongs to, and so does any key or login of a user who is not allowed to edit products; neither can filter or sort the list by price. To blank prices for every caller, a developer can return false from the priceveil_for_woocommerce_rest_prices_for_staff filter. The public Store API that themes use never returns a hidden price.', 'priceveil-for-woocommerce' ),
			),
			array(
				__( 'What is NOT covered automatically?', 'priceveil-for-woocommerce' ),
				__( 'Three things, by design: (1) product feed plugins (Google Shopping / CTX Feed and similar) exist to export prices — disable feeds while in quote mode; (2) custom theme or snippet code that calls $product->get_price() directly and prints the raw number bypasses display filters — check custom templates once; (3) edge caches primed BEFORE activation can keep serving old HTML — purge them once after enabling. The settings screen lists these same items under "Check manually".', 'priceveil-for-woocommerce' ),
			),
			array(
				__( 'How can I PROVE nothing leaks on my site?', 'priceveil-for-woocommerce' ),
				__( 'If you have WP-CLI, run "wp priceveil selftest". It walks every product across every server-reachable surface (price HTML, structured data, Store API product + collection price-range) and exits with an error listing any leak. Run it after every WooCommerce update. "wp priceveil scan" prints a detailed per-product report.', 'priceveil-for-woocommerce' ),
			),
			array(
				__( 'Does hiding apply inside wp-admin too?', 'priceveil-for-woocommerce' ),
				__( 'No — you and your staff always see full prices in the WordPress admin, including order screens and reports. Hiding applies to the storefront and public APIs only.', 'priceveil-for-woocommerce' ),
			),
		);

		$sections[ __( 'Quote requests', 'priceveil-for-woocommerce' ) ] = array(
			array(
				__( 'Where do quote requests end up?', 'priceveil-for-woocommerce' ),
				__( 'Each request becomes a native WooCommerce order with the special "Quote Request" status: you see it in WooCommerce → Orders like any order, but it is never counted as revenue, never marked paid, and never appears in sales reports. No extra tables are created and HPOS (High-Performance Order Storage) is fully supported.', 'priceveil-for-woocommerce' ),
			),
			array(
				__( 'Who gets notified of a new request, and how do I reply?', 'priceveil-for-woocommerce' ),
				__( 'Two emails go out instantly: one to the address set under "Notification email" (defaults to the site admin email) with Reply-To set to the customer — so answering is literally hitting Reply — and a confirmation to the customer that includes their personal quote-tracking link.', 'priceveil-for-woocommerce' ),
			),
			array(
				__( 'What is the quote link the customer receives?', 'priceveil-for-woocommerce' ),
				__( 'Each request has a private tracking page secured by a long secret key in the URL (the same mechanism WooCommerce uses for guest order pages) — no account needed. While the request is pending it shows the items without prices; when you send a priced quote it shows your prices with Accept and Decline buttons. The link is in the customer\'s confirmation email, and you can copy it from the order screen.', 'priceveil-for-woocommerce' ),
			),
			array(
				__( 'Does the quote link require login or email verification?', 'priceveil-for-woocommerce' ),
				__( 'No — deliberately. B2B quotes get forwarded inside companies, and a login wall kills deals. While the order is in the quote flow, the secret key in the URL is the only credential (the same trust model as a password-reset link); WooCommerce\'s guest email-verification prompt is suppressed. The page shows only items, prices and a name, accepting still leads to payment, and an expired quote link stops working. Once the quote becomes a payable or paid order, WooCommerce\'s normal guest protections apply again.', 'priceveil-for-woocommerce' ),
			),
			array(
				__( 'How is the public form protected from spam?', 'priceveil-for-woocommerce' ),
				__( 'Three layers: a WordPress nonce (blocks cross-site posts), a honeypot field invisible to humans (bots that fill it are silently dropped), and a per-IP rate limit (default 5 submissions per 10 minutes, filterable via the rate_limit hook). No CAPTCHA is needed for typical stores.', 'priceveil-for-woocommerce' ),
			),
			array(
				__( 'Can I place the quote form somewhere else (landing page, custom layout)?', 'priceveil-for-woocommerce' ),
				__( 'Yes — use the [priceveil_form product_id="123"] shortcode on any page or post. Without product_id it picks up the current product on product pages.', 'priceveil-for-woocommerce' ),
			),
			array(
				__( 'Can I keep purchasing enabled and still collect quotes?', 'priceveil-for-woocommerce' ),
				__( 'Yes. "Catalog mode" and the quote form are independent switches: turn catalog mode off and customers can both buy at hidden-until-login prices (in Guests-only mode) and request quotes.', 'priceveil-for-woocommerce' ),
			),
		);

		$sections[ __( 'Catalog mode', 'priceveil-for-woocommerce' ) ] = array(
			array(
				__( 'What exactly does catalog mode disable?', 'priceveil-for-woocommerce' ),
				__( 'Products stop being purchasable: add-to-cart buttons disappear from classic AND block templates, shop-loop buttons become links to the product page (where the quote form lives), and the Store API rejects cart writes with an error — so the API cannot be used as a side door around the missing button.', 'priceveil-for-woocommerce' ),
			),
			array(
				__( 'A customer had items in the cart before I enabled it — what happens?', 'priceveil-for-woocommerce' ),
				__( 'Existing cart lines show the hidden-price label instead of amounts, and checkout cannot complete because the products are no longer purchasable. New add-to-cart attempts are rejected.', 'priceveil-for-woocommerce' ),
			),
		);

		$sections[ __( 'Caching, SEO & performance', 'priceveil-for-woocommerce' ) ] = array(
			array(
				__( 'Is PriceVeil safe with page caching?', 'priceveil-for-woocommerce' ),
				__( 'Yes — safer than CSS-based hiders, because a cached page never contained a price in the first place. The only risk is cache primed BEFORE activation. PriceVeil purges LiteSpeed, WP Rocket, W3 Total Cache, WP Super Cache, SiteGround and Cloudflare (via their hooks) automatically when you save settings; purge external CDN caches (Cloudflare APO, Varnish) once yourself after enabling.', 'priceveil-for-woocommerce' ),
			),
			array(
				__( 'Will hiding prices hurt my Google rankings?', 'priceveil-for-woocommerce' ),
				__( 'Hiding prices removes price rich-results (that is the point — otherwise Google would keep showing your prices). PriceVeil strips the Offer nodes cleanly instead of leaving invalid schema, so the rest of your product markup stays valid. Rank Math, Yoast SEO, All in One SEO and Schema & Structured Data for WP are neutralized automatically; other SEO plugins are detected and listed on the settings screen for a one-time manual check.', 'priceveil-for-woocommerce' ),
			),
			array(
				__( 'Does it slow the site down?', 'priceveil-for-woocommerce' ),
				__( 'No measurable impact: the engines are thin WordPress filters with one autoloaded settings row; there are no extra database tables and no external requests. The plugin sends nothing to any third-party service.', 'priceveil-for-woocommerce' ),
			),
		);

		$sections[ __( 'Troubleshooting', 'priceveil-for-woocommerce' ) ] = array(
			array(
				__( 'I still see a price somewhere — what should I check first?', 'priceveil-for-woocommerce' ),
				__( 'In order: (1) purge every cache layer (page cache, object cache, CDN) once; (2) run "wp priceveil selftest" — if it passes, the remaining source is outside the server-reachable set; (3) check the "Check manually" list on the settings screen: product feeds, custom template code calling get_price() directly, or an SEO/schema plugin we flag as not auto-stripped; (4) if you use "Guests only", make sure you are logged out (or use a private window) when testing.', 'priceveil-for-woocommerce' ),
			),
			array(
				__( 'The quote form does not appear on product pages.', 'priceveil-for-woocommerce' ),
				__( 'Check that "Hide prices" and "Quote request form" are both enabled, and that you are in the hidden audience (in Guests-only mode, log out to test). Themes that heavily rebuild the product summary may move the hook position; the [priceveil_form] shortcode works anywhere as a fallback.', 'priceveil-for-woocommerce' ),
			),
			array(
				__( 'Quote notification emails are not arriving.', 'priceveil-for-woocommerce' ),
				__( 'PriceVeil sends through wp_mail() like WooCommerce itself, so if order emails work, quote emails work. Test with a plugin like WP Mail Logging, verify the "Notification email" address, and consider an SMTP plugin if your host\'s PHP mail is unreliable. The request itself is never lost — it is always saved as an order first.', 'priceveil-for-woocommerce' ),
			),
			array(
				__( 'How do I temporarily show prices again without losing my settings?', 'priceveil-for-woocommerce' ),
				__( 'Untick "Hide prices" and save — every other setting is kept. Re-enable whenever you are ready; caches are purged automatically on each save.', 'priceveil-for-woocommerce' ),
			),
		);

		$sections[ __( 'Data & uninstall', 'priceveil-for-woocommerce' ) ] = array(
			array(
				__( 'What data does the plugin store, and does it phone home?', 'priceveil-for-woocommerce' ),
				__( 'It stores its settings as prefixed WordPress options and quote requests as normal WooCommerce orders. Nothing is ever sent to an external service — there is no tracking, no telemetry, no remote requests.', 'priceveil-for-woocommerce' ),
			),
			array(
				__( 'What happens when I uninstall?', 'priceveil-for-woocommerce' ),
				__( 'Deleting the plugin removes every option, capability, scheduled task and user-meta entry it created (they all share one unique prefix, so the cleanup is complete). Quote orders are intentionally KEPT — they are your business records. WooCommerce → Orders lists them for as long as PriceVeil is active; once the plugin is gone WooCommerce no longer knows their quote statuses and stops listing them. So before you remove the plugin, move the quotes you want to keep in view to a standard status (Cancelled, for example) and delete the ones you do not need.', 'priceveil-for-woocommerce' ),
			),
		);


		/**
		 * The questions and answers of the Help screen.
		 *
		 * A product that bundles PriceVeil answers in its own words here: its
		 * screens have other names, its defaults differ, and its support is its
		 * own. Anything that is not a titled list of [question, answer] pairs
		 * is dropped rather than printed.
		 *
		 * @param array<string,array<int,array{0:string,1:string}>> $sections Section title => list of [question, answer].
		 */
		$filtered = apply_filters( 'priceveil_help_faq', $sections );
		if ( ! is_array( $filtered ) ) {
			return $sections;
		}
		$clean = array();
		foreach ( $filtered as $title => $items ) {
			if ( ! is_string( $title ) || '' === trim( $title ) || ! is_array( $items ) ) {
				continue;
			}
			$pairs = array();
			foreach ( $items as $qa ) {
				if ( is_array( $qa ) && isset( $qa[0], $qa[1] ) && is_string( $qa[0] ) && is_string( $qa[1] ) && '' !== trim( $qa[0] ) ) {
					$pairs[] = array( $qa[0], $qa[1] );
				}
			}
			if ( $pairs ) {
				$clean[ $title ] = $pairs;
			}
		}
		return $clean;
	}

	/** The plugin's own support forum on WordPress.org. */
	private const FORUM = 'https://wordpress.org/support/plugin/priceveil-for-woocommerce/';

	/**
	 * Where "contact support" leads. The WordPress.org forum for the plugin on
	 * its own; nowhere as a module, until the host names its own address.
	 */
	private function support_url(): string {
		/**
		 * The address of the Help screen's support button ('' = no button).
		 *
		 * @param string $url Default: the WordPress.org forum, or '' as a module.
		 */
		return (string) apply_filters( 'priceveil_support_url', Bootstrap::embedded() ? '' : self::FORUM );
	}

	public function render(): void {
		if ( ! current_user_can( $this->cap() ) || ! Bootstrap::has_help() ) {
			return;
		}

		$support = $this->support_url();
		$forum   = self::FORUM === $support;

		echo '<div class="wrap qg-wrap qg-help">';
		Ui::header( $this->core, 'help' );
		/**
		 * The sentence under the page's heading. Standalone it points at the
		 * support forum; with another support address there is none, because
		 * the sentence would name the wrong place. A host that sends people to
		 * its own support says so here.
		 *
		 * @since 1.0.12
		 * @param string $intro   The sentence ('' = none).
		 * @param string $support The support address the button opens ('' = no button).
		 */
		$intro = apply_filters( 'priceveil_help_intro', $forum ? __( 'Everything support gets asked, answered once. Still stuck? Post on the support forum — we read it.', 'priceveil-for-woocommerce' ) : '', $support );
		if ( is_string( $intro ) && '' !== trim( $intro ) ) {
			echo '<p class="qg-help-intro">' . esc_html( $intro ) . '</p>';
		}
		echo '<p class="qg-help-actions">';
		if ( '' !== $support ) {
			// An address on this site is a screen of the same admin: no new tab.
			$local = wp_parse_url( $support, PHP_URL_HOST ) === wp_parse_url( admin_url(), PHP_URL_HOST );
			echo '<a class="qg-btn qg-btn--primary" href="' . esc_url( $support ) . '"' . ( $local ? '' : ' target="_blank" rel="noopener"' ) . '>'
				. esc_html( $forum ? __( 'Open the support forum', 'priceveil-for-woocommerce' ) : __( 'Contact support', 'priceveil-for-woocommerce' ) ) . '</a> ';
		}
		echo '<a class="qg-btn qg-btn--ghost" href="' . esc_url( admin_url( 'admin.php?page=' . $this->core->slug() ) ) . '">' . esc_html__( 'Go to settings', 'priceveil-for-woocommerce' ) . '</a></p>';

		foreach ( $this->sections() as $title => $items ) {
			echo '<h2 class="qg-help-section">' . esc_html( $title ) . ' <span class="qg-help-count">' . esc_html( (string) count( $items ) ) . '</span></h2>';
			foreach ( $items as $qa ) {
				echo '<details class="qg-faq"><summary>' . esc_html( $qa[0] ) . '</summary>';
				echo '<div class="qg-faq-answer"><p>' . esc_html( $qa[1] ) . '</p></div></details>';
			}
		}

		/**
		 * Whether the "Support snapshot" block is printed. It names this plugin
		 * and its version for a post on this plugin's own forum, so a module
		 * leaves it out unless the host wants it.
		 *
		 * @param bool $show Default: shown standalone, hidden as a module.
		 */
		if ( apply_filters( 'priceveil_help_snapshot', ! Bootstrap::embedded() ) ) {
			$this->render_snapshot();
		}

		echo '<p class="qg-help-footer">' . esc_html__( 'Tip: the settings screen\'s "Coverage & health" panel always reflects YOUR site — detected SEO plugins, cache layers and the surfaces to double-check.', 'priceveil-for-woocommerce' ) . '</p>';
		echo '</div>';
	}

	/**
	 * Support Snapshot: one copy-paste block with everything a support thread
	 * needs — saves the "which versions are you running?" round-trip.
	 */
	private function render_snapshot(): void {
		$settings = ( new \ErenLabs\PriceVeil\Support\Settings( $this->core ) )->all();
		$theme    = wp_get_theme();

		$hpos = 'no';
		if ( class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$hpos = 'yes';
		}

		$lines    = array();
		$lines[]  = 'PriceVeil ' . $this->core->version() . ' (' . ( $this->core->can( 'pro' ) ? 'Pro' : 'Free' ) . ')';
		$lines[]  = 'WordPress ' . get_bloginfo( 'version' ) . ( is_multisite() ? ' (multisite)' : '' ) . ' | WooCommerce ' . ( defined( 'WC_VERSION' ) ? WC_VERSION : '-' ) . ' | PHP ' . PHP_VERSION;
		$lines[]  = 'Theme: ' . $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ) . ' | Locale: ' . get_locale() . ' | HPOS: ' . $hpos;
		$lines[]  = 'Settings: hide=' . ( ! empty( $settings['hide_enabled'] ) ? 'on' : 'off' )
			. ' audience=' . ( $settings['hide_for'] ?? '-' )
			. ' catalog=' . ( ! empty( $settings['catalog_enabled'] ) ? 'on' : 'off' )
			. ' quote_form=' . ( ! empty( $settings['quote_button'] ) ? 'on' : 'off' );
		$detected = \ErenLabs\PriceVeil\Engine\ThirdpartySchema::detect();
		$lines[]  = 'SEO/schema plugins: ' . ( $detected ? implode( ', ', $detected ) : 'none detected' );

		echo '<h2 class="qg-help-section">' . esc_html__( 'Support snapshot', 'priceveil-for-woocommerce' ) . '</h2>';
		echo '<p class="qg-help-intro">' . esc_html__( 'Copy this block into your support post — it answers the "which versions?" questions up front. It contains no personal data.', 'priceveil-for-woocommerce' ) . '</p>';
		echo '<textarea class="qg-snapshot" rows="6" readonly>' . esc_textarea( implode( "\n", $lines ) ) . '</textarea>';
	}
}
