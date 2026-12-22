<?php
/**
 * Admin settings screen (PriceVeil -> Settings). One page: the switches every
 * merchant needs, plus a coverage/health panel that is honest about what is and
 * is not protected. State changes go through admin-post with nonce + capability;
 * the page itself is read-only routing.
 *
 * @package ErenLabs\PriceVeil
 */

namespace ErenLabs\PriceVeil\Admin;

use ErenLabs\PriceVeil\Bootstrap;
use ErenLabs\PriceVeil\Engine\Cache;
use ErenLabs\PriceVeil\Engine\ThirdpartySchema;
use ErenLabs\PriceVeil\Health\Scanner;
use ErenLabs\PriceVeil\Support\Settings;
use ErenLabs\PriceVeil\Vendor\Hakki\WooCore\Core;

defined( 'ABSPATH' ) || exit;

final class SettingsPage {

	/** @var Core */
	private $core;

	/** @var Settings */
	private $settings;

	/** @var string Hook suffix of the settings screen (set on admin_menu). */
	private $hook_settings = '';

	/** @var string Hook suffix of the upgrade screen (set on admin_menu). */
	private $hook_upgrade = '';

	public function __construct( Core $core, Settings $settings ) {
		$this->core     = $core;
		$this->settings = $settings;

		add_action( 'admin_menu', array( $this, 'menu' ), 9 );
		// Registered late so the amber Upgrade entry sits at the bottom of the menu.
		add_action( 'admin_menu', array( $this, 'menu_upgrade' ), 90 );
		add_action( 'admin_post_' . $this->core->id( 'save_settings' ), array( $this, 'save' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		// The header language switcher posts here (any plugin screen); RTL body class.
		add_action( 'admin_init', array( $this, 'maybe_set_locale' ) );
		add_filter( 'admin_body_class', array( $this, 'admin_body_class' ) );
		// A module has no row on the Plugins screen, and its first day is the host's.
		if ( ! Bootstrap::embedded() ) {
			add_filter( 'plugin_action_links_' . plugin_basename( $this->core->file() ), array( $this, 'action_links' ) );
			add_action( 'admin_notices', array( $this, 'first_run_notice' ) );
			add_action( 'admin_init', array( $this, 'dismiss_first_run' ) );
		}
	}

	/**
	 * "Settings" beside "Deactivate" on the Plugins screen.
	 *
	 * @param mixed $links Links of our row.
	 * @return mixed
	 */
	public function action_links( $links ) {
		if ( ! is_array( $links ) || ! current_user_can( $this->cap() ) ) {
			return $links;
		}
		$link = '<a href="' . esc_url( $this->page_url() ) . '">' . esc_html__( 'Settings', 'priceveil-for-woocommerce' ) . '</a>';
		return array_merge( array( 'settings' => $link ), $links );
	}

	/**
	 * Activating the plugin changes the shop at once: every price is replaced and
	 * nothing can be bought. Say so on the admin screens until the merchant opens
	 * the settings or dismisses it — and only while it is still true.
	 */
	public function first_run_notice(): void {
		if ( ! get_option( $this->core->id( 'first_run' ) ) || ! current_user_can( $this->cap() ) ) {
			return;
		}
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen check.
		if ( $this->core->slug() === $page ) {
			delete_option( $this->core->id( 'first_run' ) );
			return;
		}
		$s = $this->settings->all();
		if ( empty( $s['hide_enabled'] ) || empty( $s['catalog_enabled'] ) || 'everyone' !== $s['hide_for'] ) {
			return;
		}
		printf(
			'<div class="notice notice-info"><p>%1$s</p><p><a class="button button-primary" href="%2$s">%3$s</a> <a class="button" href="%4$s">%5$s</a></p></div>',
			esc_html__( 'PriceVeil is on: prices are hidden and buying is off for everyone who visits your shop. Customers can ask for a quote instead.', 'priceveil-for-woocommerce' ),
			esc_url( $this->page_url() ),
			esc_html__( 'Change this', 'priceveil-for-woocommerce' ),
			esc_url( wp_nonce_url( add_query_arg( 'priceveil_first_run', 'dismiss' ), 'priceveil_first_run' ) ),
			esc_html__( 'Dismiss', 'priceveil-for-woocommerce' )
		);
	}

	/** The notice was dismissed: forget it and clean the address. */
	public function dismiss_first_run(): void {
		if ( ! isset( $_GET['priceveil_first_run'] ) || ! current_user_can( $this->cap() ) ) {
			return;
		}
		check_admin_referer( 'priceveil_first_run' );
		delete_option( $this->core->id( 'first_run' ) );
		wp_safe_redirect( remove_query_arg( array( 'priceveil_first_run', '_wpnonce' ) ) );
		exit;
	}

	/**
	 * Persist the header language switcher's per-user choice (auto/en_US/…), then
	 * bounce back to the same screen so it re-renders in the chosen language.
	 */
	public function maybe_set_locale(): void {
		if ( ! isset( $_POST['priceveil_set_locale'] ) || ! current_user_can( $this->cap() ) ) {
			return;
		}
		$nonce = isset( $_POST['priceveil_locale_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['priceveil_locale_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'priceveil_set_locale' ) ) {
			return;
		}
		$loc = isset( $_POST['priceveil_locale'] ) ? sanitize_text_field( wp_unslash( $_POST['priceveil_locale'] ) ) : 'auto';
		if ( function_exists( 'priceveil_available_locales' ) && array_key_exists( $loc, priceveil_available_locales() ) ) {
			update_user_meta( get_current_user_id(), 'priceveil_locale', $loc );
		}
		$ref = wp_get_referer();
		wp_safe_redirect( $ref ? $ref : admin_url( 'admin.php?page=' . $this->core->slug() ) );
		exit;
	}

	/**
	 * Mark our admin screens RTL when the effective plugin language is
	 * right-to-left (Arabic), a styling hook for the header + cards.
	 *
	 * @param string $classes Space-separated body classes.
	 * @return string
	 */
	public function admin_body_class( $classes ) {
		if ( function_exists( 'priceveil_is_rtl_locale' ) && function_exists( 'priceveil_effective_locale' )
			&& priceveil_is_rtl_locale( priceveil_effective_locale() ) ) {
			$classes .= ' qg-locale-rtl';
		}
		return $classes;
	}

	/**
	 * The capability that guards the screen. Granted on activation; falls back
	 * so a manual FTP install never locks the owner out.
	 */
	private function cap(): string {
		return current_user_can( $this->core->id( 'manage' ) ) ? $this->core->id( 'manage' ) : 'manage_woocommerce';
	}

	public function menu(): void {
		add_menu_page(
			__( 'PriceVeil', 'priceveil-for-woocommerce' ),
			__( 'PriceVeil', 'priceveil-for-woocommerce' ),
			$this->cap(),
			$this->core->slug(),
			array( $this, 'render' ),
			'dashicons-shield',
			56
		);
		// Relabel the auto-generated first submenu entry to "Settings".
		$this->hook_settings = (string) add_submenu_page(
			$this->core->slug(),
			__( 'PriceVeil Settings', 'priceveil-for-woocommerce' ),
			__( 'Settings', 'priceveil-for-woocommerce' ),
			$this->cap(),
			$this->core->slug(),
			array( $this, 'render' )
		);
	}

	/**
	 * The single Pro pointer the free build is allowed to carry (wp.org
	 * Guideline 5). With an active licence the MENU entry disappears but the
	 * page stays reachable by URL (stocktake blueprint behaviour).
	 */
	public function menu_upgrade(): void {
		// Bundled as a module, what is sold is the host's to offer: the screen is
		// not registered at all, so its address answers like any unknown page.
		if ( Bootstrap::embedded() ) {
			return;
		}
		$this->hook_upgrade = (string) add_submenu_page(
			$this->core->can( 'pro' ) ? '' : $this->core->slug(),
			__( 'PriceVeil Pro', 'priceveil-for-woocommerce' ),
			__( 'Upgrade to Pro', 'priceveil-for-woocommerce' ),
			$this->cap(),
			$this->core->slug() . '-upgrade',
			array( $this, 'render_upgrade' )
		);
	}

	/**
	 * @param string $hook Current admin page hook.
	 */
	public function assets( string $hook ): void {
		// Amber highlight for the Upgrade menu item, admin-wide (tiny sheet;
		// only while the Upgrade page exists, i.e. no active Pro licence).
		if ( ! $this->core->can( 'pro' ) && ! Bootstrap::embedded() ) {
			$this->core->assets()->style( 'menu', 'assets/menu.css' );
		}
		if ( '' !== $this->hook_upgrade && $hook === $this->hook_upgrade ) {
			$assets = $this->core->assets();
			$assets->style( 'admin', 'assets/admin.css' );
			$assets->style( 'upgrade', 'assets/upgrade.css' );
			return;
		}
		if ( '' === $this->hook_settings || $hook !== $this->hook_settings ) {
			return;
		}
		$assets = $this->core->assets();
		$assets->style( 'admin', 'assets/admin.css' );
		$assets->script( 'admin', 'assets/admin.js' );
	}

	/**
	 * State changer: nonce + capability, sanitize through Settings, redirect back.
	 */
	public function save(): void {
		check_admin_referer( $this->core->nonce_action( 'settings' ) );
		if ( ! current_user_can( $this->cap() ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'priceveil-for-woocommerce' ) );
		}

		// Clean at the READ site with a core sanitizer: Settings::sanitize()
		// re-cleans per field with the right type, but cleaning only there is
		// the P5-2 pattern -- the raw array can reach a hook first, and the
		// reviewer's scanner reads this line as unsanitized either way.
		$raw = isset( $_POST['qg'] ) && is_array( $_POST['qg'] )
			? array_map( 'sanitize_text_field', wp_unslash( $_POST['qg'] ) )
			: array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_admin_referer() above.
		// Something that is not an address was typed into the notification field.
		// The save keeps the address it had (Settings::sanitize) and the screen
		// says so: it used to swap in the site admin's address under a plain
		// "Settings saved", and requests went to somebody who was not expecting them.
		$refused = Settings::refuses_email( $raw['notify_email'] ?? '' );
		$this->settings->save( $raw );

		$args = array( 'updated' => '1' );
		if ( $refused ) {
			$args['refused'] = 'email';
		}
		wp_safe_redirect( add_query_arg( $args, $this->page_url() ) );
		exit;
	}

	private function page_url(): string {
		return admin_url( 'admin.php?page=' . $this->core->slug() );
	}

	public function render(): void {
		if ( ! current_user_can( $this->cap() ) ) {
			return;
		}
		$s = $this->settings->all();

		// Read-only view routing: sanitized flag, no state change — no nonce needed.
		$updated = isset( $_GET['updated'] ) && '1' === sanitize_key( wp_unslash( $_GET['updated'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only success flag on a capability-gated page.

		echo '<div class="wrap qg-wrap qg-settings">';
		Ui::header(
			$this->core,
			'settings',
			array(
				array( ! empty( $s['hide_enabled'] ) ? __( 'Hiding ON', 'priceveil-for-woocommerce' ) : __( 'Hiding OFF', 'priceveil-for-woocommerce' ), ! empty( $s['hide_enabled'] ) ),
				array( ! empty( $s['catalog_enabled'] ) ? __( 'Catalog mode', 'priceveil-for-woocommerce' ) : __( 'Buying enabled', 'priceveil-for-woocommerce' ), ! empty( $s['catalog_enabled'] ) ),
			)
		);

		if ( $updated ) {
			echo '<div class="qg-toast" role="status">' . esc_html__( 'Settings saved — product and page caches were purged.', 'priceveil-for-woocommerce' ) . '</div>';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only result flag on a capability-gated page.
		if ( isset( $_GET['refused'] ) && 'email' === sanitize_key( wp_unslash( $_GET['refused'] ) ) ) {
			echo '<div class="qg-toast qg-toast--warn" role="alert">' . esc_html(
				sprintf(
					/* translators: %s: email address */
					__( 'The notification email you typed is not a valid address, so it was not saved. Requests still go to %s.', 'priceveil-for-woocommerce' ),
					(string) $s['notify_email']
				)
			) . '</div>';
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( $this->core->id( 'save_settings' ) ) . '">';
		wp_nonce_field( $this->core->nonce_action( 'settings' ) );

		echo '<div class="qg-grid">';

		/* ---- card: price hiding ---- */
		echo '<section class="qg-card">';
		echo '<header class="qg-card-head"><h2>' . esc_html__( 'Price hiding', 'priceveil-for-woocommerce' ) . '</h2>';
		echo '<p>' . esc_html__( 'Server-side removal on every surface — storefront, Store API, REST, GraphQL, schema.', 'priceveil-for-woocommerce' ) . '</p></header>';

		$this->row_switch(
			'hide_enabled',
			! empty( $s['hide_enabled'] ),
			__( 'Hide prices', 'priceveil-for-woocommerce' ),
			__( 'The master switch. Turning it off restores the normal store instantly.', 'priceveil-for-woocommerce' )
		);

		echo '<div class="qg-row"><div class="qg-row-main"><label class="qg-row-label" for="qg-hide-for">' . esc_html__( 'Audience', 'priceveil-for-woocommerce' ) . '</label>';
		echo '<p class="qg-row-desc">' . esc_html__( 'Who sees the hidden-price experience.', 'priceveil-for-woocommerce' ) . '</p></div>';
		echo '<div class="qg-row-ctl"><select id="qg-hide-for" name="qg[hide_for]">';
		$audiences = array(
			'everyone' => __( 'Everyone', 'priceveil-for-woocommerce' ),
			'guests'   => __( 'Guests only — logged-in users see prices', 'priceveil-for-woocommerce' ),
		);
		foreach ( $audiences as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $s['hide_for'], $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></div></div>';

		$this->row_input(
			'hidden_label',
			(string) $s['hidden_label'],
			__( 'Hidden price label', 'priceveil-for-woocommerce' ),
			__( 'Shown wherever a price used to be.', 'priceveil-for-woocommerce' ),
			'text'
		);
		echo '</section>';

		/* ---- card: catalog & quotes ---- */
		echo '<section class="qg-card">';
		echo '<header class="qg-card-head"><h2>' . esc_html__( 'Catalog mode & quote requests', 'priceveil-for-woocommerce' ) . '</h2>';
		echo '<p>' . esc_html__( 'Replace buying with a spam-protected quote funnel.', 'priceveil-for-woocommerce' ) . '</p></header>';

		$this->row_switch(
			'catalog_enabled',
			! empty( $s['catalog_enabled'] ),
			__( 'Catalog mode', 'priceveil-for-woocommerce' ),
			__( 'Removes add-to-cart everywhere and rejects Store API cart writes.', 'priceveil-for-woocommerce' )
		);

		$this->row_switch(
			'quote_button',
			! empty( $s['quote_button'] ),
			__( 'Quote request form', 'priceveil-for-woocommerce' ),
			__( 'Button + form on product pages; also the [priceveil_form] shortcode. Requests become non-revenue Quote orders.', 'priceveil-for-woocommerce' )
		);

		$this->row_input(
			'button_label',
			(string) $s['button_label'],
			__( 'Quote button label', 'priceveil-for-woocommerce' ),
			'',
			'text'
		);

		$this->row_input(
			'notify_email',
			(string) $s['notify_email'],
			__( 'Notification email', 'priceveil-for-woocommerce' ),
			__( 'New requests land here — replies go straight to the customer.', 'priceveil-for-woocommerce' ),
			'email'
		);
		echo '</section>';

		echo '</div>'; // .qg-grid

		echo '<div class="qg-savebar"><button type="submit" class="qg-btn qg-btn--primary">' . esc_html__( 'Save changes', 'priceveil-for-woocommerce' ) . '</button>';
		echo '<span class="qg-savebar-note">' . esc_html__( 'Caches are purged automatically on save.', 'priceveil-for-woocommerce' ) . '</span></div>';
		echo '</form>';

		$this->render_health();
		echo '</div>';
	}

	/**
	 * Inline SVG icon set for the Upgrade page. Static, own markup — echoed
	 * through wp_kses with the matching allow-list (never phpcs-ignored).
	 *
	 * @param string $name Icon key.
	 */
	private function icon( string $name ): string {
		$paths = array(
			'groups' => '<path d="M8 10a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7Zm8 1a3 3 0 1 0 0-6 3 3 0 0 0 0 6ZM2 19c0-3.3 2.7-6 6-6s6 2.7 6 6v1H2v-1Zm14-4c2.8 0 5 2.2 5 5v0h-4.2c.1-.4.2-.8.2-1.2 0-1.5-.5-2.8-1.4-3.8h.4Z"/>',
			'send'   => '<path d="M3 11.5 21 3l-4.5 18-5.3-6.4L3 11.5Zm8.7 2.3 3.2 3.9L17.6 7l-11 5 3.3 1.1 5.4-3.4-3.6 4.1Z"/>',
			'target' => '<path d="M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20Zm0 17a7 7 0 1 1 0-14 7 7 0 0 1 0 14Zm0-3a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm0-2.5A1.5 1.5 0 1 1 12 10a1.5 1.5 0 0 1 0 3.5Z"/>',
			'list'   => '<path d="M4 5h2v2H4V5Zm4 0h12v2H8V5ZM4 11h2v2H4v-2Zm4 0h12v2H8v-2ZM4 17h2v2H4v-2Zm4 0h12v2H8v-2Z"/>',
			'clock'  => '<path d="M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20Zm0 18a8 8 0 1 1 0-16 8 8 0 0 1 0 16Zm1-13h-2v6l5 3 1-1.7-4-2.3V7Z"/>',
			'form'   => '<path d="M5 3h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Zm0 2v14h14V5H5Zm2 3h10v2H7V8Zm0 4h10v2H7v-2Zm0 4h6v2H7v-2Z"/>',
		);
		if ( ! isset( $paths[ $name ] ) ) {
			return '';
		}
		return '<svg class="qg-up-icon" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">' . $paths[ $name ] . '</svg>';
	}

	/**
	 * wp_kses allow-list matching icon()'s markup exactly.
	 *
	 * @return array<string,array<string,bool>>
	 */
	private function svg_allowed(): array {
		return array(
			'svg'  => array(
				'class'       => true,
				'viewbox'     => true,
				'fill'        => true,
				'aria-hidden' => true,
			),
			'path' => array( 'd' => true ),
		);
	}

	/**
	 * The Upgrade landing page — the ONE Pro pointer the free build carries.
	 * A real conversion page: gradient hero + pure-CSS product mockup, icon
	 * feature cards, full comparison table, pricing, guarantee and purchase
	 * FAQ. Self-contained: no external requests, no imagery, enqueued CSS only.
	 */
	public function render_upgrade(): void {
		if ( ! current_user_can( $this->cap() ) || Bootstrap::embedded() ) {
			return;
		}
		// The plugin's own product page, not the studio homepage. All three CTAs
		// on this screen read this one value, and a merchant who clicks "Get
		// PriceVeil Pro" should land on PriceVeil -- from the homepage they have
		// to go and find it again. Measured: this URL answers 200 directly, with
		// no redirect, and carries the pricing and checkout the CTA promises.
		$url = 'https://erenlabs.net/plugins/priceveil/';
		// Store Suite bundle checkout. Hardcoded rather than read off the SDK:
		// this screen ships in the FREE build, where the bundle ids live in the
		// init config but no licence context does. Filterable so the landing page
		// can be swapped without a release.
		$suite_url = (string) apply_filters( 'priceveil_suite_url', 'https://checkout.freemius.com/bundle/38966/plan/64757/' );

		echo '<div class="wrap qg-wrap qg-up">';
		Ui::header( $this->core, 'upgrade' );

		/* ---- hero ---- */
		echo '<div class="qg-up-hero"><div class="qg-up-hero-copy">';
		echo '<span class="qg-up-badge">' . esc_html__( 'PriceVeil Pro', 'priceveil-for-woocommerce' ) . '</span>';
		echo '<h1>' . esc_html__( 'Turn quote requests into paid orders', 'priceveil-for-woocommerce' ) . '</h1>';
		echo '<p>' . esc_html__( 'Free hides your prices everywhere and fills your inbox with requests. Pro is what happens next: group pricing for your B2B customers, one-click priced quotes, and a secure accept link that becomes a paid order.', 'priceveil-for-woocommerce' ) . '</p>';
		echo '<p class="qg-up-hero-actions"><a class="qg-up-cta" href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html__( 'Get PriceVeil Pro', 'priceveil-for-woocommerce' ) . '</a>';
		echo '<span class="qg-up-hero-note">' . esc_html__( '14-day money-back guarantee', 'priceveil-for-woocommerce' ) . '</span></p>';
		echo '</div>';

		// Pure-CSS mockup: a priced quote card with an "accepted" toast.
		echo '<div class="qg-up-mock" aria-hidden="true"><div class="qg-up-mock-card">';
		echo '<div class="qg-up-mock-head"><span class="qg-up-mock-title">' . esc_html__( 'Quote #1042', 'priceveil-for-woocommerce' ) . '</span><span class="qg-up-mock-pill">' . esc_html__( 'Valid 14 days', 'priceveil-for-woocommerce' ) . '</span></div>';
		echo '<div class="qg-up-mock-row"><span>Alpha Pump XL × 12</span><b>$1,080</b></div>';
		echo '<div class="qg-up-mock-row"><span>Steel Fitting Set × 4</span><b>$236</b></div>';
		echo '<div class="qg-up-mock-row qg-up-mock-total"><span>' . esc_html__( 'Total', 'priceveil-for-woocommerce' ) . '</span><b>$1,316</b></div>';
		echo '<div class="qg-up-mock-btn">' . esc_html__( 'Accept quote & pay', 'priceveil-for-woocommerce' ) . '</div>';
		echo '</div><div class="qg-up-mock-toast">&#10003; ' . esc_html__( 'Accepted — order paid', 'priceveil-for-woocommerce' ) . '</div></div>';
		echo '</div>';

		/* ---- feature cards ---- */
		$cards = array(
			array( 'groups', __( 'Customer groups & group pricing', 'priceveil-for-woocommerce' ), __( 'Retail −10%, Market −20%, Wholesale −30%: each group logs in to its own prices — consistent across storefront, Store API, REST and GraphQL — and buys directly.', 'priceveil-for-woocommerce' ) ),
			array( 'send', __( 'Priced quotes, one click', 'priceveil-for-woocommerce' ), __( 'Set line prices with WooCommerce\'s own editor, pick an expiry, hit Send. The customer accepts from a secure link and the quote becomes a payable order.', 'priceveil-for-woocommerce' ) ),
			array( 'target', __( 'Targeting rules', 'priceveil-for-woocommerce' ), __( 'Hide only chosen categories or products — or everything except them — and whitelist roles that always see prices.', 'priceveil-for-woocommerce' ) ),
			array( 'list', __( 'Multi-product quote lists', 'priceveil-for-woocommerce' ), __( 'Customers collect products into one request instead of sending one form per product. Fewer emails, bigger deals.', 'priceveil-for-woocommerce' ) ),
			array( 'clock', __( 'Expiry & reminders', 'priceveil-for-woocommerce' ), __( 'Quotes expire on the date you set; customers get a reminder 48 hours before. No deal dies of silence.', 'priceveil-for-woocommerce' ) ),
			array( 'form', __( 'Extra form fields', 'priceveil-for-woocommerce' ), __( 'Phone, company and VAT number on the quote form, each with its own required switch — qualified leads from the first message.', 'priceveil-for-woocommerce' ) ),
		);
		echo '<div class="qg-up-cards">';
		foreach ( $cards as $card ) {
			echo '<div class="qg-up-card">' . wp_kses( $this->icon( $card[0] ), $this->svg_allowed() );
			echo '<h3>' . esc_html( $card[1] ) . '</h3><p>' . esc_html( $card[2] ) . '</p></div>';
		}
		echo '</div>';

		$rows = array(
			array( __( 'Leak-tested price hiding (storefront, Store API, REST, GraphQL, schema)', 'priceveil-for-woocommerce' ), true, true ),
			array( __( 'Catalog mode with Store API write rejection', 'priceveil-for-woocommerce' ), true, true ),
			array( __( 'Quote request form + email notification', 'priceveil-for-woocommerce' ), true, true ),
			array( __( 'Coverage panel + WP-CLI selftest', 'priceveil-for-woocommerce' ), true, true ),
			array( __( 'Hide for everyone or guests only', 'priceveil-for-woocommerce' ), true, true ),
			array( __( 'Customer groups with percentage pricing', 'priceveil-for-woocommerce' ), false, true ),
			array( __( 'Category / product / role targeting rules', 'priceveil-for-woocommerce' ), false, true ),
			array( __( 'Send priced quotes with expiry dates', 'priceveil-for-woocommerce' ), false, true ),
			array( __( 'Customer accept / reject → payable order', 'priceveil-for-woocommerce' ), false, true ),
			array( __( 'Automatic instant quotes (auto-priced, auto-emailed)', 'priceveil-for-woocommerce' ), false, true ),
			array( __( 'Quote reminders before expiry', 'priceveil-for-woocommerce' ), false, true ),
			array( __( 'My Account “Quotes” page', 'priceveil-for-woocommerce' ), false, true ),
			array( __( 'Multi-product quote list', 'priceveil-for-woocommerce' ), false, true ),
			array( __( 'Extra form fields (phone, company, VAT)', 'priceveil-for-woocommerce' ), false, true ),
		);
		echo '<table class="qg-up-table"><thead><tr><th>' . esc_html__( 'Feature', 'priceveil-for-woocommerce' ) . '</th><th>' . esc_html__( 'Free', 'priceveil-for-woocommerce' ) . '</th><th>' . esc_html__( 'Pro', 'priceveil-for-woocommerce' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr><td>' . esc_html( $row[0] ) . '</td>';
			echo '<td class="' . ( $row[1] ? 'qg-up-yes' : 'qg-up-no' ) . '">' . ( $row[1] ? '&#10003;' : '&mdash;' ) . '</td>';
			echo '<td class="' . ( $row[2] ? 'qg-up-yes' : 'qg-up-no' ) . '">' . ( $row[2] ? '&#10003;' : '&mdash;' ) . '</td></tr>';
		}
		echo '</tbody></table>';

		echo '<h2 class="qg-up-upsteps-h">' . esc_html__( 'Upgrading takes a minute', 'priceveil-for-woocommerce' ) . '</h2>';
		echo '<ol class="qg-up-upsteps">';
		echo '<li>';
		echo '<h3>' . esc_html__( 'Pick your licence', 'priceveil-for-woocommerce' ) . '</h3>';
		echo '<p>' . esc_html__( 'One, five or twenty sites — every plan carries every Pro feature.', 'priceveil-for-woocommerce' ) . '</p>';
		echo '</li>';
		echo '<li>';
		echo '<h3>' . esc_html__( 'Activate in WordPress', 'priceveil-for-woocommerce' ) . '</h3>';
		echo '<p>' . esc_html__( 'Paste the key into this screen. Your settings, your hidden prices and every quote you have already taken carry over untouched.', 'priceveil-for-woocommerce' ) . '</p>';
		echo '</li>';
		echo '<li>';
		echo '<h3>' . esc_html__( 'Groups and quoting appear', 'priceveil-for-woocommerce' ) . '</h3>';
		echo '<p>' . esc_html__( 'Customer groups, priced quotes with expiry, the targeting rules and the extra form fields show up in this menu.', 'priceveil-for-woocommerce' ) . '</p>';
		echo '</li>';
		echo '</ol>';
		/* ---- pricing ---- */
		echo '<h2 class="qg-up-h2">' . esc_html__( 'Simple pricing', 'priceveil-for-woocommerce' ) . '</h2>';
		$plans = array(
			// The three plans erenlabs.net actually sells, at the prices it charges. This
			// table listed two of them at figures the site had stopped using.
			array( __( 'Single site', 'priceveil-for-woocommerce' ), '$69', __( 'per year', 'priceveil-for-woocommerce' ), false ),
			array( __( 'Up to 5 sites', 'priceveil-for-woocommerce' ), '$149', __( 'per year', 'priceveil-for-woocommerce' ), true ),
			array( __( 'Up to 20 sites', 'priceveil-for-woocommerce' ), '$299', __( 'per year', 'priceveil-for-woocommerce' ), false ),
		);
		echo '<div class="qg-up-plans">';
		foreach ( $plans as $plan ) {
			echo '<div class="qg-up-plan' . ( $plan[3] ? ' qg-up-plan--hot' : '' ) . '">';
			if ( $plan[3] ) {
				echo '<span class="qg-up-plan-flag">' . esc_html__( 'Best value', 'priceveil-for-woocommerce' ) . '</span>';
			}
			echo '<h3>' . esc_html( $plan[0] ) . '</h3>';
			echo '<p class="qg-up-price">' . esc_html( $plan[1] ) . '<small> ' . esc_html( $plan[2] ) . '</small></p>';
			echo '<ul class="qg-up-plan-list">';
			echo '<li>' . esc_html__( 'Every Pro feature', 'priceveil-for-woocommerce' ) . '</li>';
			echo '<li>' . esc_html__( 'Updates & priority support', 'priceveil-for-woocommerce' ) . '</li>';
			echo '<li>' . esc_html__( '14-day money-back guarantee', 'priceveil-for-woocommerce' ) . '</li>';
			echo '</ul>';
			echo '<a class="qg-up-cta" href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html__( 'Get Pro', 'priceveil-for-woocommerce' ) . '</a>';
			echo '</div>';
		}
		echo '</div>';
		echo '<p class="qg-up-guarantee">' . esc_html__( 'Not for you? Every licence comes with a no-questions 14-day money-back guarantee. Keep using the free version — it stays fully functional either way.', 'priceveil-for-woocommerce' ) . '</p>';

		/* ---- purchase FAQ ---- */
		echo '<h2 class="qg-up-h2">' . esc_html__( 'Purchase FAQ', 'priceveil-for-woocommerce' ) . '</h2>';
		$faq = array(
			array(
				__( 'What happens to my settings and quotes when I upgrade?', 'priceveil-for-woocommerce' ),
				__( 'Everything carries over. Pro installs alongside your data — settings, existing quote orders and labels stay exactly as they are; the free plugin steps aside automatically.', 'priceveil-for-woocommerce' ),
			),
			array(
				__( 'What if I let the licence expire?', 'priceveil-for-woocommerce' ),
				__( 'Pro features stop, updates stop, but nothing breaks: hiding, catalog mode and quote collection keep working exactly like the free version, and your data is untouched.', 'priceveil-for-woocommerce' ),
			),
			array(
				__( 'Do you charge per quote or per order?', 'priceveil-for-woocommerce' ),
				__( 'No. Flat yearly licence, unlimited products, quotes and customers.', 'priceveil-for-woocommerce' ),
			),
			array(
				__( 'Is Pro compatible with my theme, HPOS and block themes?', 'priceveil-for-woocommerce' ),
				__( 'Yes — Pro uses the same leak-tested engine as free (verified on Storefront, Astra, Kadence, GeneratePress, OceanWP, Botiga, Flatsome, Elementor and the block themes), and is fully HPOS-compatible.', 'priceveil-for-woocommerce' ),
			),
			array(
				__( 'How do I get support?', 'priceveil-for-woocommerce' ),
				__( 'Pro licences include priority email support with a real human. Free users are welcome on the wordpress.org forum.', 'priceveil-for-woocommerce' ),
			),
		);
		echo '<div class="qg-up-faq">';
		foreach ( $faq as $qa ) {
			echo '<details class="qg-faq"><summary>' . esc_html( $qa[0] ) . '</summary><div class="qg-faq-answer"><p>' . esc_html( $qa[1] ) . '</p></div></details>';
		}
		echo '</div>';

		/* ---- closing band ---- */
		echo '<div class="qg-up-band"><p>' . esc_html__( 'Every quote request you answer by hand is a sale waiting on you. Pro answers it in one click.', 'priceveil-for-woocommerce' ) . '</p>';
		echo '<a class="qg-up-cta" href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html__( 'Upgrade now', 'priceveil-for-woocommerce' ) . '</a></div>';
		// --- Eren Labs Store Suite: the single cross-sell this screen carries. ---
		echo '<div class="qg-up-suite-seam" aria-hidden="true"></div>';
		echo '<section class="qg-up-suite">';
		echo '<div class="qg-up-suite-hero">';
		echo '<div class="qg-up-suite-hero-copy">';
		echo '<p class="qg-up-suite-eyebrow"><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></svg>' . esc_html__( 'Eren Labs Store Suite', 'priceveil-for-woocommerce' ) . '</p>';
		echo '<h2>' . esc_html__( 'Six plugins. One licence key.', 'priceveil-for-woocommerce' ) . '</h2>';
		echo '<p class="qg-up-suite-lede">' . esc_html__( 'The back office of a real shop is not one job. Counting, purchasing, the till, variations, categories and quotes are six of them, and every Eren Labs plugin does exactly one. The Suite is all six for less than half the price of four.', 'priceveil-for-woocommerce' ) . '</p>';
		/* translators: 1: yearly price of the Store Suite, 2: what the six plugins cost bought separately. */
		echo '<p class="qg-up-suite-price">' . sprintf( esc_html__( '%1$s a year, all six, one site. Bought separately: %2$s.', 'priceveil-for-woocommerce' ), esc_html( '$299' ), esc_html( '$444' ) ) . '</p>';
		echo '<p class="qg-up-suite-cta">';
		echo '<a class="qg-up-suite-btn" href="' . esc_url( $suite_url ) . '" target="_blank" rel="noopener">' . esc_html__( 'Get the Store Suite', 'priceveil-for-woocommerce' ) . '</a>';
		echo '</p>';
		echo '<p class="qg-up-suite-note">' . esc_html__( '14-day refund. Cancel any time.', 'priceveil-for-woocommerce' ) . '</p>';
		echo '</div>';
		echo '<div class="qg-up-suite-hero-art" aria-hidden="true">';
		echo '<div class="qg-up-suite-key"><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M15 7a4 4 0 1 0-3.9 5H13v2h2v2h2v-2h2l2-2-4-4Z"/><circle cx="15" cy="7" r="1"/></svg><span>SUITE-KEY</span></div>';
		echo '<div class="qg-up-suite-fan">';
		echo '<span class="qg-up-suite-chip"><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg>Stocktake</span>';
		echo '<span class="qg-up-suite-chip"><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg>PurchaseDesk</span>';
		echo '<span class="qg-up-suite-chip"><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg>Retail POS</span>';
		echo '<span class="qg-up-suite-chip"><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg>Quick Variable Products</span>';
		echo '<span class="qg-up-suite-chip"><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg>Smart Categories</span>';
		echo '<span class="qg-up-suite-chip is-mine"><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg>PriceVeil</span>';
		echo '</div>';
		echo '</div>';
		echo '</div>';
		echo '<h3 class="qg-up-suite-h">' . esc_html__( 'What you get', 'priceveil-for-woocommerce' ) . '</h3>';
		echo '<p class="qg-up-suite-sub">' . esc_html__( 'Six separate plugins. Install the ones you need, when you need them — the licence already covers all of them.', 'priceveil-for-woocommerce' ) . '</p>';
		echo '<ul class="qg-up-suite-grid">';
		echo '<li class="qg-up-suite-item">';
		echo '<div class="qg-up-suite-visual">';
		echo '<figure class="qg-up-suite-shot">';
		echo '<div class="qg-up-suite-win">';
		echo '<div class="qg-up-suite-win-bar"><i></i><i></i><i></i>';
		echo '<span>' . esc_html__( 'Stocktake — Session #48', 'priceveil-for-woocommerce' ) . '</span>';
		echo '</div>';
		echo '<div class="qg-up-suite-win-chips">';
		echo '<span class="qg-up-suite-tag">' . esc_html__( 'Zone A', 'priceveil-for-woocommerce' ) . '</span>';
		echo '<span class="qg-up-suite-tag">' . esc_html__( '3 counters', 'priceveil-for-woocommerce' ) . '</span>';
		echo '<span class="qg-up-suite-tag is-hot">' . esc_html__( 'Blind count', 'priceveil-for-woocommerce' ) . '</span>';
		echo '</div>';
		echo '<table class="qg-up-suite-win-tbl">';
		echo '<thead><tr>';
		echo '<th>' . esc_html__( 'Product', 'priceveil-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'System', 'priceveil-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'Counted', 'priceveil-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'Diff', 'priceveil-for-woocommerce' ) . '</th>';
		echo '</tr></thead>';
		echo '<tbody>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Linen Shirt — M', 'priceveil-for-woocommerce' ) . '</td>';
		echo '<td>51</td>';
		echo '<td>48</td>';
		echo '<td class="is-bad">−3</td>';
		echo '</tr>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Linen Shirt — L', 'priceveil-for-woocommerce' ) . '</td>';
		echo '<td>22</td>';
		echo '<td>22</td>';
		echo '<td class="is-dim">0</td>';
		echo '</tr>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Cotton Tee — S', 'priceveil-for-woocommerce' ) . '</td>';
		echo '<td>14</td>';
		echo '<td>17</td>';
		echo '<td class="is-ok">+3</td>';
		echo '</tr>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Wool Scarf', 'priceveil-for-woocommerce' ) . '</td>';
		echo '<td>8</td>';
		echo '<td>8</td>';
		echo '<td class="is-dim">0</td>';
		echo '</tr>';
		echo '</tbody>';
		echo '</table>';
		echo '</div>';
		echo '<figcaption>' . esc_html__( 'Nothing touches live stock until you apply — and the apply writes a restore point first.', 'priceveil-for-woocommerce' ) . '</figcaption>';
		echo '</figure>';
		echo '</div>';
		echo '<div class="qg-up-suite-body">';
		echo '<div class="qg-up-suite-head">';
		echo '<strong>Stocktake</strong>';
		/* translators: %s: what this plugin costs on its own, per year. */
		echo '<span class="qg-up-suite-own">' . sprintf( esc_html__( '%s on its own', 'priceveil-for-woocommerce' ), esc_html( '$79' ) ) . '</span>';
		echo '</div>';
		echo '<p class="qg-up-suite-role">' . esc_html__( 'Count your shelves and reconcile what you find against what WooCommerce thinks.', 'priceveil-for-woocommerce' ) . '</p>';
		echo '<p class="qg-up-suite-story">' . esc_html__( 'Every shop’s stock number drifts. The question is never whether it is wrong — it is by how much, on which shelf, and whether the correction can be undone when somebody counts the same box twice.', 'priceveil-for-woocommerce' ) . '</p>';
		echo '<ul class="qg-up-suite-does">';
		echo '<li><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Stock Pulse: total units and value, what is selling, what is about to run out, and what has sat still for months', 'priceveil-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Scan a product at the shelf, see the live per-variant breakdown, and fix a wrong quantity on the spot — audit-logged', 'priceveil-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Count box by box across several passes, or book a delivery straight into stock with receiving mode', 'priceveil-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Every apply keeps a restore point: browse the whole history and roll back to any of them, not just the last one', 'priceveil-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Let staff count without admin access, see who counted what, and require approval before anything touches live stock', 'priceveil-for-woocommerce' ) . '</span></li>';
		echo '</ul>';
		echo '<p class="qg-up-suite-for">';
		echo '<b>' . esc_html__( 'Best for', 'priceveil-for-woocommerce' ) . '</b> ' . esc_html__( 'Shops whose stock number has stopped matching the shelf.', 'priceveil-for-woocommerce' ) . '';
		echo '</p>';
		echo '<p class="qg-up-suite-morerow">';
		echo '<a class="qg-up-suite-more" href="' . esc_url( 'https://erenlabs.net/plugins/stocktake/' ) . '" target="_blank" rel="noopener">' . esc_html__( 'See the full page', 'priceveil-for-woocommerce' ) . '</a>';
		echo '</p>';
		echo '</div>';
		echo '</li>';
		echo '<li class="qg-up-suite-item">';
		echo '<div class="qg-up-suite-visual">';
		echo '<figure class="qg-up-suite-shot">';
		echo '<div class="qg-up-suite-win">';
		echo '<div class="qg-up-suite-win-bar"><i></i><i></i><i></i>';
		echo '<span>' . esc_html__( 'Purchase order PO-1042 — Anadolu Tekstil', 'priceveil-for-woocommerce' ) . '</span>';
		echo '</div>';
		echo '<div class="qg-up-suite-win-chips">';
		echo '<span class="qg-up-suite-tag is-hot">' . esc_html__( 'Partially received', 'priceveil-for-woocommerce' ) . '</span>';
		echo '<span class="qg-up-suite-tag">' . esc_html__( 'Due 12 Sep', 'priceveil-for-woocommerce' ) . '</span>';
		echo '<span class="qg-up-suite-tag">' . esc_html__( '4 lines', 'priceveil-for-woocommerce' ) . '</span>';
		echo '</div>';
		echo '<table class="qg-up-suite-win-tbl">';
		echo '<thead><tr>';
		echo '<th>' . esc_html__( 'Item', 'priceveil-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'Ordered', 'priceveil-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'Received', 'priceveil-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'Unit cost', 'priceveil-for-woocommerce' ) . '</th>';
		echo '</tr></thead>';
		echo '<tbody>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Linen Shirt — M', 'priceveil-for-woocommerce' ) . '</td>';
		echo '<td>60</td>';
		echo '<td>40</td>';
		echo '<td>4.85</td>';
		echo '</tr>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Linen Shirt — L', 'priceveil-for-woocommerce' ) . '</td>';
		echo '<td>40</td>';
		echo '<td>40</td>';
		echo '<td class="is-ok">4.85</td>';
		echo '</tr>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Cotton Tee — S', 'priceveil-for-woocommerce' ) . '</td>';
		echo '<td>20</td>';
		echo '<td>0</td>';
		echo '<td class="is-bad">3.10</td>';
		echo '</tr>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Wool Scarf', 'priceveil-for-woocommerce' ) . '</td>';
		echo '<td>30</td>';
		echo '<td>30</td>';
		echo '<td class="is-ok">7.20</td>';
		echo '</tr>';
		echo '</tbody>';
		echo '</table>';
		echo '</div>';
		echo '<figcaption>' . esc_html__( 'Each receipt re-blends the weighted-average cost, so margin is measured against what you really paid.', 'priceveil-for-woocommerce' ) . '</figcaption>';
		echo '</figure>';
		echo '</div>';
		echo '<div class="qg-up-suite-body">';
		echo '<div class="qg-up-suite-head">';
		echo '<strong>PurchaseDesk</strong>';
		/* translators: %s: what this plugin costs on its own, per year. */
		echo '<span class="qg-up-suite-own">' . sprintf( esc_html__( '%s on its own', 'priceveil-for-woocommerce' ), esc_html( '$79' ) ) . '</span>';
		echo '</div>';
		echo '<p class="qg-up-suite-role">' . esc_html__( 'Order from suppliers, receive the goods, and know what each item really cost.', 'priceveil-for-woocommerce' ) . '</p>';
		echo '<p class="qg-up-suite-story">' . esc_html__( 'A margin report is only as honest as the cost behind it. Purchase orders, part deliveries and freight all move that number, and a spreadsheet loses track of it by the second delivery.', 'priceveil-for-woocommerce' ) . '</p>';
		echo '<ul class="qg-up-suite-does">';
		echo '<li><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Weighted-average cost that blends what you already hold with what just arrived — the number an honest margin needs', 'priceveil-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Turn the reorder list into draft purchase orders in one click, grouped by supplier', 'priceveil-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'See what is still outstanding per product across every open order, so you never re-buy something already on a truck', 'priceveil-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Stock value at cost, spend by supplier and the value still on order — numbers you would otherwise rebuild by hand', 'priceveil-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Receive a delivery with your phone camera: no scanner, no app, and no frame ever leaves the device', 'priceveil-for-woocommerce' ) . '</span></li>';
		echo '</ul>';
		echo '<p class="qg-up-suite-for">';
		echo '<b>' . esc_html__( 'Best for', 'priceveil-for-woocommerce' ) . '</b> ' . esc_html__( 'Shops that buy to resell and need a cost they can defend.', 'priceveil-for-woocommerce' ) . '';
		echo '</p>';
		echo '<p class="qg-up-suite-morerow">';
		echo '<a class="qg-up-suite-more" href="' . esc_url( 'https://erenlabs.net/plugins/purchasedesk/' ) . '" target="_blank" rel="noopener">' . esc_html__( 'See the full page', 'priceveil-for-woocommerce' ) . '</a>';
		echo '</p>';
		echo '</div>';
		echo '</li>';
		echo '<li class="qg-up-suite-item">';
		echo '<div class="qg-up-suite-visual">';
		echo '<figure class="qg-up-suite-shot">';
		echo '<div class="qg-up-suite-win">';
		echo '<div class="qg-up-suite-win-bar"><i></i><i></i><i></i>';
		echo '<span>' . esc_html__( 'Till — Register 1', 'priceveil-for-woocommerce' ) . '</span>';
		echo '</div>';
		echo '<div class="qg-up-suite-win-chips">';
		echo '<span class="qg-up-suite-tag">' . esc_html__( 'Walk-in', 'priceveil-for-woocommerce' ) . '</span>';
		echo '<span class="qg-up-suite-tag is-hot">' . esc_html__( 'Counter price', 'priceveil-for-woocommerce' ) . '</span>';
		echo '<span class="qg-up-suite-tag">' . esc_html__( 'Scanning', 'priceveil-for-woocommerce' ) . '</span>';
		echo '</div>';
		echo '<table class="qg-up-suite-win-tbl">';
		echo '<thead><tr>';
		echo '<th>' . esc_html__( 'Item', 'priceveil-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'Qty', 'priceveil-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'Line', 'priceveil-for-woocommerce' ) . '</th>';
		echo '</tr></thead>';
		echo '<tbody>';
		echo '<tr>';
		echo '<td colspan="3" class="is-scan"><span class="qg-up-suite-beam"></span><em>8690001234567</em></td>';
		echo '</tr>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Linen Shirt — M', 'priceveil-for-woocommerce' ) . '</td>';
		echo '<td>1</td>';
		echo '<td>39.99</td>';
		echo '</tr>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Cotton Tee — S', 'priceveil-for-woocommerce' ) . '</td>';
		echo '<td>2</td>';
		echo '<td>39.98</td>';
		echo '</tr>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Cash 50.00 + Card 29.97', 'priceveil-for-woocommerce' ) . '</td>';
		echo '<td></td>';
		echo '<td class="is-ok">79.97</td>';
		echo '</tr>';
		echo '</tbody>';
		echo '</table>';
		echo '</div>';
		echo '<figcaption>' . esc_html__( 'One sale, two tenders, each recorded separately — and it lands as an ordinary WooCommerce order.', 'priceveil-for-woocommerce' ) . '</figcaption>';
		echo '</figure>';
		echo '</div>';
		echo '<div class="qg-up-suite-body">';
		echo '<div class="qg-up-suite-head">';
		echo '<strong>Retail POS</strong>';
		/* translators: %s: what this plugin costs on its own, per year. */
		echo '<span class="qg-up-suite-own">' . sprintf( esc_html__( '%s on its own', 'priceveil-for-woocommerce' ), esc_html( '$99' ) ) . '</span>';
		echo '</div>';
		echo '<p class="qg-up-suite-role">' . esc_html__( 'Sell at the counter on the same products, stock and orders as your shop.', 'priceveil-for-woocommerce' ) . '</p>';
		echo '<p class="qg-up-suite-story">' . esc_html__( 'A cloud till bills every month, per register, forever — and keeps your sales somewhere else. This one runs inside your own WordPress, and every sale is an ordinary WooCommerce order.', 'priceveil-for-woocommerce' ) . '</p>';
		echo '<ul class="qg-up-suite-does">';
		echo '<li><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Settle one sale with several tenders, each recorded separately instead of forced into a single box', 'priceveil-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Cash register with opening float, cash-ins and expenses; close the day against a counted total', 'priceveil-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Exchange and return at the counter without doing the arithmetic by hand', 'priceveil-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'A counter price separate from your website price, plus a library of ready-made discount campaigns', 'priceveil-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'A partial payment books the remainder to the customer’s account, with the balance, aging and reminders carried for you', 'priceveil-for-woocommerce' ) . '</span></li>';
		echo '</ul>';
		echo '<p class="qg-up-suite-for">';
		echo '<b>' . esc_html__( 'Best for', 'priceveil-for-woocommerce' ) . '</b> ' . esc_html__( 'A physical counter that should not need a second system.', 'priceveil-for-woocommerce' ) . '';
		echo '</p>';
		echo '<p class="qg-up-suite-morerow">';
		echo '<a class="qg-up-suite-more" href="' . esc_url( 'https://erenlabs.net/plugins/retail-pos/' ) . '" target="_blank" rel="noopener">' . esc_html__( 'See the full page', 'priceveil-for-woocommerce' ) . '</a>';
		echo '</p>';
		echo '</div>';
		echo '</li>';
		echo '<li class="qg-up-suite-item">';
		echo '<div class="qg-up-suite-visual">';
		echo '<figure class="qg-up-suite-shot">';
		echo '<div class="qg-up-suite-win">';
		echo '<div class="qg-up-suite-win-bar"><i></i><i></i><i></i>';
		echo '<span>' . esc_html__( 'Catalog Bulk Editor', 'priceveil-for-woocommerce' ) . '</span>';
		echo '</div>';
		echo '<div class="qg-up-suite-win-chips">';
		echo '<span class="qg-up-suite-tag">' . esc_html__( 'Dresses', 'priceveil-for-woocommerce' ) . '</span>';
		echo '<span class="qg-up-suite-tag">' . esc_html__( 'On sale', 'priceveil-for-woocommerce' ) . '</span>';
		echo '<span class="qg-up-suite-tag is-hot">' . esc_html__( 'Margin < 30%', 'priceveil-for-woocommerce' ) . '</span>';
		echo '</div>';
		echo '<table class="qg-up-suite-win-tbl">';
		echo '<thead><tr>';
		echo '<th>' . esc_html__( 'Variation', 'priceveil-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'Now', 'priceveil-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'New', 'priceveil-for-woocommerce' ) . '</th>';
		echo '</tr></thead>';
		echo '<tbody>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Red / S', 'priceveil-for-woocommerce' ) . '</td>';
		echo '<td>29.90</td>';
		echo '<td class="is-ok">39.99</td>';
		echo '</tr>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Red / M', 'priceveil-for-woocommerce' ) . '</td>';
		echo '<td>29.90</td>';
		echo '<td class="is-ok">39.99</td>';
		echo '</tr>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Blue / S', 'priceveil-for-woocommerce' ) . '</td>';
		echo '<td>34.90</td>';
		echo '<td class="is-ok">44.99</td>';
		echo '</tr>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Blue / M — edited by Ayşe', 'priceveil-for-woocommerce' ) . '</td>';
		echo '<td>34.90</td>';
		echo '<td class="is-dim">' . esc_html__( 'skipped', 'priceveil-for-woocommerce' ) . '</td>';
		echo '</tr>';
		echo '</tbody>';
		echo '</table>';
		echo '</div>';
		echo '<figcaption>' . esc_html__( '32 of 214 variations match. A row a teammate changed after your run is skipped, never clobbered.', 'priceveil-for-woocommerce' ) . '</figcaption>';
		echo '</figure>';
		echo '</div>';
		echo '<div class="qg-up-suite-body">';
		echo '<div class="qg-up-suite-head">';
		echo '<strong>Quick Variable Products</strong>';
		/* translators: %s: what this plugin costs on its own, per year. */
		echo '<span class="qg-up-suite-own">' . sprintf( esc_html__( '%s on its own', 'priceveil-for-woocommerce' ), esc_html( '$59' ) ) . '</span>';
		echo '</div>';
		echo '<p class="qg-up-suite-role">' . esc_html__( 'Build and bulk-edit variations without touching them one at a time.', 'priceveil-for-woocommerce' ) . '</p>';
		echo '<p class="qg-up-suite-story">' . esc_html__( 'Changing four hundred variation prices by hand is a day of work and one wrong click from a disaster. The dangerous part is not making the edit — it is not being able to take it back.', 'priceveil-for-woocommerce' ) . '</p>';
		echo '<ul class="qg-up-suite-does">';
		echo '<li><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Change price, cost, stock, tax, taxonomy and text across everything matching your filters, with an exact preview first', 'priceveil-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Before a single value is saved, the run snapshots every field it is about to touch', 'priceveil-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Undo restores a field only if its current value still matches what the run wrote — verified with a hash', 'priceveil-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'If a teammate edited a row after your run, undo skips exactly that row: nothing newer is ever lost', 'priceveil-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Price straight from cost and a target margin with charm endings, then save the recipe and re-run it', 'priceveil-for-woocommerce' ) . '</span></li>';
		echo '</ul>';
		echo '<p class="qg-up-suite-for">';
		echo '<b>' . esc_html__( 'Best for', 'priceveil-for-woocommerce' ) . '</b> ' . esc_html__( 'Catalogues where one product means twenty rows.', 'priceveil-for-woocommerce' ) . '';
		echo '</p>';
		echo '<p class="qg-up-suite-morerow">';
		echo '<a class="qg-up-suite-more" href="' . esc_url( 'https://erenlabs.net/plugins/quick-variable-products/' ) . '" target="_blank" rel="noopener">' . esc_html__( 'See the full page', 'priceveil-for-woocommerce' ) . '</a>';
		echo '</p>';
		echo '</div>';
		echo '</li>';
		echo '<li class="qg-up-suite-item">';
		echo '<div class="qg-up-suite-visual">';
		echo '<figure class="qg-up-suite-shot">';
		echo '<div class="qg-up-suite-win">';
		echo '<div class="qg-up-suite-win-bar"><i></i><i></i><i></i>';
		echo '<span>' . esc_html__( 'Rule → generated pages', 'priceveil-for-woocommerce' ) . '</span>';
		echo '</div>';
		echo '<div class="qg-up-suite-win-chips">';
		echo '<span class="qg-up-suite-tag">' . esc_html__( 'Colour is Red', 'priceveil-for-woocommerce' ) . '</span>';
		echo '<span class="qg-up-suite-tag is-dim">' . esc_html__( 'AND', 'priceveil-for-woocommerce' ) . '</span>';
		echo '<span class="qg-up-suite-tag">' . esc_html__( 'Type is Dress', 'priceveil-for-woocommerce' ) . '</span>';
		echo '</div>';
		echo '<table class="qg-up-suite-win-tbl">';
		echo '<thead><tr>';
		echo '<th>' . esc_html__( 'Generated page', 'priceveil-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'Products', 'priceveil-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'Status', 'priceveil-for-woocommerce' ) . '</th>';
		echo '</tr></thead>';
		echo '<tbody>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Red Dresses', 'priceveil-for-woocommerce' ) . '</td>';
		echo '<td>48</td>';
		echo '<td class="is-ok">' . esc_html__( 'indexable', 'priceveil-for-woocommerce' ) . '</td>';
		echo '</tr>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Red Midi Dresses', 'priceveil-for-woocommerce' ) . '</td>';
		echo '<td>17</td>';
		echo '<td class="is-ok">' . esc_html__( 'indexable', 'priceveil-for-woocommerce' ) . '</td>';
		echo '</tr>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Red Summer Dresses', 'priceveil-for-woocommerce' ) . '</td>';
		echo '<td>9</td>';
		echo '<td class="is-ok">' . esc_html__( 'indexable', 'priceveil-for-woocommerce' ) . '</td>';
		echo '</tr>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Red XL Dresses', 'priceveil-for-woocommerce' ) . '</td>';
		echo '<td>0</td>';
		echo '<td class="is-dim">' . esc_html__( 'skipped', 'priceveil-for-woocommerce' ) . '</td>';
		echo '</tr>';
		echo '</tbody>';
		echo '</table>';
		echo '</div>';
		echo '<figcaption>' . esc_html__( 'A page for every combination worth ranking. Empty ones are skipped, so no thin page ever ships.', 'priceveil-for-woocommerce' ) . '</figcaption>';
		echo '</figure>';
		echo '</div>';
		echo '<div class="qg-up-suite-body">';
		echo '<div class="qg-up-suite-head">';
		echo '<strong>Smart Categories</strong>';
		/* translators: %s: what this plugin costs on its own, per year. */
		echo '<span class="qg-up-suite-own">' . sprintf( esc_html__( '%s on its own', 'priceveil-for-woocommerce' ), esc_html( '$59' ) ) . '</span>';
		echo '</div>';
		echo '<p class="qg-up-suite-role">' . esc_html__( 'Turn one category into hundreds of self-updating landing pages.', 'priceveil-for-woocommerce' ) . '</p>';
		echo '<p class="qg-up-suite-story">' . esc_html__( 'Shoppers do not search “dresses”. They search “red xl dress” and “beige summer dress”. Those long-tail queries convert — and building a page for each of them by hand is impossible.', 'priceveil-for-woocommerce' ) . '</p>';
		echo '<ul class="qg-up-suite-does">';
		echo '<li><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'A real category page for every attribute combination worth ranking', 'priceveil-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Products flow in on their own: add a new colour and its page appears, filled and indexable', 'priceveil-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Combinations with no products are skipped, so you never ship a thin page', 'priceveil-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'The template composer shows a live example and the exact page count before you commit', 'priceveil-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'A category you made yourself is never adopted or overwritten, and removing the generator leaves the pages as normal categories you own', 'priceveil-for-woocommerce' ) . '</span></li>';
		echo '</ul>';
		echo '<p class="qg-up-suite-for">';
		echo '<b>' . esc_html__( 'Best for', 'priceveil-for-woocommerce' ) . '</b> ' . esc_html__( 'Catalogues with attributes people actually search by.', 'priceveil-for-woocommerce' ) . '';
		echo '</p>';
		echo '<p class="qg-up-suite-morerow">';
		echo '<a class="qg-up-suite-more" href="' . esc_url( 'https://erenlabs.net/plugins/smart-categories/' ) . '" target="_blank" rel="noopener">' . esc_html__( 'See the full page', 'priceveil-for-woocommerce' ) . '</a>';
		echo '</p>';
		echo '</div>';
		echo '</li>';
		echo '<li class="qg-up-suite-item is-mine">';
		echo '<div class="qg-up-suite-visual">';
		echo '<figure class="qg-up-suite-shot">';
		echo '<div class="qg-up-suite-win">';
		echo '<div class="qg-up-suite-win-bar"><i></i><i></i><i></i>';
		echo '<span>' . esc_html__( 'Product page — who sees what', 'priceveil-for-woocommerce' ) . '</span>';
		echo '</div>';
		echo '<div class="qg-up-suite-win-chips">';
		echo '<span class="qg-up-suite-tag is-hot">' . esc_html__( 'Hidden for guests', 'priceveil-for-woocommerce' ) . '</span>';
		echo '<span class="qg-up-suite-tag">' . esc_html__( '3 groups', 'priceveil-for-woocommerce' ) . '</span>';
		echo '<span class="qg-up-suite-tag">' . esc_html__( 'Quotes on', 'priceveil-for-woocommerce' ) . '</span>';
		echo '</div>';
		echo '<table class="qg-up-suite-win-tbl">';
		echo '<thead><tr>';
		echo '<th>' . esc_html__( 'Audience', 'priceveil-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'Sees', 'priceveil-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'Action', 'priceveil-for-woocommerce' ) . '</th>';
		echo '</tr></thead>';
		echo '<tbody>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Guest', 'priceveil-for-woocommerce' ) . '</td>';
		echo '<td>' . esc_html__( '•••••', 'priceveil-for-woocommerce' ) . '</td>';
		echo '<td class="is-hot">' . esc_html__( 'Request a quote', 'priceveil-for-woocommerce' ) . '</td>';
		echo '</tr>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Retail customer', 'priceveil-for-woocommerce' ) . '</td>';
		echo '<td>49.90</td>';
		echo '<td class="is-dim">' . esc_html__( 'Add to cart', 'priceveil-for-woocommerce' ) . '</td>';
		echo '</tr>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Market group', 'priceveil-for-woocommerce' ) . '</td>';
		echo '<td>39.92</td>';
		echo '<td class="is-ok">' . esc_html__( 'Add to cart', 'priceveil-for-woocommerce' ) . '</td>';
		echo '</tr>';
		echo '<tr>';
		echo '<td>' . esc_html__( 'Wholesale group', 'priceveil-for-woocommerce' ) . '</td>';
		echo '<td>34.93</td>';
		echo '<td class="is-ok">' . esc_html__( 'Add to cart', 'priceveil-for-woocommerce' ) . '</td>';
		echo '</tr>';
		echo '</tbody>';
		echo '</table>';
		echo '</div>';
		echo '<figcaption>' . esc_html__( 'One catalogue, four audiences — consistent on the storefront, the Store API, REST and GraphQL.', 'priceveil-for-woocommerce' ) . '</figcaption>';
		echo '</figure>';
		echo '</div>';
		echo '<div class="qg-up-suite-body">';
		echo '<div class="qg-up-suite-head">';
		echo '<strong>PriceVeil</strong>';
		echo '<span class="qg-up-suite-have">' . esc_html__( 'You have this', 'priceveil-for-woocommerce' ) . '</span>';
		/* translators: %s: what this plugin costs on its own, per year. */
		echo '<span class="qg-up-suite-own">' . sprintf( esc_html__( '%s on its own', 'priceveil-for-woocommerce' ), esc_html( '$69' ) ) . '</span>';
		echo '</div>';
		echo '<p class="qg-up-suite-role">' . esc_html__( 'Hide prices from the public and take quote requests instead.', 'priceveil-for-woocommerce' ) . '</p>';
		echo '<p class="qg-up-suite-story">' . esc_html__( 'Some catalogues should not show one price to everyone — trade pricing, project work, anything negotiated. The difficulty is doing it without breaking the shop for the customers who should see a price.', 'priceveil-for-woocommerce' ) . '</p>';
		echo '<ul class="qg-up-suite-does">';
		echo '<li><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Customer groups with their own pricing, consistent across storefront, Store API, REST and GraphQL', 'priceveil-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Set line prices in WooCommerce’s own editor, pick an expiry and send — the customer accepts from a secure link and it becomes a payable order', 'priceveil-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Hide only chosen categories or products, or everything except them, and whitelist the roles that always see prices', 'priceveil-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Customers collect several products into one request instead of sending a form per product', 'priceveil-for-woocommerce' ) . '</span></li>';
		echo '<li><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg><span>' . esc_html__( 'Quotes expire on the date you set, with a reminder 48 hours before, so no deal dies of silence', 'priceveil-for-woocommerce' ) . '</span></li>';
		echo '</ul>';
		echo '<p class="qg-up-suite-for">';
		echo '<b>' . esc_html__( 'Best for', 'priceveil-for-woocommerce' ) . '</b> ' . esc_html__( 'Trade, B2B, and anything priced per deal.', 'priceveil-for-woocommerce' ) . '';
		echo '</p>';
		echo '<p class="qg-up-suite-morerow">';
		echo '<a class="qg-up-suite-more" href="' . esc_url( 'https://erenlabs.net/plugins/priceveil/' ) . '" target="_blank" rel="noopener">' . esc_html__( 'See the full page', 'priceveil-for-woocommerce' ) . '</a>';
		echo '</p>';
		echo '</div>';
		echo '</li>';
		echo '</ul>';
		echo '<h3 class="qg-up-suite-h">' . esc_html__( 'How they fit together', 'priceveil-for-woocommerce' ) . '</h3>';
		echo '<div class="qg-up-suite-together">';
		echo '<div class="qg-up-suite-tog">';
		echo '<h4><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M9 2v6"/><path d="M15 2v6"/><path d="M6 8h12v3a6 6 0 0 1-12 0Z"/><path d="M12 17v5"/></svg>' . esc_html__( 'They run on your own shop data', 'priceveil-for-woocommerce' ) . '</h4>';
		echo '<p>' . esc_html__( 'Every one of them reads and writes WooCommerce’s own products, orders and stock. Nothing is copied into a second system, and nothing stops working if you switch one off.', 'priceveil-for-woocommerce' ) . '</p>';
		echo '</div>';
		echo '<div class="qg-up-suite-tog">';
		echo '<h4><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M9 2v6"/><path d="M15 2v6"/><path d="M6 8h12v3a6 6 0 0 1-12 0Z"/><path d="M12 17v5"/></svg>' . esc_html__( 'Install only what you need', 'priceveil-for-woocommerce' ) . '</h4>';
		echo '<p>' . esc_html__( 'They are six separate plugins, not one big one. Activate the rest the day you need them — the licence already covers them.', 'priceveil-for-woocommerce' ) . '</p>';
		echo '</div>';
		echo '<div class="qg-up-suite-tog">';
		echo '<h4><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M9 2v6"/><path d="M15 2v6"/><path d="M6 8h12v3a6 6 0 0 1-12 0Z"/><path d="M12 17v5"/></svg>' . esc_html__( 'One key does all of it', 'priceveil-for-woocommerce' ) . '</h4>';
		echo '<p>' . esc_html__( 'Enter the key once. Every Suite plugin already installed activates itself from it, and so does the next one you install.', 'priceveil-for-woocommerce' ) . '</p>';
		echo '</div>';
		echo '</div>';
		echo '<h3 class="qg-up-suite-h">' . esc_html__( 'The arithmetic', 'priceveil-for-woocommerce' ) . '</h3>';
		echo '<div class="qg-up-suite-money">';
		echo '<div class="qg-up-suite-money-col">';
		echo '<table class="qg-up-suite-maths">';
		echo '<tbody>';
		echo '<tr><th scope="row">Stocktake</th>';
		echo '<td>' . esc_html( '$79' ) . '</td></tr>';
		echo '<tr><th scope="row">PurchaseDesk</th>';
		echo '<td>' . esc_html( '$79' ) . '</td></tr>';
		echo '<tr><th scope="row">Retail POS</th>';
		echo '<td>' . esc_html( '$99' ) . '</td></tr>';
		echo '<tr><th scope="row">Quick Variable Products</th>';
		echo '<td>' . esc_html( '$59' ) . '</td></tr>';
		echo '<tr><th scope="row">Smart Categories</th>';
		echo '<td>' . esc_html( '$59' ) . '</td></tr>';
		echo '<tr class="is-mine"><th scope="row">PriceVeil</th>';
		echo '<td>' . esc_html( '$69' ) . '</td></tr>';
		echo '</tbody>';
		echo '<tfoot>';
		echo '<tr class="qg-up-suite-sum"><th scope="row">' . esc_html__( 'Bought separately', 'priceveil-for-woocommerce' ) . '</th>';
		echo '<td>' . esc_html( '$444' ) . '</td></tr>';
		echo '<tr class="qg-up-suite-total"><th scope="row">' . esc_html__( 'Store Suite', 'priceveil-for-woocommerce' ) . '</th>';
		echo '<td>' . esc_html( '$299' ) . '</td></tr>';
		echo '<tr class="qg-up-suite-save"><th scope="row">' . esc_html__( 'You keep', 'priceveil-for-woocommerce' ) . '</th>';
		echo '<td>' . esc_html( '$145' ) . '</td></tr>';
		echo '</tfoot>';
		echo '</table>';
		echo '<p class="qg-up-suite-fine">' . esc_html__( 'Single-site prices. The 5-site and 20-site tiers of each plugin work the same way — ask and we will quote the Suite at your tier.', 'priceveil-for-woocommerce' ) . '</p>';
		echo '</div>';
		echo '<div class="qg-up-suite-buy">';
		echo '<h4>' . esc_html__( 'Store Suite', 'priceveil-for-woocommerce' ) . '</h4>';
		echo '<p class="qg-up-suite-buy-price"><span>' . esc_html( '$299' ) . '</span>';
		echo '<em>' . esc_html__( 'per year, one site', 'priceveil-for-woocommerce' ) . '</em></p>';
		echo '<ul class="qg-up-suite-buy-list">';
		echo '<li><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg>' . esc_html__( 'All six plugins, every Pro feature', 'priceveil-for-woocommerce' ) . '</li>';
		echo '<li><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg>' . esc_html__( 'One licence key activates them all', 'priceveil-for-woocommerce' ) . '</li>';
		echo '<li><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg>' . esc_html__( 'Products added to the Suite later included', 'priceveil-for-woocommerce' ) . '</li>';
		echo '<li><svg class="qg-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M20 6 9 17l-5-5"/></svg>' . esc_html__( 'Automatic updates and priority support', 'priceveil-for-woocommerce' ) . '</li>';
		echo '</ul>';
		echo '<p class="qg-up-suite-cta">';
		echo '<a class="qg-up-suite-btn" href="' . esc_url( $suite_url ) . '" target="_blank" rel="noopener">' . esc_html__( 'Get the Store Suite', 'priceveil-for-woocommerce' ) . '</a>';
		echo '</p>';
		echo '<p class="qg-up-suite-buy-note">' . esc_html__( '14-day money-back guarantee. Cancel renewal any time.', 'priceveil-for-woocommerce' ) . '</p>';
		echo '</div>';
		echo '</div>';
		echo '<h3 class="qg-up-suite-h">' . esc_html__( 'How it works', 'priceveil-for-woocommerce' ) . '</h3>';
		echo '<ol class="qg-up-suite-how">';
		echo '<li>';
		echo '<h4>' . esc_html__( 'Buy once', 'priceveil-for-woocommerce' ) . '</h4>';
		echo '<p>' . esc_html__( 'One checkout for the whole Suite, not six.', 'priceveil-for-woocommerce' ) . '</p>';
		echo '</li>';
		echo '<li>';
		echo '<h4>' . esc_html__( 'One key arrives', 'priceveil-for-woocommerce' ) . '</h4>';
		echo '<p>' . esc_html__( 'The same licence key covers every product in the bundle.', 'priceveil-for-woocommerce' ) . '</p>';
		echo '</li>';
		echo '<li>';
		echo '<h4>' . esc_html__( 'Each plugin activates itself', 'priceveil-for-woocommerce' ) . '</h4>';
		echo '<p>' . esc_html__( 'Paste it into any Suite plugin. The others pick it up on their own.', 'priceveil-for-woocommerce' ) . '</p>';
		echo '</li>';
		echo '</ol>';
		echo '<h3 class="qg-up-suite-h">' . esc_html__( 'Questions about the Suite', 'priceveil-for-woocommerce' ) . '</h3>';
		echo '<div class="qg-up-suite-faq">';
		echo '<details>';
		echo '<summary>' . esc_html__( 'Do I have to install all six?', 'priceveil-for-woocommerce' ) . '</summary>';
		echo '<p>' . esc_html__( 'No. Install what you need today; the licence already covers the rest, so adding one later costs nothing and needs no new key.', 'priceveil-for-woocommerce' ) . '</p>';
		echo '</details>';
		echo '<details>';
		echo '<summary>' . esc_html__( 'I already bought one of them. What now?', 'priceveil-for-woocommerce' ) . '</summary>';
		echo '<p>' . esc_html__( 'Write to us before you buy the Suite and we will sort out what you already paid — the bundle checkout on its own cannot see your existing licence.', 'priceveil-for-woocommerce' ) . '</p>';
		echo '</details>';
		echo '<details>';
		echo '<summary>' . esc_html__( 'How many sites does one Suite key cover?', 'priceveil-for-woocommerce' ) . '</summary>';
		/* translators: %s: yearly price of the Store Suite. */
		echo '<p>' . sprintf( esc_html__( 'The %s tier is one site, the same as each plugin’s single-site tier. Larger tiers exist; ask and we will quote them.', 'priceveil-for-woocommerce' ), esc_html( '$299' ) ) . '</p>';
		echo '</details>';
		echo '<details>';
		echo '<summary>' . esc_html__( 'What happens when the licence expires?', 'priceveil-for-woocommerce' ) . '</summary>';
		echo '<p>' . esc_html__( 'Nothing is deleted and nothing is taken away from your data. The Pro features lock and the free plugins keep running, exactly as they do today.', 'priceveil-for-woocommerce' ) . '</p>';
		echo '</details>';
		echo '<details>';
		echo '<summary>' . esc_html__( 'Will products added to the Suite later be included?', 'priceveil-for-woocommerce' ) . '</summary>';
		echo '<p>' . esc_html__( 'Yes. The bundle is sold as a membership, so a plugin added to it after you buy becomes available to you at no extra cost.', 'priceveil-for-woocommerce' ) . '</p>';
		echo '</details>';
		echo '</div>';
		echo '<div class="qg-up-suite-band">';
		echo '<h3>' . esc_html__( 'One shop, one back office, one key', 'priceveil-for-woocommerce' ) . '</h3>';
		/* translators: %s: yearly price of the Store Suite. */
		echo '<p>' . sprintf( esc_html__( 'Six plugins that already know your WooCommerce data, for %s a year.', 'priceveil-for-woocommerce' ), esc_html( '$299' ) ) . '</p>';
		echo '<p class="qg-up-suite-cta">';
		echo '<a class="qg-up-suite-btn" href="' . esc_url( $suite_url ) . '" target="_blank" rel="noopener">' . esc_html__( 'Get the Store Suite', 'priceveil-for-woocommerce' ) . '</a>';
		echo '</p>';
		echo '</div>';
		echo '</section>';
		echo '</div>';
	}

	/**
	 * Coverage / health panel — honest about protected vs out-of-scope surfaces.
	 */
	private function render_health(): void {
		echo '<div class="qg-grid qg-health">';

		echo '<section class="qg-card qg-card--ok"><header class="qg-card-head"><h2>' . esc_html__( 'Protected automatically', 'priceveil-for-woocommerce' ) . '</h2></header>';
		echo '<ul class="qg-list qg-list--ok">';
		foreach ( Scanner::covered_surfaces() as $note ) {
			echo '<li>' . esc_html( $note ) . '</li>';
		}
		echo '</ul></section>';

		echo '<section class="qg-card qg-card--warn"><header class="qg-card-head"><h2>' . esc_html__( 'Check manually', 'priceveil-for-woocommerce' ) . '</h2></header>';
		echo '<ul class="qg-list qg-list--warn">';
		foreach ( array_merge( Scanner::out_of_scope(), Cache::edge_notes() ) as $note ) {
			echo '<li>' . esc_html( $note ) . '</li>';
		}
		echo '</ul>';

		$detected = ThirdpartySchema::detect();
		if ( $detected ) {
			echo '<p class="qg-detected"><strong>' . esc_html__( 'Detected SEO / schema plugins:', 'priceveil-for-woocommerce' ) . '</strong> ' . esc_html( implode( ', ', $detected ) ) . '</p>';
		}
		echo '<p class="qg-cli-tip"><code>wp priceveil selftest</code> — ' . esc_html__( 're-verifies every server-reachable surface after each WooCommerce update and fails loudly on any leak.', 'priceveil-for-woocommerce' ) . '</p>';
		echo '</section>';

		echo '</div>';
	}

	/**
	 * A toggle-switch row.
	 *
	 * @param string $key     Settings key.
	 * @param bool   $checked Current value.
	 * @param string $label   Row label.
	 * @param string $desc    Description line.
	 */
	private function row_switch( string $key, bool $checked, string $label, string $desc ): void {
		$id = 'qg-' . str_replace( '_', '-', $key );
		echo '<div class="qg-row"><div class="qg-row-main">';
		echo '<label class="qg-row-label" for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>';
		if ( '' !== $desc ) {
			echo '<p class="qg-row-desc">' . esc_html( $desc ) . '</p>';
		}
		echo '</div><div class="qg-row-ctl">';
		echo '<span class="qg-switch"><input type="checkbox" id="' . esc_attr( $id ) . '" name="qg[' . esc_attr( $key ) . ']" value="1"' . checked( $checked, true, false ) . '>';
		echo '<label class="qg-switch-track" for="' . esc_attr( $id ) . '" aria-hidden="true"></label></span>';
		echo '</div></div>';
	}

	/**
	 * A text/email input row.
	 *
	 * @param string $key   Settings key.
	 * @param string $value Current value.
	 * @param string $label Row label.
	 * @param string $desc  Description line.
	 * @param string $type  Input type (text|email).
	 */
	private function row_input( string $key, string $value, string $label, string $desc, string $type = 'text' ): void {
		$id = 'qg-' . str_replace( '_', '-', $key );
		echo '<div class="qg-row"><div class="qg-row-main">';
		echo '<label class="qg-row-label" for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>';
		if ( '' !== $desc ) {
			echo '<p class="qg-row-desc">' . esc_html( $desc ) . '</p>';
		}
		echo '</div><div class="qg-row-ctl">';
		echo '<input type="' . esc_attr( $type ) . '" id="' . esc_attr( $id ) . '" name="qg[' . esc_attr( $key ) . ']" value="' . esc_attr( $value ) . '">';
		echo '</div></div>';
	}
}
