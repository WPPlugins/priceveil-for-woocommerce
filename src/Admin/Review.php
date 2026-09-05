<?php
/**
 * Review engine: asks for a WordPress.org review only when the plugin has
 * demonstrably worked for this shop — real quote requests arrived through it,
 * over enough days of use. Shown only on the plugin's own screen, fully
 * dismissible (guideline 11 friendly).
 *
 * The test is always BEHAVIOUR, never a question. We do not ask "are you happy?"
 * and route the unhappy answer away from the review page: that is review gating,
 * it is what gets a listing pulled, and it is not what this does. Anyone can
 * review at any time; this only decides who is worth interrupting.
 *
 * @package ErenLabs\PriceVeil
 */

namespace ErenLabs\PriceVeil\Admin;

use ErenLabs\PriceVeil\Quote\QuoteOrder;
use ErenLabs\PriceVeil\Vendor\Hakki\WooCore\Core;

defined( 'ABSPATH' ) || exit;

final class Review {

	/** @var Core */
	private $core;

	public function __construct( Core $core ) {
		$this->core = $core;

		add_action( 'admin_notices', array( $this, 'maybe_render' ) );
		add_action( 'admin_init', array( $this, 'handle_action' ) );
	}

	private function cap(): string {
		return current_user_can( $this->core->id( 'manage' ) ) ? $this->core->id( 'manage' ) : 'manage_woocommerce';
	}

	/** Option holding { status, snooze_until }. */
	private function option(): string {
		return $this->core->id( 'review' );
	}

	/** Option holding the moment this shop started using the plugin. */
	public function stamp_option(): string {
		return $this->core->id( 'activated_at' );
	}

	/**
	 * Current notice state.
	 *
	 * @return array{status:string,snooze_until:int}
	 */
	private function state(): array {
		$state = get_option( $this->option(), array() );

		return array(
			'status'       => isset( $state['status'] ) ? (string) $state['status'] : 'pending',
			'snooze_until' => isset( $state['snooze_until'] ) ? (int) $state['snooze_until'] : 0,
		);
	}

	/** Whether WooCommerce keeps orders in its own tables on this site. */
	private function hpos(): bool {
		return class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& method_exists( '\Automattic\WooCommerce\Utilities\OrderUtil', 'custom_orders_table_usage_is_enabled' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}

	/**
	 * How many quote requests this shop has received through the plugin.
	 *
	 * Every order born as a quote carries the marker, and it survives the quote
	 * becoming a paid order — so this is the plainest statement of value: the
	 * number of times a hidden price turned into an enquiry instead of a dead
	 * end. Counted straight from the meta table so a shop with thousands of
	 * orders pays for one indexed lookup, not a WC_Order_Query.
	 */
	public function requests(): int {
		global $wpdb;

		if ( $this->hpos() ) {
			$table = $wpdb->prefix . 'wc_orders_meta';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- count over WooCommerce's own meta table.
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE meta_key = %s AND meta_value = %s", QuoteOrder::META_IS_QUOTE, 'yes' ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- count over order meta on legacy storage.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s", QuoteOrder::META_IS_QUOTE, 'yes' ) );
	}

