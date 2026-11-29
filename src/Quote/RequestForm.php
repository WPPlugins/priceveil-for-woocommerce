<?php
/**
 * Front-end quote request flow: the form on the product page (auto-injected +
 * shortcode), and the secured AJAX submit that turns it into a quote order.
 *
 * Abuse controls on the public endpoint: nonce, honeypot (silent drop), and a
 * per-IP rate limit — a public form without them is a spam funnel.
 *
 * @package ErenLabs\PriceVeil
 */

namespace ErenLabs\PriceVeil\Quote;

use ErenLabs\PriceVeil\Support\Gate;
use ErenLabs\PriceVeil\Support\Mailer;
use ErenLabs\PriceVeil\Vendor\Hakki\WooCore\Core;

defined( 'ABSPATH' ) || exit;

final class RequestForm {

	/** Longest customer name a request may carry (the field's own maxlength). */
	public const MAX_NAME = 200;

	/** Longest customer message (the field's own maxlength). */
	public const MAX_MESSAGE = 2000;

	/** @var Core */
	private $core;

	/** @var Gate */
	private $gate;

	public function __construct( Core $core, Gate $gate ) {
		$this->core = $core;
		$this->gate = $gate;

		add_action( 'woocommerce_single_product_summary', array( $this, 'render_product_form' ), 35 );
		add_shortcode( 'priceveil_form', array( $this, 'shortcode' ) );

		$action = $this->core->id( 'submit_quote' );
		add_action( 'wp_ajax_' . $action, array( $this, 'ajax_submit' ) );
		add_action( 'wp_ajax_nopriv_' . $action, array( $this, 'ajax_submit' ) );

		// Registered here, in the constructor, so it governs BOTH ends: the nonce
		// minted into the form and the one checked on the way back — including
		// the Pro basket, which submits under the same action.
		add_filter( 'nonce_life', array( $this, 'quote_nonce_life' ), 10, 2 );

		add_action( 'wp_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'init', array( $this, 'register_block' ) );
	}

	/**
	 * Give the quote nonce a life that outlasts the page cache carrying it.
	 *
	 * The form lives on a product page — the most aggressively cached page a shop
	 * has, and this plugin's own help text sells that as the point ("a cached page
	 * never contained a price in the first place"). Baking a nonce into that HTML
	 * puts a 12–24 hour token inside a document the cache is told to keep far
	 * longer: measured on a stock LiteSpeed install, a public TTL of 604800
	 * seconds against nonce_life 86400. So for six days out of seven the page a
	 * shopper is served carries a dead nonce, every submission is refused, and the
	 * refusal tells them to reload — which serves the same cached page and the
	 * same dead nonce. The advice cannot work, and the free plugin's only
	 * conversion path is shut without a line in any log.
	 *
	 * Widening the window is the fix, NOT dropping the check. A forged value and
	 * an absent one are refused exactly as before, so the public endpoint keeps
	 * the guarantee it was built with; what changes is only how long a rendered
	 * form stays usable. Since WP 6.4 nonce_life is handed the action, so this
	 * reaches the quote nonce alone — every other nonce on the site keeps core's
	 * day.
	 *
	 * @param int    $life   Lifetime in seconds.
	 * @param string $action Nonce action being created or verified.
	 * @return int
	 */
	public function quote_nonce_life( $life, $action = '' ) {
		if ( $this->core->nonce_action( 'quote' ) !== $action ) {
			return $life;
		}

		/**
		 * How long a rendered quote form stays submittable.
		 *
		 * Two weeks clears the week-long public TTL that full-page caches ship
		 * with. Raise it on a shop that caches for longer than that.
		 *
		 * @param int $life Lifetime in seconds.
		 */
		return (int) apply_filters( $this->core->id( 'quote_nonce_life' ), 2 * WEEK_IN_SECONDS );
	}

	/**
	 * Gutenberg block (third placement layer besides the hook and shortcode):
	 * server-rendered through the same shortcode pipeline.
	 */
	public function register_block(): void {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}
		$handle = $this->core->slug() . '-block';
		wp_register_script(
			$handle,
			plugin_dir_url( $this->core->file() ) . 'assets/block.js',
			array( 'wp-blocks', 'wp-element', 'wp-components', 'wp-block-editor', 'wp-i18n' ),
			$this->core->version(),
			true
		);
		// block.js speaks through wp.i18n; without this the editor strings stay
		// English even where the language pack translates them.
		wp_set_script_translations( $handle, 'priceveil-for-woocommerce' );
		register_block_type(
			'priceveil/request-form',
			array(
				'api_version'     => 2,
				'title'           => __( 'PriceVeil Quote Form', 'priceveil-for-woocommerce' ),
				'editor_script'   => $handle,
				'attributes'      => array(
					'productId' => array(
						'type'    => 'number',
						'default' => 0,
					),
				),
				'render_callback' => array( $this, 'render_block' ),
			)
		);
	}

