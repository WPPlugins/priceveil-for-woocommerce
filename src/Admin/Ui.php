<?php
/**
 * Shared admin UI primitives: the branded page header (mark + title + nav +
 * status chips) and the inline-SVG brand mark with its wp_kses allow-list.
 * Free code — the Pro screen reuses it; free never references Pro.
 *
 * @package ErenLabs\PriceVeil
 */

namespace ErenLabs\PriceVeil\Admin;

use ErenLabs\PriceVeil\Vendor\Hakki\WooCore\Core;

defined( 'ABSPATH' ) || exit;

final class Ui {

	/**
	 * The PriceVeil brand mark (shield + tag) as inline SVG.
	 */
	public static function mark(): string {
		return '<svg class="qg-mark" viewBox="0 0 24 24" fill="none" aria-hidden="true">'
			. '<path d="M12 2 4 5v6c0 5 3.4 9.3 8 11 4.6-1.7 8-6 8-11V5l-8-3Z" fill="currentColor" opacity="0.25"/>'
			. '<path d="M12 4.2 6 6.4v4.7c0 3.8 2.5 7.2 6 8.7 3.5-1.5 6-4.9 6-8.7V6.4l-6-2.2Z" fill="currentColor"/>'
			. '<path d="M9.2 12.4 11 14.2l4-4" stroke="#fff" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/>'
			. '</svg>';
	}

	/**
	 * wp_kses allow-list matching mark()'s markup exactly.
	 *
	 * @return array<string,array<string,bool>>
	 */
	public static function svg_allowed(): array {
		return array(
			'svg'  => array(
				'class'       => true,
				'viewbox'     => true,
				'fill'        => true,
				'aria-hidden' => true,
			),
			'path' => array(
				'd'               => true,
				'fill'            => true,
				'opacity'         => true,
				'stroke'          => true,
				'stroke-width'    => true,
				'stroke-linecap'  => true,
				'stroke-linejoin' => true,
			),
		);
	}

	/**
	 * Branded header band: mark, title, version, status chips, section nav.
	 *
	 * @param Core                        $core   Plugin core.
	 * @param string                      $active Active nav key (settings|requests|groups|targeting|fields|automation|help|upgrade).
	 * @param array<int,array{0:string,1:bool}> $chips Status chips: [label, on].
	 */
	public static function header( Core $core, string $active, array $chips = array() ): void {
		$slug = $core->slug();
		$page = static function ( string $suffix ) use ( $slug ) {
			return admin_url( 'admin.php?page=' . $slug . $suffix );
		};
		$nav  = array(
			'settings' => array( __( 'Settings', 'priceveil-for-woocommerce' ), $page( '' ) ),
		);
		if ( $core->can( 'pro' ) ) {
			// Each Pro area is its own first-class tab (no umbrella "Pro" page).
			$nav['requests']   = array( __( 'Requests', 'priceveil-for-woocommerce' ), $page( '-requests' ) );
			$nav['groups']     = array( __( 'Groups', 'priceveil-for-woocommerce' ), $page( '-groups' ) );
			$nav['targeting']  = array( __( 'Targeting', 'priceveil-for-woocommerce' ), $page( '-targeting' ) );
			$nav['fields']     = array( __( 'Fields', 'priceveil-for-woocommerce' ), $page( '-fields' ) );
			$nav['automation'] = array( __( 'Automation', 'priceveil-for-woocommerce' ), $page( '-automation' ) );
		}
		$nav['help'] = array( __( 'Help & FAQ', 'priceveil-for-woocommerce' ), $page( '-help' ) );
		if ( ! $core->can( 'pro' ) ) {
			$nav['upgrade'] = array( __( 'Upgrade', 'priceveil-for-woocommerce' ), $page( '-upgrade' ) );
		}

		echo '<div class="qg-head">';
		echo '<div class="qg-head-brand">' . wp_kses( self::mark(), self::svg_allowed() );
		echo '<div class="qg-head-titles"><h1>' . esc_html__( 'PriceVeil', 'priceveil-for-woocommerce' ) . '</h1>';
		echo '<span class="qg-head-sub">' . esc_html__( 'Hide Prices & Request a Quote', 'priceveil-for-woocommerce' ) . ' <span class="qg-head-ver">v' . esc_html( $core->version() ) . '</span></span>';
		echo '</div></div>';

		if ( $chips ) {
			echo '<div class="qg-head-chips">';
			foreach ( $chips as $chip ) {
				echo '<span class="qg-chip ' . ( $chip[1] ? 'qg-chip--on' : 'qg-chip--off' ) . '">' . esc_html( $chip[0] ) . '</span>';
			}
			echo '</div>';
		}

		echo '<nav class="qg-head-nav">';
		foreach ( $nav as $key => $item ) {
			$class = 'qg-head-link' . ( $key === $active ? ' is-active' : '' ) . ( 'upgrade' === $key ? ' qg-head-link--up' : '' );
			echo '<a class="' . esc_attr( $class ) . '" href="' . esc_url( $item[1] ) . '">' . esc_html( $item[0] ) . '</a>';
		}
		echo '</nav>';

		// Per-user language switcher: show THIS plugin in the chosen language
		// (Automatic = follow the site). Posts to SettingsPage::maybe_set_locale().
		if ( function_exists( 'priceveil_available_locales' ) ) {
			$qg_pref = function_exists( 'priceveil_user_locale_pref' ) ? priceveil_user_locale_pref() : 'auto';
			echo '<form class="qg-head-lang" method="post" action="">';
			wp_nonce_field( 'priceveil_set_locale', 'priceveil_locale_nonce' );
			echo '<span class="dashicons dashicons-translation qg-head-lang__ic" aria-hidden="true"></span>';
			echo '<label for="qg-head-locale" class="screen-reader-text">' . esc_html__( 'Show this plugin in', 'priceveil-for-woocommerce' ) . '</label>';
			echo '<select id="qg-head-locale" name="priceveil_locale">';
			foreach ( priceveil_available_locales() as $qg_loc => $qg_label ) {
				echo '<option value="' . esc_attr( $qg_loc ) . '"' . selected( $qg_pref, $qg_loc, false ) . '>' . esc_html( $qg_label ) . '</option>';
			}
			echo '</select>';
			echo '<button type="submit" name="priceveil_set_locale" value="1" class="button qg-head-lang__go">' . esc_html__( 'Set', 'priceveil-for-woocommerce' ) . '</button>';
			echo '</form>';
		}

		echo '</div>';

		// WordPress relocates every other plugin's, the theme's and core's admin
		// notices to just after this marker. Without it they land after the first
		// <h1> instead -- which is INSIDE this branded header, where they were
		// measured overlapping the plugin's own version line at 375px wide.
		// Stocktake and Quick Variable Products already print it, with the same
		// reason written next to it; this header never did. The notices stay
		// visible, they simply sit below the header rather than on top of it.
		echo '<hr class="wp-header-end">';
	}
}
