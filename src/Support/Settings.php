<?php
/**
 * Typed settings store. One slug-scoped option array (autoloaded: the Gate reads
 * it on every front-end request), sanitized on the way in, defaulted on the way
 * out. Every key an engine or the admin screen touches is declared here — the
 * uninstall prefix-delete stays complete because the key goes through Core::id().
 *
 * @package ErenLabs\PriceVeil
 */

namespace ErenLabs\PriceVeil\Support;

use ErenLabs\PriceVeil\Vendor\Hakki\WooCore\Core;

defined( 'ABSPATH' ) || exit;

final class Settings {

	public const OPTION = 'settings';

	/** Audience values accepted by the 'hide_for' setting (free tier). */
	public const AUDIENCES = array( 'everyone', 'guests' );

	/**
	 * The two labels a shopper reads, and the English source of their default.
	 * A label equal to its default is not stored at all (see label()).
	 */
	private const LABELS = array(
		'hidden_label' => 'Price on request',
		'button_label' => 'Request a quote',
	);

	/** @var Core */
	private $core;

	/**
	 * Per-request cache, keyed by option id so it is SHARED across instances:
	 * a save() in one instance (admin handler, smoke suite) is immediately
	 * visible to the Gate the engines hold.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private static $cache = array();

	/**
	 * The validated defaults, kept for the request and keyed by the two
	 * translated labels they contain (see defaults()).
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private static $defaults_memo = array();

	/**
	 * The merged settings, kept the same way: option id => labels key => array.
	 *
	 * @var array<string,array<string,array<string,mixed>>>
	 */
	private static $all_memo = array();

	public function __construct( Core $core ) {
		$this->core = $core;
	}

	/**
	 * Defaults for a fresh install. Hiding starts ON — the merchant installed a
	 * price-hiding plugin; making them flip a switch first is a support ticket.
	 *
	 * @return array<string,mixed>
	 */
	public function defaults(): array {
		// Built once per request for each pair of translated labels. The gate asks
		// for a setting several hundred times while a shop page is drawn, and
		// every one of those used to assemble this array, run the filter below
		// and validate its answer again — three times over.
		//
		// The key is the translations themselves, not the locale: the quote page
		// swaps this plugin's catalogue for the customer's language without
		// switching WordPress's locale, and the labels have to follow that too.
		$hidden = __( 'Price on request', 'priceveil-for-woocommerce' );
		$button = __( 'Request a quote', 'priceveil-for-woocommerce' );
		$memo   = $hidden . "\0" . $button;
		if ( isset( self::$defaults_memo[ $memo ] ) ) {
			return self::$defaults_memo[ $memo ];
		}
		self::$defaults_memo[ $memo ] = $this->build_defaults( $hidden, $button );
		return self::$defaults_memo[ $memo ];
	}

	/**
	 * @param string $hidden The translated "Price on request".
	 * @param string $button The translated "Request a quote".
	 * @return array<string,mixed>
	 */
	private function build_defaults( string $hidden, string $button ): array {
		$defaults = array(
			'hide_enabled'    => true,
			'hide_for'        => 'everyone',
			'catalog_enabled' => true,
			'hidden_label'    => $hidden,
			'button_label'    => $button,
			'quote_button'    => true,
			'notify_email'    => get_option( 'admin_email' ),
		);

		/**
		 * The values a shop starts with, and falls back to for a setting it has
		 * never saved. A product that bundles PriceVeil and switches hiding on
		 * from a setup step of its own starts with it off here.
		 *
		 * Unknown keys are ignored and a value of the wrong kind falls back to
		 * the one above, so a filter can change a default but not break one.
		 *
		 * Asked once per request for each language the labels are read in, so
		 * hook it before the first setting is read (on load, as a host does).
		 *
		 * @param array<string,mixed> $defaults The plugin's own defaults.
		 */
		$filtered = apply_filters( 'priceveil_settings_defaults', $defaults );
		if ( ! is_array( $filtered ) ) {
			return $defaults;
		}
		foreach ( array( 'hide_enabled', 'catalog_enabled', 'quote_button' ) as $switch ) {
			if ( array_key_exists( $switch, $filtered ) ) {
				$defaults[ $switch ] = (bool) $filtered[ $switch ];
			}
		}
		if ( isset( $filtered['hide_for'] ) && in_array( $filtered['hide_for'], self::AUDIENCES, true ) ) {
			$defaults['hide_for'] = $filtered['hide_for'];
		}
		foreach ( array_keys( self::LABELS ) as $label ) {
			if ( isset( $filtered[ $label ] ) && is_string( $filtered[ $label ] ) && '' !== trim( $filtered[ $label ] ) ) {
				$defaults[ $label ] = sanitize_text_field( $filtered[ $label ] );
			}
		}
		if ( isset( $filtered['notify_email'] ) && is_string( $filtered['notify_email'] ) && is_email( $filtered['notify_email'] ) ) {
			$defaults['notify_email'] = $filtered['notify_email'];
		}
		return $defaults;
	}