	/**
	 * @param array $attributes Block attributes.
	 */
	public function render_block( $attributes ): string {
		return $this->shortcode( array( 'product_id' => absint( $attributes['productId'] ?? 0 ) ) );
	}

	/**
	 * Front assets only where the form can appear (product pages / shortcode posts).
	 */
	public function assets(): void {
		if ( ! $this->should_render() ) {
			return;
		}
		$post = get_post();
		if ( is_product() || ( $post instanceof \WP_Post && ( has_shortcode( (string) $post->post_content, 'priceveil_form' ) || has_block( 'priceveil/request-form', $post ) ) ) ) {
			$this->enqueue_front();
		}
	}

	/**
	 * The form's script + style. Called from assets() so they load in the head
	 * where the form is predictable, and again from the renderer itself: the
	 * block on a landing page, or the shortcode in a widget or a block-theme
	 * template, is invisible to the post-content test above. That form used to
	 * render its "Request a quote" button with no script behind it, so clicking
	 * it did nothing. Enqueueing twice is a no-op.
	 */
	private function enqueue_front(): void {
		$assets = $this->core->assets();
		$assets->style( 'front', 'assets/front.css' );
		$assets->script( 'front', 'assets/front.js' );
	}

	/**
	 * Whether the quote form is available to the current visitor at all.
	 */
	private function should_render(): bool {
		return $this->gate->front_active() && $this->gate->quote_button_enabled();
	}

	/**
	 * Whether the form belongs on THIS product.
	 *
	 * should_render() answers only the global questions. Targeting can narrow
	 * hiding to a few categories or products, and every price-hiding engine
	 * narrows itself with Gate::hides_product() — this did not, so a product
	 * targeting excluded showed its price, its add-to-cart button, and a
	 * "Request a quote" button beside them. Offering to quote for something the
	 * customer can simply buy reads as a broken shop.
	 *
	 * @param int $product_id Product being rendered or submitted.
	 */
	private function should_render_for( int $product_id ): bool {
		return $this->should_render() && $this->gate->hides_product( $product_id );
	}

	/**
	 * Auto-inject the form on the single product page (below the summary, where
	 * the add-to-cart block used to be while catalog mode is on).
	 */
	public function render_product_form(): void {
		if ( ! $this->should_render() ) {
			return;
		}
		$product = wc_get_product( get_the_ID() );
		if ( ! $product || ! $this->should_render_for( (int) $product->get_id() ) ) {
			return;
		}
		echo wp_kses( $this->form_html( $product->get_id() ), $this->allowed_form_tags() );
	}

	/**
	 * `[priceveil_form product_id="123"]` — for landing pages and custom layouts.
	 *
	 * @param array|string $atts Shortcode attributes.
	 * @return string
	 */
	public function shortcode( $atts ): string {
		if ( ! $this->should_render() ) {
			return '';
		}
		$atts       = shortcode_atts( array( 'product_id' => 0 ), (array) $atts, 'priceveil_form' );
		$product_id = absint( $atts['product_id'] );
		if ( ! $product_id && is_product() ) {
			$product_id = (int) get_the_ID();
		}
		if ( ! $product_id || ! wc_get_product( $product_id ) ) {
			return '';
		}
		if ( ! $this->should_render_for( $product_id ) ) {
			return '';
		}
		$this->enqueue_front();
		return wp_kses( $this->form_html( $product_id ), $this->allowed_form_tags() );
	}

