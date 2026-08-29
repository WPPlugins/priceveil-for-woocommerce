<?php
/**
 * Notice hygiene on OUR OWN admin screens only. Third-party plugins spam
 * admin_notices on every wp-admin page — including our branded PriceVeil
 * screens — which clutters the header band and buries our own messages. On
 * our pages (and nowhere else) we strip THIRD-PARTY notices while preserving
 * WordPress core notices (update nags, critical warnings) and our own, so the
 * screen stays clean without hiding anything the site owner truly needs.
 *
 * Scoped strictly to our pages via the ?page prefix, and filterable off — this
 * is the widely-accepted "clean settings screen" pattern (WooCommerce, Yoast,
 * Elementor all do it), never a global notice blocker.
 *
 * @package ErenLabs\PriceVeil
 */

namespace ErenLabs\PriceVeil\Admin;

use ErenLabs\PriceVeil\Vendor\Hakki\WooCore\Core;

defined( 'ABSPATH' ) || exit;

final class Notices {

	/** @var Core */
	private $core;

	public function __construct( Core $core ) {
		$this->core = $core;
		// current_screen catches notices registered up to admin_init; in_admin_header
		// is a second sweep for anything hooked later — both run BEFORE the notice
		// actions are output in wp-admin/admin-header.php.
		add_action( 'current_screen', array( $this, 'clean' ), 999 );
		add_action( 'in_admin_header', array( $this, 'clean' ), 0 );
	}

	/**
	 * Are we on a PriceVeil admin screen?
	 */
	private function on_our_screen(): bool {
		// Read-only view routing on capability-gated pages: sanitize, no nonce.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return '' !== $page && 0 === strpos( $page, $this->core->slug() );
	}

	/**
	 * Strip third-party notice callbacks from the notice hooks on our screens.
	 */
	public function clean(): void {
		if ( ! $this->on_our_screen() ) {
			return;
		}
		/**
		 * Allow power users to keep every notice on PriceVeil screens.
		 *
		 * @param bool $suppress Whether to strip third-party notices (default true).
		 */
		if ( ! apply_filters( $this->core->id( 'suppress_admin_notices' ), true ) ) {
			return;
		}

		foreach ( array( 'admin_notices', 'all_admin_notices', 'user_admin_notices' ) as $hook ) {
			$this->strip_third_party( $hook );
		}
	}

	/**
	 * Remove callbacks on $hook whose source file is neither WordPress core nor
	 * this plugin. Unknown-origin callbacks are LEFT IN PLACE (we never hide
	 * something we cannot classify).
	 *
	 * @param string $hook Notice action name.
	 */
	private function strip_third_party( string $hook ): void {
		global $wp_filter;
		if ( empty( $wp_filter[ $hook ] ) || ! isset( $wp_filter[ $hook ]->callbacks ) ) {
			return;
		}

		$own = wp_normalize_path( dirname( $this->core->file() ) );

		// Snapshot first — removing during iteration mutates the array.
		$to_remove = array();
		foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$file = $this->callback_file( $callback['function'] ?? null );
				if ( '' === $file ) {
					continue; // Unknown origin — keep it.
				}
				$file = wp_normalize_path( $file );
				if ( false !== strpos( $file, '/wp-admin/' ) || false !== strpos( $file, '/wp-includes/' ) ) {
					continue; // WordPress core — keep it.
				}
				if ( false !== strpos( $file, $own ) ) {
					continue; // Ours — keep it.
				}
				$to_remove[] = array( $callback['function'], $priority );
			}
		}

		foreach ( $to_remove as $item ) {
			remove_action( $hook, $item[0], $item[1] );
		}
	}

	/**
	 * Best-effort source file of a hook callback via reflection.
	 *
	 * @param mixed $callback The registered callback.
	 * @return string Absolute file path, or '' when undeterminable.
	 */
	private function callback_file( $callback ): string {
		try {
			if ( $callback instanceof \Closure ) {
				$ref = new \ReflectionFunction( $callback );
			} elseif ( is_string( $callback ) && false === strpos( $callback, '::' ) && function_exists( $callback ) ) {
				$ref = new \ReflectionFunction( $callback );
			} elseif ( is_string( $callback ) && false !== strpos( $callback, '::' ) ) {
				list( $class, $method ) = explode( '::', $callback, 2 );
				$ref                    = new \ReflectionMethod( $class, $method );
			} elseif ( is_array( $callback ) && 2 === count( $callback ) ) {
				$ref = new \ReflectionMethod( is_object( $callback[0] ) ? get_class( $callback[0] ) : $callback[0], $callback[1] );
			} elseif ( is_object( $callback ) && method_exists( $callback, '__invoke' ) ) {
				$ref = new \ReflectionMethod( $callback, '__invoke' );
			} else {
				return '';
			}
			return (string) $ref->getFileName();
		} catch ( \Throwable $e ) {
			return '';
		}
	}
}