	/**
	 * When this shop started using the plugin.
	 *
	 * New installs are stamped on activation. An install that predates this
	 * engine has no stamp, and starting its clock today would punish the shops
	 * that have used the plugin longest — so the first quote request they ever
	 * received is used instead, and only a shop with no history starts from now.
	 */
	public function started_at(): int {
		$stamp = (int) get_option( $this->stamp_option(), 0 );
		if ( $stamp > 0 ) {
			return $stamp;
		}

		global $wpdb;
		if ( $this->hpos() ) {
			$orders = $wpdb->prefix . 'wc_orders';
			$meta   = $wpdb->prefix . 'wc_orders_meta';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one-off backfill.
			$first = $wpdb->get_var( $wpdb->prepare( "SELECT MIN( o.date_created_gmt ) FROM {$orders} o INNER JOIN {$meta} m ON m.order_id = o.id AND m.meta_key = %s AND m.meta_value = %s", QuoteOrder::META_IS_QUOTE, 'yes' ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one-off backfill.
			$first = $wpdb->get_var( $wpdb->prepare( "SELECT MIN( p.post_date_gmt ) FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s AND m.meta_value = %s", QuoteOrder::META_IS_QUOTE, 'yes' ) );
		}

		// A zero date is what an empty table answers with; it must not become 1970.
		$stamp = ( $first && '0000-00-00 00:00:00' !== $first ) ? (int) strtotime( (string) $first . ' UTC' ) : time();
		if ( $stamp <= 0 ) {
			$stamp = time();
		}

		update_option( $this->stamp_option(), $stamp, false );

		return $stamp;
	}

	/** Whether the ask should be shown right now. */
	public function should_show(): bool {
		$state = $this->state();
		if ( 'pending' !== $state['status'] ) {
			return false;
		}
		if ( $state['snooze_until'] > time() ) {
			return false;
		}

		$started = $this->started_at();
		/**
		 * Filter the minimum days of use before asking for a review.
		 *
		 * @param int $days Default 7.
		 */
		$min_days = (int) apply_filters( $this->core->id( 'review_min_days' ), 7 );
		if ( ! $started || ( time() - $started ) < $min_days * DAY_IN_SECONDS ) {
			return false;
		}

		/**
		 * Filter how many quote requests count as "it worked for me".
		 *
		 * Three, not twenty: this counts inbound CUSTOMER enquiries, which are
		 * far rarer than the machine-generated numbers a bulk tool produces. A
		 * catalogue store that has fielded three real requests has its answer.
		 *
		 * @param int $requests Default 3.
		 */
		return $this->requests() >= (int) apply_filters( $this->core->id( 'review_min_requests' ), 3 );
	}

	/** Render the ask — only on the plugin's own screen. */
	public function maybe_render(): void {
		// The menu slug, not the screen id: the screen id is built from the
		// TRANSLATED menu title, so it changes with the site language.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen check.
		if ( $this->core->slug() !== $page ) {
			return;
		}
		if ( ! current_user_can( $this->cap() ) || ! $this->should_show() ) {
			return;
		}

		$requests = $this->requests();
		$url      = static function ( $action ) {
			return wp_nonce_url( add_query_arg( 'priceveil_review', $action ), 'priceveil_review' );
		};
		// Deliberately NOT using the .notice class: several hosts and plugins hide
		// all .notice elements globally; a self-styled banner survives them.
		?>
		<div class="qg-review-notice" style="display:flex;align-items:center;gap:14px;padding:12px 16px;margin:12px 20px 8px 2px;background:#fff;border:1px solid #dcdcde;border-left:4px solid #2271b1;border-radius:4px;box-shadow:0 1px 2px rgba(0,0,0,.05);">
			<span style="font-size:26px;line-height:1;">💬</span>
			<div style="flex:1;">
				<p style="margin:0 0 2px;font-weight:600;">
					<?php
					printf(
						/* translators: %d: number of quote requests received */
						esc_html__( 'PriceVeil has brought you %d quote requests.', 'priceveil-for-woocommerce' ),
						(int) $requests
					);
					?>
				</p>
				<p style="margin:0;color:#50575e;">
					<?php esc_html_e( 'If those enquiries are worth having, a quick review on WordPress.org would help us a lot. Thank you!', 'priceveil-for-woocommerce' ); ?>
				</p>
			</div>
			<a class="button button-primary" target="_blank" rel="noopener" href="<?php echo esc_url( $url( 'done' ) ); ?>" onclick="window.open('https://wordpress.org/support/plugin/priceveil-for-woocommerce/reviews/#new-post','_blank');">
				<?php esc_html_e( '⭐ Leave a review', 'priceveil-for-woocommerce' ); ?>
			</a>
			<a class="button" href="<?php echo esc_url( $url( 'later' ) ); ?>"><?php esc_html_e( 'Maybe later', 'priceveil-for-woocommerce' ); ?></a>
			<a href="<?php echo esc_url( $url( 'never' ) ); ?>" style="color:#757575;text-decoration:none;"><?php esc_html_e( 'Don’t ask again', 'priceveil-for-woocommerce' ); ?></a>
		</div>
		<?php
	}

	/** Persist the user's choice (done / later / never) and clean the URL. */
	public function handle_action(): void {
		if ( ! isset( $_GET['priceveil_review'] ) || ! current_user_can( $this->cap() ) ) {
			return;
		}
		check_admin_referer( 'priceveil_review' );

		$action = sanitize_key( wp_unslash( $_GET['priceveil_review'] ) );
		$state  = $this->state();

		if ( 'done' === $action || 'never' === $action ) {
			$state['status'] = ( 'done' === $action ) ? 'done' : 'never';
		} elseif ( 'later' === $action ) {
			/**
			 * Filter the snooze duration in days for "maybe later".
			 *
			 * @param int $days Default 14.
			 */
			$state['snooze_until'] = time() + (int) apply_filters( $this->core->id( 'review_snooze_days' ), 14 ) * DAY_IN_SECONDS;
		} else {
			return;
		}

		update_option( $this->option(), $state, false );
		wp_safe_redirect( remove_query_arg( array( 'priceveil_review', '_wpnonce' ) ) );
		exit;
	}
}