	/**
	 * The form markup. Values are escaped here; the callers run the result
	 * through wp_kses with the matching allow-list as a second belt.
	 *
	 * @param int $product_id Product being quoted.
	 */
	private function form_html( int $product_id ): string {
		$user    = wp_get_current_user();
		$name    = $user->exists() ? trim( $user->first_name . ' ' . $user->last_name ) : '';
		$email   = $user->exists() ? $user->user_email : '';
		$pid     = esc_attr( (string) $product_id );
		$product = wc_get_product( $product_id );
		$pname   = $product ? $product->get_name() : '';
		$title   = $this->gate->quote_button_label();

		$fields  = '<p class="qg-field"><label for="qg-name-' . $pid . '">' . esc_html__( 'Your name', 'priceveil-for-woocommerce' ) . '</label>';
		$fields .= '<input type="text" id="qg-name-' . $pid . '" name="qg_name" value="' . esc_attr( $name ) . '" required maxlength="' . esc_attr( (string) self::MAX_NAME ) . '" autocomplete="name"></p>';
		$fields .= '<p class="qg-field"><label for="qg-email-' . $pid . '">' . esc_html__( 'Email address', 'priceveil-for-woocommerce' ) . '</label>';
		$fields .= '<input type="email" id="qg-email-' . $pid . '" name="qg_email" value="' . esc_attr( $email ) . '" required maxlength="200" autocomplete="email"></p>';
		$fields .= '<p class="qg-field qg-field--qty"><label for="qg-qty-' . $pid . '">' . esc_html__( 'Quantity', 'priceveil-for-woocommerce' ) . '</label>';
		$fields .= '<input type="number" id="qg-qty-' . $pid . '" name="qg_quantity" value="1" min="1" max="' . esc_attr( (string) QuoteOrder::MAX_QUANTITY ) . '" step="1" required></p>';

		// A variable product is quoted by variation, so the form asks which one.
		// Always part of the form itself: the theme's own variations form is gone
		// in catalog mode and absent wherever the form is placed by shortcode or
		// block, and a request that depended on it would have nowhere to get the
		// answer from. Where that form IS on the page, the script copies the
		// choice already made there into these fields.
		if ( $product instanceof \WC_Product ) {
			$fields .= self::variation_selects( $product, 'qg-attr-' . $pid, 'qg_attributes' );
		}

		/**
		 * Extra form fields appended after the built-in ones (before the
		 * full-width message). Filters receive pre-escaped markup and must return
		 * pre-escaped markup (the result still passes the wp_kses allow-list).
		 *
		 * @param string $extra      Additional fields markup.
		 * @param int    $product_id Product being quoted.
		 */
		$fields .= (string) apply_filters( $this->core->id( 'quote_form_fields' ), '', $product_id );

		$fields .= '<p class="qg-field qg-field--full"><label for="qg-message-' . $pid . '">' . esc_html__( 'Message (optional)', 'priceveil-for-woocommerce' ) . '</label>';
		$fields .= '<textarea id="qg-message-' . $pid . '" name="qg_message" rows="4" maxlength="' . esc_attr( (string) self::MAX_MESSAGE ) . '"></textarea></p>';

		// Honeypot: hidden from humans by CSS + aria-hidden; bots fill it in.
		$honeypot = '<p class="qg-hp" aria-hidden="true"><label>' . esc_html__( 'Leave this field empty', 'priceveil-for-woocommerce' ) . '<input type="text" name="qg_hp" value="" tabindex="-1" autocomplete="off"></label></p>';

		return '<div class="qg-quote-wrap">'
			. '<button type="button" class="button qg-quote-button qg-quote-toggle" aria-haspopup="dialog" aria-expanded="false">' . esc_html( $title ) . '</button>'
			. '<div class="qg-modal" hidden>'
			. '<div class="qg-modal__backdrop" data-qg-close></div>'
			. '<div class="qg-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="qg-modal-title-' . $pid . '">'
			. '<button type="button" class="qg-modal__close" data-qg-close aria-label="' . esc_attr__( 'Close', 'priceveil-for-woocommerce' ) . '">&times;</button>'
			. '<h2 class="qg-modal__title" id="qg-modal-title-' . $pid . '">' . esc_html( $title ) . '</h2>'
			. ( '' !== $pname ? '<p class="qg-modal__sub">' . esc_html( $pname ) . '</p>' : '' )
			. '<form class="qg-quote-form" method="post" action="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '">'
			. '<input type="hidden" name="action" value="' . esc_attr( $this->core->id( 'submit_quote' ) ) . '">'
			. '<input type="hidden" name="qg_nonce" value="' . esc_attr( wp_create_nonce( $this->core->nonce_action( 'quote' ) ) ) . '">'
			. '<input type="hidden" name="qg_product_id" value="' . $pid . '">'
			. '<div class="qg-fieldgrid">' . $fields . '</div>'
			. $honeypot
			. '<p class="qg-actions"><button type="submit" class="button alt qg-quote-submit">' . esc_html__( 'Send request', 'priceveil-for-woocommerce' ) . '</button></p>'
			. '<p class="qg-feedback" role="status" aria-live="polite"></p>'
			. '</form></div></div></div>';
	}

