<?php
/**
 * Hide-decision gate. The single place every engine asks "should I hide for this
 * request?" — one audience-aware answer instead of ten copies of the same check.
 * Pro rule targeting (roles / categories / per-product) later extends this class;
 * the engines never need to change.
 *
 * @package ErenLabs\PriceVeil
 */

namespace ErenLabs\PriceVeil\Support;

use ErenLabs\PriceVeil\Vendor\Hakki\WooCore\Core;

defined( 'ABSPATH' ) || exit;

final class Gate {

	/** @var Core */
	private $core;

	/** @var Settings */
	private $settings;

	public function __construct( Core $core, Settings $settings ) {
		$this->core     = $core;
		$this->settings = $settings;
	}

	/** Slug-scoped identifier passthrough (engines hook option-change events). */
	public function id( string $suffix ): string {
		return $this->core->id( $suffix );
	}

	public function hide_enabled(): bool {
		return (bool) $this->settings->get( 'hide_enabled' );
	}

	public function catalog_enabled(): bool {
		return (bool) $this->settings->get( 'catalog_enabled' );
	}

	public function quote_button_enabled(): bool {
		return (bool) $this->settings->get( 'quote_button' );
	}

	/**
	 * Does hiding apply to the CURRENT visitor? Master switch + audience.
	 * Works identically for page loads, admin-ajax, REST and GraphQL requests
	 * (cookie auth resolves the user in all of them).
	 */
	public function active_for_visitor(): bool {
		if ( ! $this->hide_enabled() ) {
			return false;
		}
		if ( 'guests' === $this->settings->get( 'hide_for' ) && is_user_logged_in() ) {
			return false;
		}
		/**
		 * Final say on whether prices are hidden for this request — Pro rule
		 * targeting (roles, categories, per-product) hooks here.
		 *
		 * @param bool $active Whether hiding applies to the current visitor.
		 */
		return (bool) apply_filters( $this->core->id( 'active' ), true );
	}

	/** Hide on the front end / front-AJAX — never inside wp-admin screens. */
	public function front_active(): bool {
		return $this->active_for_visitor() && ! ( is_admin() && ! wp_doing_ajax() );
	}

	/**
	 * Hide on machine-readable surfaces (Store API, legacy REST, GraphQL).
	 * No is_admin() carve-out: those endpoints are never wp-admin screens.
	 */
	public function api_active(): bool {
		return $this->active_for_visitor();
	}

	/** Catalog mode (buying disabled) — active wherever hiding is. */
	public function catalog_active(): bool {
		return $this->active_for_visitor() && $this->catalog_enabled();
	}

	/**
	 * Per-product hide decision (engines pass the product they are rendering).
	 * Default: every product follows the global switch. Rule targeting
	 * (categories / products) narrows this via the slug-scoped filter.
	 *
	 * @param int $product_id Product (or variation parent) being decided.
	 */
	public function hides_product( int $product_id ): bool {
		/**
		 * Whether this specific product's price is hidden (global gate already passed).
		 *
		 * @param bool $hidden     Default true.
		 * @param int  $product_id Product ID.
		 */
		return (bool) apply_filters( $this->core->id( 'hide_product' ), true, $product_id );
	}

	/** The plain-text placeholder shown where a price used to be. */
	public function hidden_label(): string {
		return (string) apply_filters( $this->core->id( 'hidden_price_label' ), (string) $this->settings->get( 'hidden_label' ) );
	}

	/** The placeholder wrapped for HTML surfaces (price_html and friends). */
	public function hidden_label_html(): string {
		return '<span class="qg-price-hidden">' . esc_html( $this->hidden_label() ) . '</span>';
	}

	public function quote_button_label(): string {
		return (string) apply_filters( $this->core->id( 'quote_button_label' ), (string) $this->settings->get( 'button_label' ) );
	}

	public function notify_email(): string {
		$email = (string) $this->settings->get( 'notify_email' );
		return is_email( $email ) ? $email : (string) get_option( 'admin_email' );
	}
}
