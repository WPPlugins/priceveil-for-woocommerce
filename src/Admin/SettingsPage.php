<?php
/**
 * Admin settings screen (WooCommerce submenu). One page: the switches every
 * merchant needs, plus a coverage/health panel that is honest about what is and
 * is not protected. State changes go through admin-post with nonce + capability;
 * the page itself is read-only routing.
 *
 * @package ErenLabs\PriceVeil
 */

namespace ErenLabs\PriceVeil\Admin;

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
		if ( ! $this->core->can( 'pro' ) ) {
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

		$raw = isset( $_POST['qg'] ) && is_array( $_POST['qg'] ) ? wp_unslash( $_POST['qg'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Settings::save() whitelist-sanitizes every key.
		$this->settings->save( $raw );

		wp_safe_redirect( add_query_arg( 'updated', '1', $this->page_url() ) );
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
		if ( ! current_user_can( $this->cap() ) ) {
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
		echo '<section class="qg-up-suite">';
		echo '<h2>' . esc_html__( 'Eren Labs Store Suite', 'priceveil-for-woocommerce' ) . '</h2>';
		echo '<p class="qg-up-suite-sub">' . esc_html__( 'One licence, the whole back office. Every Eren Labs plugin — counting, purchasing, the till, variations, categories and quotes — activated by a single key.', 'priceveil-for-woocommerce' ) . '</p>';
		echo '<ul class="qg-up-suite-grid">';
		echo '<li class="qg-up-suite-item">';
		echo '<strong>Stocktake</strong>';
		echo '<span>' . esc_html__( 'Stock counts that reconcile, with a full audit trail.', 'priceveil-for-woocommerce' ) . '</span>';
		echo '</li>';
		echo '<li class="qg-up-suite-item">';
		echo '<strong>PurchaseDesk</strong>';
		echo '<span>' . esc_html__( 'Purchase orders, supplier prices and goods receipts.', 'priceveil-for-woocommerce' ) . '</span>';
		echo '</li>';
		echo '<li class="qg-up-suite-item">';
		echo '<strong>Retail POS</strong>';
		echo '<span>' . esc_html__( 'Sell at the counter, on the same stock and orders.', 'priceveil-for-woocommerce' ) . '</span>';
		echo '</li>';
		echo '<li class="qg-up-suite-item">';
		echo '<strong>Quick Variable Products</strong>';
		echo '<span>' . esc_html__( 'Build and bulk-edit variations in seconds.', 'priceveil-for-woocommerce' ) . '</span>';
		echo '</li>';
		echo '<li class="qg-up-suite-item">';
		echo '<strong>Smart Categories</strong>';
		echo '<span>' . esc_html__( 'Categories that assign themselves by your rules.', 'priceveil-for-woocommerce' ) . '</span>';
		echo '</li>';
		echo '<li class="qg-up-suite-item is-mine">';
		echo '<strong>PriceVeil</strong>';
		echo '<span class="qg-up-suite-have">' . esc_html__( 'You have this', 'priceveil-for-woocommerce' ) . '</span>';
		echo '<span>' . esc_html__( 'Hide prices and take quote requests instead.', 'priceveil-for-woocommerce' ) . '</span>';
		echo '</li>';
		echo '</ul>';
		echo '<p class="qg-up-suite-price">' . esc_html__( '$299 a year for all six, instead of $444 bought separately.', 'priceveil-for-woocommerce' ) . '</p>';
		echo '<p class="qg-up-suite-cta"><a class="qg-up-up-cta" href="' . esc_url( $suite_url ) . '" target="_blank" rel="noopener">' . esc_html__( 'Get the Store Suite', 'priceveil-for-woocommerce' ) . '</a></p>';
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