	/**
	 * The "which one?" fields of a variable product: one select per attribute
	 * its variations differ in. Empty for every other product type.
	 *
	 * @param \WC_Product $product     Product being quoted.
	 * @param string      $id_prefix   Prefix of the fields' id attributes.
	 * @param string      $name_prefix Request array the choices are posted in.
	 * @return string Escaped markup.
	 */
	public static function variation_selects( \WC_Product $product, string $id_prefix, string $name_prefix ): string {
		$out = '';
		$n   = 0;
		foreach ( QuoteOrder::variation_choices( $product ) as $key => $choice ) {
			$id   = esc_attr( $id_prefix . '-' . ( ++$n ) );
			$out .= '<p class="qg-field qg-field--attr"><label for="' . $id . '">' . esc_html( $choice['label'] ) . '</label>';
			$out .= '<select id="' . $id . '" name="' . esc_attr( $name_prefix . '[' . $key . ']' ) . '" data-qg-attribute="' . esc_attr( $key ) . '" required>';
			$out .= '<option value="">' . esc_html__( 'Choose an option', 'priceveil-for-woocommerce' ) . '</option>';
			foreach ( $choice['options'] as $value => $label ) {
				$out .= '<option value="' . esc_attr( (string) $value ) . '">' . esc_html( $label ) . '</option>';
			}
			$out .= '</select></p>';
		}
		return $out;
	}

	/**
	 * wp_kses allow-list matching form_html()'s markup exactly.
	 *
	 * @return array<string,array<string,bool>>
	 */
	private function allowed_form_tags(): array {
		$input = array(
			'type'         => true,
			'id'           => true,
			'name'         => true,
			'value'        => true,
			'required'     => true,
			'maxlength'    => true,
			'min'          => true,
			'max'          => true,
			'step'         => true,
			'autocomplete' => true,
			'tabindex'     => true,
			'pattern'      => true,
			'inputmode'    => true,
		);
		return array(
			'div'      => array(
				'class'           => true,
				'id'              => true,
				'hidden'          => true,
				'role'            => true,
				'aria-modal'      => true,
				'aria-labelledby' => true,
				'data-qg-close'   => true,
			),
			'form'     => array(
				'class'  => true,
				'method' => true,
				'action' => true,
				'hidden' => true,
			),
			'h2'       => array(
				'class' => true,
				'id'    => true,
			),
			'p'        => array(
				'class'       => true,
				'role'        => true,
				'aria-live'   => true,
				'aria-hidden' => true,
			),
			'label'    => array( 'for' => true ),
			'input'    => $input,
			'select'   => array(
				'id'                => true,
				'name'              => true,
				'required'          => true,
				'data-qg-attribute' => true,
			),
			'option'   => array(
				'value'    => true,
				'selected' => true,
			),
			'textarea' => array(
				'id'        => true,
				'name'      => true,
				'rows'      => true,
				'maxlength' => true,
				'required'  => true,
			),
			'button'   => array(
				'type'          => true,
				'class'         => true,
				'aria-expanded' => true,
				'aria-haspopup' => true,
				'aria-label'    => true,
				'data-qg-close' => true,
			),
		);
	}