	/**
	 * Full settings array, defaults filled in.
	 *
	 * @return array<string,mixed>
	 */
	public function all(): array {
		$key = $this->core->id( self::OPTION );
		if ( ! isset( self::$cache[ $key ] ) ) {
			$stored              = get_option( $key, array() );
			self::$cache[ $key ] = is_array( $stored ) ? $stored : array();
		}
		// Merged once for each language the labels are read in, not once for the
		// request: the two labels among the defaults are translations, and a
		// request can change language part-way (a quote mail written in the
		// customer's language from an admin screen in another).
		$defaults = $this->defaults();
		$memo     = $defaults['hidden_label'] . "\0" . $defaults['button_label'];
		if ( isset( self::$all_memo[ $key ][ $memo ] ) ) {
			return self::$all_memo[ $key ][ $memo ];
		}
		$all = wp_parse_args( self::$cache[ $key ], $defaults );
		foreach ( array_keys( self::LABELS ) as $label ) {
			if ( $this->is_default_label( $label, (string) $all[ $label ] ) ) {
				$all[ $label ] = $defaults[ $label ];
			}
		}
		self::$all_memo[ $key ][ $memo ] = $all;
		return $all;
	}

	/**
	 * Is this the untouched default of a label, in any of the forms it can
	 * reach us in: nothing stored, the English source, or the translation of
	 * the language being read right now?
	 *
	 * The default used to be written into the settings row at activation, in
	 * whatever language that request happened to be in — and the plugin's
	 * catalogue is not loaded yet when a plugin is activated, so that language
	 * was English. A Turkish or German shop then showed "Price on request" on
	 * its storefront until somebody retyped the label, and went on doing so
	 * after changing the site language. An untouched default is a TRANSLATION,
	 * to be made when it is read; only a label the merchant wrote is data.
	 *
	 * @param string $label Settings key of the label.
	 * @param string $value Stored or typed value.
	 */
	private function is_default_label( string $label, string $value ): bool {
		$value = trim( $value );
		if ( '' === $value || self::LABELS[ $label ] === $value ) {
			return true;
		}
		// The default of THIS request: the translation, or whatever a host put in
		// its place (priceveil_settings_defaults).
		return (string) $this->defaults()[ $label ] === $value;
	}

	/**
	 * Drop the per-request copy of the stored settings, for code that wrote
	 * the option row itself rather than through save().
	 */
	public static function forget(): void {
		self::$cache         = array();
		self::$defaults_memo = array();
		self::$all_memo      = array();
	}

	/**
	 * One setting, defaulted.
	 *
	 * @param string $key Settings key.
	 * @return mixed
	 */
	public function get( string $key ) {
		$all = $this->all();
		return $all[ $key ] ?? null;
	}

