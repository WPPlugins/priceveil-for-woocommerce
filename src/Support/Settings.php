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
		return array(
			'hide_enabled'    => true,
			'hide_for'        => 'everyone',
			'catalog_enabled' => true,
			'hidden_label'    => __( 'Price on request', 'priceveil-for-woocommerce' ),
			'button_label'    => __( 'Request a quote', 'priceveil-for-woocommerce' ),
			'quote_button'    => true,
			'notify_email'    => get_option( 'admin_email' ),
		);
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
			self::$cache[ $key ] = wp_parse_args( is_array( $stored ) ? $stored : array(), $this->defaults() );
		}
		return self::$cache[ $key ];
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
		unset( self::$cache[ $this->core->id( self::OPTION ) ] );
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

		$email = isset( $raw['notify_email'] ) ? sanitize_email( (string) $raw['notify_email'] ) : '';

		return array(
			'hide_enabled'    => ! empty( $raw['hide_enabled'] ),
			'hide_for'        => $hide_for,
			'catalog_enabled' => ! empty( $raw['catalog_enabled'] ),
			'hidden_label'    => $this->text( $raw, 'hidden_label', $defaults['hidden_label'] ),
			'button_label'    => $this->text( $raw, 'button_label', $defaults['button_label'] ),
			'quote_button'    => ! empty( $raw['quote_button'] ),
			'notify_email'    => is_email( $email ) ? $email : $defaults['notify_email'],
		);
	}

	/**
	 * Sanitized single-line text with a non-empty fallback.
	 *
	 * @param array<string,mixed> $raw      Raw values.
	 * @param string              $key      Key to read.
	 * @param string              $fallback Used when the value is empty.
	 */
	private function text( array $raw, string $key, string $fallback ): string {
		$value = isset( $raw[ $key ] ) ? sanitize_text_field( (string) $raw[ $key ] ) : '';
		return '' !== $value ? $value : $fallback;
	}
}