	/**
	 * Public AJAX endpoint: nonce -> honeypot -> rate limit -> validate -> create.
	 */
	public function ajax_submit(): void {
		if ( ! $this->should_render() ) {
			wp_send_json_error( array( 'message' => __( 'Quote requests are currently disabled.', 'priceveil-for-woocommerce' ) ), 403 );
		}

		if ( false === check_ajax_referer( $this->core->nonce_action( 'quote' ), 'qg_nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed — please reload the page and try again.', 'priceveil-for-woocommerce' ) ), 403 );
		}

		// Honeypot: filled means bot. Report success so the bot learns nothing.
		if ( '' !== $this->post_field( 'qg_hp' ) ) {
			wp_send_json_success( array( 'message' => $this->success_message() ) );
		}

		if ( $this->rate_limited() ) {
			wp_send_json_error( array( 'message' => __( 'Too many requests — please try again in a few minutes.', 'priceveil-for-woocommerce' ) ), 429 );
		}

		// The button is gone for these products, but a form posted from a stale
		// page — or by hand — must be refused too: a screen check is not a
		// permission check.
		$qg_product_id = absint( $this->post_field( 'qg_product_id' ) );
		if ( $qg_product_id && ! $this->should_render_for( $qg_product_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Quote requests are not available for this product.', 'priceveil-for-woocommerce' ) ), 403 );
		}

		$qg_data = array(
			'product_id' => $qg_product_id,
			'attributes' => $this->post_attributes(),
			'name'       => $this->post_field( 'qg_name' ),
			'email'      => $this->post_field( 'qg_email' ),
			'message'    => $this->post_field( 'qg_message', true ),
		);
		// As typed: what is not a whole number in range is refused where the
		// order is built, instead of "-5" quietly becoming 5 and "abc" 1. A form
		// that sends no quantity at all asks for one.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
		if ( isset( $_POST['qg_quantity'] ) ) {
			$qg_data['quantity'] = $this->post_field( 'qg_quantity' );
		}
		$result = $this->process( $qg_data );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}

		// Counted only now. The limit is on requests SENT: counting every attempt
		// locked a customer out for ten minutes after five typing mistakes, with
		// nothing created and nothing to show for it.
		$this->count_submission();

		wp_send_json_success( array( 'message' => $this->success_message() ) );
	}

	/**
	 * Validate + create the quote order + notify the merchant. Kept separate from
	 * the JSON envelope so the live smoke suite can exercise it directly.
	 *
	 * @param array $data Raw (unsanitized values are sanitized in QuoteOrder).
	 * @return array|\WP_Error
	 */
	public function process( array $data ) {
		$name  = sanitize_text_field( (string) ( $data['name'] ?? '' ) );
		$email = sanitize_email( (string) ( $data['email'] ?? '' ) );

		if ( '' === $name ) {
			return new \WP_Error( 'qg_name_required', __( 'Please enter your name.', 'priceveil-for-woocommerce' ) );
		}
		// The form's maxlength is advice to a browser; this endpoint is public.
		// The name is printed in the greeting of a mail sent to whatever address
		// the same request names, so an unbounded one is free text delivered to a
		// stranger under the shop's own letterhead.
		if ( mb_strlen( $name ) > self::MAX_NAME ) {
			return new \WP_Error(
				'qg_name_too_long',
				/* translators: %d: number of characters */
				sprintf( __( 'Your name is too long — please use at most %d characters.', 'priceveil-for-woocommerce' ), self::MAX_NAME )
			);
		}
		if ( ! is_email( $email ) ) {
			return new \WP_Error( 'qg_email_invalid', __( 'Please enter a valid email address.', 'priceveil-for-woocommerce' ) );
		}
		if ( mb_strlen( (string) ( $data['message'] ?? '' ) ) > self::MAX_MESSAGE ) {
			return new \WP_Error(
				'qg_message_too_long',
				/* translators: %d: number of characters */
				sprintf( __( 'Your message is too long — please use at most %d characters.', 'priceveil-for-woocommerce' ), self::MAX_MESSAGE )
			);
		}

		/**
		 * Extra validation before the order is created (extra form fields hook
		 * here). Return a WP_Error to reject the request.
		 *
		 * @param \WP_Error|null $error Null to proceed.
		 * @param array          $data  The raw request data.
		 */
		$error = apply_filters( $this->core->id( 'quote_validate' ), null, $data );
		if ( is_wp_error( $error ) ) {
			return $error;
		}

		/**
		 * The item rows this request quotes. A multi-product quote list can
		 * replace the single product the form was rendered for.
		 *
		 * @param array $items Rows of {product_id, quantity, attributes}.
		 * @param array $data  The raw request data.
		 */
		$items = (array) apply_filters(
			$this->core->id( 'quote_request_items' ),
			array(
				array(
					'product_id' => absint( $data['product_id'] ?? 0 ),
					// Validated where the order is built (QuoteOrder::create_quote),
					// the one place every row passes through.
					'quantity'   => $data['quantity'] ?? 1,
					'attributes' => isset( $data['attributes'] ) && is_array( $data['attributes'] ) ? $data['attributes'] : array(),
				),
			),
			$data
		);

		$result = QuoteOrder::create_quote(
			array(
				'items'   => $items,
				'name'    => $name,
				'email'   => $email,
				'message' => sanitize_textarea_field( (string) ( $data['message'] ?? '' ) ),
			)
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		/**
		 * Fires after a quote request order was created from the public form.
		 * (Extra form fields hook here to persist their sanitized values.)
		 *
		 * @param int   $order_id The created order.
		 * @param array $data     The raw request data.
		 */
		do_action( $this->core->id( 'quote_created' ), (int) $result['order_id'], $data );

		$this->notify_merchant( (int) $result['order_id'], $name, $email );
		$this->confirm_customer( (int) $result['order_id'], $name, $email );

		return $result;
	}

	/**
	 * Confirmation email to the customer with their quote-tracking link (the
	 * order-received URL — secured by the WooCommerce order key, so it works
	 * for guests and shows the request without prices until a quote is sent).
	 *
	 * @param int    $order_id Created quote order.
	 * @param string $name     Customer name.
	 * @param string $email    Customer email.
	 */
	private function confirm_customer( int $order_id, string $name, string $email ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! is_email( $email ) ) {
			return;
		}
		// Already answered (e.g. auto-quoted the moment it arrived): the priced
		// quote email supersedes the plain confirmation — don't send both.
		if ( ! $order->has_status( QuoteOrder::STATUS ) ) {
			return;
		}

		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );

		$rows = array();
		foreach ( $order->get_items() as $item ) {
			$rows[] = array( esc_html( $item->get_name() ), esc_html( '× ' . $item->get_quantity() ) );
		}

		$subject = sprintf(
			/* translators: 1: site name, 2: order number */
			__( '[%1$s] We received your quote request #%2$s', 'priceveil-for-woocommerce' ),
			$site,
			$order->get_order_number()
		);

		/* translators: %s: customer name */
		$body  = '<p>' . esc_html( sprintf( __( 'Hi %s,', 'priceveil-for-woocommerce' ), $name ) ) . '</p>';
		$body .= '<p>' . esc_html__( 'Thank you — your quote request has been received. We will get back to you with prices shortly.', 'priceveil-for-woocommerce' ) . '</p>';
		$body .= Mailer::table( $rows, __( 'Requested products', 'priceveil-for-woocommerce' ) );
		$body .= Mailer::button( $order->get_checkout_order_received_url(), __( 'Follow your request', 'priceveil-for-woocommerce' ) );
		$body .= '<p>' . esc_html( $order->get_checkout_order_received_url() ) . '</p>';

		Mailer::send(
			$email,
			$subject,
			__( 'We received your request', 'priceveil-for-woocommerce' ),
			$body
		);
	}

	/**
	 * Plain-text notification to the shop owner. Reply-To is the customer, so
	 * answering the quote is one click.
	 *
	 * @param int    $order_id Created quote order.
	 * @param string $name     Customer name.
	 * @param string $email    Customer email.
	 */
	private function notify_merchant( int $order_id, string $name, string $email ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		$rows = array();
		foreach ( $order->get_items() as $item ) {
			$rows[] = array( esc_html( $item->get_name() ), esc_html( '× ' . $item->get_quantity() ) );
		}

		$subject = sprintf(
			/* translators: 1: site name, 2: order number */
			__( '[%1$s] New quote request #%2$s', 'priceveil-for-woocommerce' ),
			wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			$order->get_order_number()
		);

		$body  = '<p>' . esc_html__( 'A new quote request has arrived.', 'priceveil-for-woocommerce' ) . '</p>';
		$body .= Mailer::table( $rows, __( 'Products', 'priceveil-for-woocommerce' ) );
		/* translators: %s: customer name */
		$body .= '<p>' . esc_html( sprintf( __( 'Name: %s', 'priceveil-for-woocommerce' ), $name ) ) . '<br>';
		/* translators: %s: customer email */
		$body .= esc_html( sprintf( __( 'Email: %s', 'priceveil-for-woocommerce' ), $email ) ) . '</p>';
		$note  = (string) $order->get_customer_note();
		if ( '' !== $note ) {
			/* translators: %s: customer message */
			$body .= '<p>' . nl2br( esc_html( sprintf( __( 'Message: %s', 'priceveil-for-woocommerce' ), $note ) ) ) . '</p>';
		}
		/**
		 * Extra lines for the merchant notification (extra form fields hook here).
		 *
		 * @param string    $extra Additional plain-text lines.
		 * @param \WC_Order $order The quote order.
		 */
		$extra = (string) apply_filters( $this->core->id( 'quote_email_body_extra' ), '', $order );
		if ( '' !== $extra ) {
			$body .= '<p>' . nl2br( esc_html( $extra ) ) . '</p>';
		}
		/**
		 * Where the notification's button takes the merchant, and what it says.
		 *
		 * @param array{url:string,label:string} $action Default: the order, "Review the request".
		 * @param \WC_Order                      $order  The quote order.
		 */
		$action = (array) apply_filters(
			$this->core->id( 'quote_email_action' ),
			array(
				'url'   => $order->get_edit_order_url(),
				// Names what the button does in THIS build. It used to promise
				// "Review & send a quote" from a screen that has no send.
				'label' => __( 'Review the request', 'priceveil-for-woocommerce' ),
			),
			$order
		);
		if ( ! empty( $action['url'] ) && ! empty( $action['label'] ) ) {
			$body .= Mailer::button( (string) $action['url'], (string) $action['label'] );
		}

		Mailer::send(
			$this->gate->notify_email(),
			$subject,
			__( 'New quote request', 'priceveil-for-woocommerce' ),
			$body,
			array( 'Reply-To: ' . $name . ' <' . $email . '>' )
		);
	}

	/**
	 * The transient that counts this visitor's sent requests, or '' when the
	 * request carries no address to count against.
	 */
	private function rate_key(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return '' === $ip ? '' : $this->core->id( 'rl_' . md5( $ip ) );
	}

	/**
	 * Sliding per-IP window: max N sent requests per period (filterable).
	 * Reads only; count_submission() does the counting, once a request exists.
	 */
	private function rate_limited(): bool {
		$key = $this->rate_key();
		if ( '' === $key ) {
			return false;
		}

		/**
		 * Max quote submissions per IP per window (default 5 per 10 minutes).
		 *
		 * @param int $limit Submission cap.
		 */
		$limit = (int) apply_filters( $this->core->id( 'rate_limit' ), 5 );
		return (int) get_transient( $key ) >= $limit;
	}

	/** Count one request that was actually created. */
	private function count_submission(): void {
		$key = $this->rate_key();
		if ( '' !== $key ) {
			set_transient( $key, (int) get_transient( $key ) + 1, 10 * MINUTE_IN_SECONDS );
		}
	}

	/**
	 * The posted variation choices: request key => value. Each value is compared
	 * with the product's own options before use and is itself never used
	 * (QuoteOrder::resolve_variation()).
	 *
	 * @return array<string,string>
	 */
	private function post_attributes(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in ajax_submit() before any field is read.
		if ( ! isset( $_POST['qg_attributes'] ) || ! is_array( $_POST['qg_attributes'] ) ) {
			return array();
		}
		// wp_kses_post(), not sanitize_text_field() or sanitize_title(): an option
		// has to arrive as the customer chose it. sanitize_text_field() strips the
		// percent-encoded octets that ARE the slug of a term in a non-Latin
		// script, and sanitize_title() makes "A+" and "A++" the same value.
		// Anything that is not a plain value is dropped before it gets there.
		$posted = array_map( 'wp_kses_post', array_filter( wp_unslash( $_POST['qg_attributes'] ), 'is_scalar' ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		return QuoteOrder::clean_choices( $posted );
	}

	/**
	 * Sanitized POST field (nonce is verified before any of these are read).
	 *
	 * @param string $key       POST key.
	 * @param bool   $multiline Preserve newlines (textarea).
	 */
	private function post_field( string $key, bool $multiline = false ): string {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in ajax_submit() before any field is read.
		if ( ! isset( $_POST[ $key ] ) ) {
			return '';
		}
		// Sanitize inline (at the point of access) so the value is never handled raw.
		$value = $multiline
			? sanitize_textarea_field( wp_unslash( $_POST[ $key ] ) )
			: sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		return $value;
	}

	private function success_message(): string {
		return (string) apply_filters(
			$this->core->id( 'quote_success_message' ),
			__( 'Thank you! Your quote request has been sent — we will get back to you shortly.', 'priceveil-for-woocommerce' )
		);
	}
}