	/**
	 * Sanitize + persist a raw settings payload (admin form input).
	 *
	 * @param array<string,mixed> $raw Unsanitized key => value map.
	 * @return array<string,mixed> The sanitized array that was stored.
	 */
	public function save( array $raw ): array {
		$clean = $this->sanitize( $raw );
		// Autoload on purpose: the Gate consults these on every storefront request.
		update_option( $this->core->id( self::OPTION ), $clean, true );
		unset( self::$cache[ $this->core->id( self::OPTION ) ], self::$all_memo[ $this->core->id( self::OPTION ) ] );
		/**
		 * Fires after the PriceVeil settings are saved (cache purge hooks here).
		 *
		 * @param array $clean The sanitized settings.
		 */
		do_action( $this->core->id( 'settings_saved' ), $clean );
		return $clean;
	}

	/**
	 * Seed defaults on activation without clobbering an existing install.
	 */
	public function seed_defaults(): void {
		if ( false === get_option( $this->core->id( self::OPTION ), false ) ) {
			update_option( $this->core->id( self::OPTION ), $this->sanitize( $this->defaults() ), true );
			unset( self::$cache[ $this->core->id( self::OPTION ) ], self::$all_memo[ $this->core->id( self::OPTION ) ] );
		}
	}

	/**
	 * Whitelist-sanitize a settings payload. Unknown keys are dropped.
	 *
	 * @param array<string,mixed> $raw Raw values.
	 * @return array<string,mixed>
	 */
	public function sanitize( array $raw ): array {
		$defaults = $this->defaults();

		$hide_for = isset( $raw['hide_for'] ) ? sanitize_key( (string) $raw['hide_for'] ) : $defaults['hide_for'];
		if ( ! in_array( $hide_for, self::AUDIENCES, true ) ) {
			$hide_for = $defaults['hide_for'];
		}

		return array(
			'hide_enabled'    => ! empty( $raw['hide_enabled'] ),
			'hide_for'        => $hide_for,
			'catalog_enabled' => ! empty( $raw['catalog_enabled'] ),
			'hidden_label'    => $this->label( $raw, 'hidden_label' ),
			'button_label'    => $this->label( $raw, 'button_label' ),
			'quote_button'    => ! empty( $raw['quote_button'] ),
			'notify_email'    => $this->email( $raw, (string) $defaults['notify_email'] ),
		);
	}

	/**
	 * Whether a typed notification address would be refused: something was
	 * typed, and it is not an email address. The screen asks before it saves,
	 * so it can say so instead of reporting a save that changed the address to
	 * a different one behind the merchant's back.
	 *
	 * @param mixed $typed Raw field value.
	 */
	public static function refuses_email( $typed ): bool {
		$typed = is_scalar( $typed ) ? trim( (string) $typed ) : '';
		return '' !== $typed && ! is_email( sanitize_email( $typed ) );
	}

	/**
	 * The notification address to store: the typed one when it is an address,
	 * the default when the field was emptied, and — when what was typed is not
	 * an address — the one already stored, unchanged.
	 *
	 * @param array<string,mixed> $raw      Raw values.
	 * @param string              $fallback The default address.
	 */
	private function email( array $raw, string $fallback ): string {
		$typed = isset( $raw['notify_email'] ) && is_scalar( $raw['notify_email'] ) ? trim( (string) $raw['notify_email'] ) : '';
		$email = sanitize_email( $typed );
		if ( is_email( $email ) ) {
			return $email;
		}
		if ( '' === $typed ) {
			return $fallback;
		}
		$stored = get_option( $this->core->id( self::OPTION ), array() );
		$kept   = is_array( $stored ) && isset( $stored['notify_email'] ) ? (string) $stored['notify_email'] : '';
		return is_email( $kept ) ? $kept : $fallback;
	}

	/**
	 * A label to store: the merchant's own wording, or '' for the untouched
	 * default (see is_default_label()).
	 *
	 * @param array<string,mixed> $raw Raw values.
	 * @param string              $key Label key.
	 */
	private function label( array $raw, string $key ): string {
		$value = isset( $raw[ $key ] ) && is_scalar( $raw[ $key ] ) ? sanitize_text_field( (string) $raw[ $key ] ) : '';
		return $this->is_default_label( $key, $value ) ? '' : $value;
	}
}
