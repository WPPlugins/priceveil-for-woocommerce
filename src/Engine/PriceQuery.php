<?php
/**
 * Price as a QUESTION — the other half of hiding a price.
 *
 * Blanking the number on every surface is not enough while a visitor can still
 * ask the catalogue about it. "?min_price=40" answers yes or no for every
 * product in the list, "?orderby=price" ranks them, and both work without any
 * filter widget on the page: the product archive, the Store API and the filter
 * blocks all read the same request parameters. A dozen such requests bisect a
 * hidden price to the cent.
 *
 * What is done about it depends on how much is hidden from the visitor who is
 * asking (Gate::hidden_scope()):
 *
 *  - NOTHING is hidden from them (prices are on show, a whitelisted role, a
 *    rule that names no product): this engine does not exist.
 *
 *  - EVERYTHING is hidden (no targeting, or a rule that leaves no product
 *    priced): price can neither filter nor order what they are shown. The
 *    request parameters are dropped before a product query reads them, "sort by
 *    price" stops being an ordering and is not offered, and the price filter is
 *    given no range to draw.
 *
 *  - PART of the catalogue is hidden (targeting by category or product): the
 *    shop keeps its price filter and its price sorting, and they work over the
 *    products whose price the visitor can see. A hidden product takes no part:
 *    it is left out of every result that was filtered or sorted by price, and
 *    of the range the filter draws. It cannot be located between two visible
 *    prices, because it is never placed among them.
 *
 * The merchant's own API (wc/v3 and older, wc-analytics) is the exception to the third case: a
 * caller who is refused prices there is refused the price questions outright.
 *
 * @package ErenLabs\PriceVeil
 */

namespace ErenLabs\PriceVeil\Engine;

use ErenLabs\PriceVeil\Support\Gate;

defined( 'ABSPATH' ) || exit;

final class PriceQuery {

	/** Request parameters and query variables that filter a product list by price. */
	private const FILTER_VARS = array( 'min_price', 'max_price' );

	/** Blocks whose server-rendered output states the catalogue's price range. */
	private const RANGE_BLOCKS = array( 'woocommerce/product-filter-price', 'woocommerce/price-filter' );

	/** @var Gate */
	private $gate;

	/**
	 * Query variable that marks a product query "priced products only": set on
	 * the queries this engine starts itself, and on the ones whose result
	 * WooCommerce caches for every visitor alike.
	 *
	 * @var string
	 */
	private $visible_var;

	/**
	 * One entry per REST request being served: whether it is the shop's own
	 * staff or tools on wc/v3 or wc/v2, who keep their prices and therefore keep
	 * asking by price (Gate::legacy_rest_active()).
	 *
	 * @var bool[]
	 */
	private static $staff_rest = array();

	/**
	 * One entry per REST request being served: whether it asks the Store API for
	 * the catalogue's price range while part of the catalogue is hidden, and is
	 * therefore answered over the priced products alone.
	 *
	 * @var bool[]
	 */
	private static $visible_rest = array();

	/** @var bool The classic price filter widget's range is being computed over the priced products alone. */
	private static $widget_visible = false;

	/** @var array<string,bool> Scope hash => whether any product is left priced. */
	private static $visible_memo = array();

	/** @var array<string,int[]> Scope hash => term_taxonomy ids of its categories and their sub-categories. */
	private static $tt_memo = array();

	/** @var array<string,int[]> Grouped products that hold a hidden product, per scope. */
	private static $group_memo = array();

	/** @var bool The "is any product left priced?" query is running. */
	private static $probing = false;

	public function __construct( Gate $gate ) {
		$this->gate        = $gate;
		$this->visible_var = $gate->id( 'visible_only' );

		add_filter( 'rest_request_before_callbacks', array( $this, 'before_rest' ), 9, 3 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'after_rest' ), 9999 );

		// Twice on purpose: first, before WooCommerce reads the request for its
		// own product query, and last, after everything else has had its say on
		// the query that is about to run.
		add_action( 'pre_get_posts', array( $this, 'strip_query' ), 0 );
		add_action( 'pre_get_posts', array( $this, 'strip_query' ), PHP_INT_MAX );
		add_filter( 'posts_where', array( $this, 'leave_hidden_out' ), 9999, 2 );

		add_filter( 'woocommerce_get_catalog_ordering_args', array( $this, 'ordering_args' ), 9999, 2 );
		add_filter( 'woocommerce_default_catalog_orderby', array( $this, 'default_orderby' ), 9999 );
		add_filter( 'woocommerce_catalog_orderby', array( $this, 'orderby_options' ), 9999 );
		add_filter( 'woocommerce_shortcode_products_query', array( $this, 'shortcode_query' ), 9999 );

		add_filter( 'pre_render_block', array( $this, 'drop_range_block' ), 10, 2 );
		add_filter( 'woocommerce_pre_product_filter_data', array( $this, 'filter_data' ), 9999, 3 );
		add_filter( 'woocommerce_price_filter_sql', array( $this, 'widget_sql' ), 9999 );
		add_filter( 'woocommerce_price_filter_widget_max_amount', array( $this, 'widget_done' ), PHP_INT_MAX );
	}

	/**
	 * How much of the catalogue is hidden from whoever is asking: "none", "all"
	 * or "partial".
	 */
	public function mode(): string {
		if ( self::serves_staff_rest() || ! $this->gate->front_active() ) {
			return 'none';
		}
		$scope = $this->gate->hidden_scope();
		if ( 'all' === $scope['mode'] || 'none' === $scope['mode'] ) {
			return $scope['mode'];
		}
		// A rule that happens to cover every product is "all", not "partial": a
		// price sort that lists nothing is a worse answer than no price sort.
		return $this->any_visible( $scope ) ? 'partial' : 'all';
	}

	/**
	 * Is price withheld as a question, outright, from the current request?
	 */
	public function active(): bool {
		return 'all' === $this->mode();
	}

	/**
	 * Is the request being answered one from the shop's own staff or tools on
	 * wc/v3 or wc/v2, who keep real prices (Gate::legacy_rest_active())?
	 */
	public static function serves_staff_rest(): bool {
		return ! empty( self::$staff_rest ) && true === end( self::$staff_rest );
	}

	/**
	 * Whether the Store API request being answered has had its price range
	 * worked out over the priced products alone (StoreApiHider leaves that
	 * range in the response, and blanks any other).
	 */
	public static function answers_visible_range(): bool {
		return ! empty( self::$visible_rest ) && true === end( self::$visible_rest );
	}

	/**
	 * Whether the classic price filter widget's range was worked out over the
	 * priced products alone (PriceHider then leaves it, and flattens any other).
	 */
	public static function widget_range_is_visible_only(): bool {
		return self::$widget_visible;
	}

	/** Drop what this engine remembered for the request (the test suites rebuild the catalogue under it). */
	public static function forget(): void {
		self::$visible_memo = array();
		self::$tt_memo      = array();
		self::$group_memo   = array();
	}

	/* ---------------- what is hidden, as SQL ---------------- */

	/**
	 * @param array $scope Gate::hidden_scope().
	 */
	private function scope_key( array $scope ): string {
		return md5( (string) wp_json_encode( $scope ) );
	}

	/**
	 * Is any published product left with its price on show?
	 *
	 * @param array $scope Gate::hidden_scope(), mode "only" or "except".
	 */
	private function any_visible( array $scope ): bool {
		$key = $this->scope_key( $scope );
		if ( isset( self::$visible_memo[ $key ] ) ) {
			return self::$visible_memo[ $key ];
		}
		if ( self::$probing ) {
			return true;
		}
		self::$probing = true;
		$found         = get_posts(
			array(
				'post_type'              => 'product',
				'post_status'            => 'publish',
				'posts_per_page'         => 1,
				'fields'                 => 'ids',
				'orderby'                => 'none',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				// Filters on: this is the query leave_hidden_out() narrows.
				'suppress_filters'       => false,
				$this->visible_var       => $key,
			)
		);
		self::$probing = false;

		self::$visible_memo[ $key ] = ! empty( $found );
		return self::$visible_memo[ $key ];
	}

	/**
	 * The categories of a rule and everything filed under them, as
	 * term_taxonomy ids.
	 *
	 * @param array $scope Gate::hidden_scope().
	 * @return int[]
	 */
	private function category_tt_ids( array $scope ): array {
		if ( ! $scope['category_ids'] ) {
			return array();
		}
		$key = $this->scope_key( $scope );
		if ( isset( self::$tt_memo[ $key ] ) ) {
			return self::$tt_memo[ $key ];
		}
		$term_ids = $scope['category_ids'];
		foreach ( $scope['category_ids'] as $term_id ) {
			$children = get_term_children( (int) $term_id, 'product_cat' );
			if ( is_array( $children ) ) {
				$term_ids = array_merge( $term_ids, $children );
			}
		}
		$tt_ids                = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'include'    => array_values( array_unique( array_map( 'intval', $term_ids ) ) ),
				'hide_empty' => false,
				'fields'     => 'tt_ids',
			)
		);
		self::$tt_memo[ $key ] = is_array( $tt_ids ) ? array_values( array_filter( array_map( 'intval', $tt_ids ) ) ) : array();
		return self::$tt_memo[ $key ];
	}

	/**
	 * SQL condition: "the product this column names has its price hidden" — by the
	 * rule, or because it is a group with a hidden product in it.
	 *
	 * @param array    $scope      Gate::hidden_scope(), mode "only" or "except".
	 * @param string[] $identifier The column, as one or two identifiers (table, column).
	 */
	private function hidden_sql( array $scope, array $identifier ): string {
		global $wpdb;
		$rule   = $this->rule_sql( $scope, $identifier );
		$groups = $this->group_ids( $scope );
		if ( ! $groups ) {
			return $rule;
		}
		$format = implode( '.', array_fill( 0, count( $identifier ), '%i' ) ) . ' IN (' . implode( ',', array_fill( 0, count( $groups ), '%d' ) ) . ')';
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the format is assembled above from %i and %d placeholders only.
		return '( ' . $rule . ' OR ' . $wpdb->prepare( $format, array_merge( $identifier, $groups ) ) . ' )';
	}

	/**
	 * Gate::hides_price() said about the whole catalogue: the grouped products
	 * whose price range would name a hidden one.
	 *
	 * @param array $scope Gate::hidden_scope(), mode "only" or "except".
	 * @return int[]
	 */
	private function group_ids( array $scope ): array {
		$key = $this->scope_key( $scope );
		if ( isset( self::$group_memo[ $key ] ) ) {
			return self::$group_memo[ $key ];
		}
		self::$group_memo[ $key ] = array();

		global $wpdb;
		$holds = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a product query here would run into this engine's own filters; kept for the request.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT m.post_id, m.meta_value FROM %i m INNER JOIN %i p ON p.ID = m.post_id WHERE m.meta_key = %s AND p.post_type = %s', $wpdb->postmeta, $wpdb->posts, '_children', 'product' ) );
		foreach ( (array) $rows as $row ) {
			$members = maybe_unserialize( $row->meta_value );
			$members = is_array( $members ) ? array_filter( array_map( 'absint', $members ) ) : array();
			if ( $members ) {
				$holds[ (int) $row->post_id ] = $members;
			}
		}
		if ( ! $holds ) {
			return array();
		}
		$all    = array_values( array_unique( array_merge( ...array_values( $holds ) ) ) );
		$format = 'SELECT ID FROM %i WHERE post_type = %s AND ID IN (' . implode( ',', array_fill( 0, count( $all ), '%d' ) ) . ')';
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the format is assembled above from %i, %s and %d placeholders only.
		$sql = $wpdb->prepare( $format, array_merge( array( $wpdb->posts, 'product' ), $all ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- both halves are prepared.
		$hidden = array_fill_keys( array_map( 'intval', (array) $wpdb->get_col( $sql . ' AND ' . $this->rule_sql( $scope, array( $wpdb->posts, 'ID' ) ) ) ), true );
		do {
			// Again while it finds any: a group can hold a group.
			$found = false;
			foreach ( $holds as $id => $members ) {
				if ( ! isset( $hidden[ $id ] ) && array_intersect_key( array_flip( $members ), $hidden ) && 'grouped' === \WC_Product_Factory::get_product_type( $id ) ) {
					$found                      = true;
					$hidden[ $id ]              = true;
					self::$group_memo[ $key ][] = $id;
				}
			}
		} while ( $found );
		return self::$group_memo[ $key ];
	}

	/**
	 * SQL condition: "the rule hides the product this column names".
	 *
	 * @param array    $scope      Gate::hidden_scope(), mode "only" or "except".
	 * @param string[] $identifier The column, as one or two identifiers (table, column).
	 */
	private function rule_sql( array $scope, array $identifier ): string {
		global $wpdb;
		$column = implode( '.', array_fill( 0, count( $identifier ), '%i' ) );
		$listed = array();
		if ( $scope['product_ids'] ) {
			$marks  = implode( ',', array_fill( 0, count( $scope['product_ids'] ), '%d' ) );
			$format = $column . ' IN (' . $marks . ')';
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the format is assembled above from %i and %d placeholders only.
			$listed[] = $wpdb->prepare( $format, array_merge( $identifier, $scope['product_ids'] ) );
		}
		$tt_ids = $this->category_tt_ids( $scope );
		if ( $tt_ids ) {
			$marks  = implode( ',', array_fill( 0, count( $tt_ids ), '%d' ) );
			$format = $column . ' IN ( SELECT object_id FROM %i WHERE term_taxonomy_id IN (' . $marks . ') )';
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the format is assembled above from %i and %d placeholders only.
			$listed[] = $wpdb->prepare( $format, array_merge( $identifier, array( $wpdb->term_relationships ), $tt_ids ) );
		}
		$on_list = $listed ? '( ' . implode( ' OR ', $listed ) . ' )' : '( 1 = 0 )';
		return 'only' === $scope['mode'] ? $on_list : '( NOT ' . $on_list . ' )';
	}

	/* ---------------- REST ---------------- */

	/**
	 * Note who is asking, and take the price out of what they may ask.
	 *
	 * @param mixed            $response Result so far (passed through untouched).
	 * @param array            $handler  Route handler (unused).
	 * @param \WP_REST_Request $request  The request about to be handled.
	 * @return mixed
	 */
	public function before_rest( $response, $handler, $request ) {
		$route  = $request instanceof \WP_REST_Request ? (string) $request->get_route() : '';
		$legacy = (bool) preg_match( '#^/(wc/v\d+|wc-analytics)/#', $route );
		// On the merchant's own API a caller who may edit products keeps real
		// prices, so there is nothing left to protect by refusing the question.
		self::$staff_rest[] = $legacy && $this->gate->api_active() && ! $this->gate->legacy_rest_active();

		$visible = false;
		if ( '' !== $route && preg_match( '#^/(wc/(store(/v\d+)?|v\d+)|wc-analytics)/products(/|$)#', $route ) ) {
			$mode = $this->mode();
			if ( 'all' === $mode || ( $legacy && 'partial' === $mode ) ) {
				self::strip_request( $request );
			} elseif ( 'partial' === $mode && preg_match( '#/products/collection-data/?$#', $route ) && ! empty( $request->get_param( 'calculate_price_range' ) ) ) {
				// "What is the cheapest and the dearest product here?" — answered
				// over the priced products, so every product query this request
				// makes is narrowed to them (leave_hidden_out()).
				$visible = true;
			}
		}
		self::$visible_rest[] = $visible;

		// The catalogue WooCommerce offers to AI assistants takes a price range too.
		// Its search is a product query, so with part of the catalogue hidden the
		// hidden products are left out of it (leave_hidden_out()). Its lookups name
		// the product and answer "in that range" or "not found", so there the range
		// is dropped whenever anything is hidden.
		if ( preg_match( '#^/wc/ucp/v\d+/catalog/(\w+)#', $route, $m ) ) {
			$mode = $this->mode();
			if ( 'all' === $mode || ( 'partial' === $mode && 'search' !== $m[1] ) ) {
				$filters = $request->get_param( 'filters' );
				if ( is_array( $filters ) && isset( $filters['price'] ) ) {
					unset( $filters['price'] );
					$request->set_param( 'filters', $filters );
				}
			}
		}
		return $response;
	}

	/**
	 * @param mixed $response Dispatched response (passed through untouched).
	 * @return mixed
	 */
	public function after_rest( $response ) {
		array_pop( self::$staff_rest );
		array_pop( self::$visible_rest );
		return $response;
	}

	/**
	 * Remove the price parameters from a REST request.
	 *
	 * @param \WP_REST_Request $request Request to clean.
	 */
	public static function strip_request( \WP_REST_Request $request ): void {
		foreach ( self::FILTER_VARS as $var ) {
			if ( null !== $request->get_param( $var ) ) {
				unset( $request[ $var ] );
			}
		}
		// Put back to the route's own default ordering. Set, not unset: unsetting a
		// request parameter takes its DEFAULT away with it, and the controllers
		// read `$request['orderby']` without asking whether it is there.
		if ( self::is_price_order( $request->get_param( 'orderby' ) ) ) {
			$defaults = (array) $request->get_default_params();
			$default  = isset( $defaults['orderby'] ) && is_string( $defaults['orderby'] ) && ! self::is_price_order( $defaults['orderby'] ) ? $defaults['orderby'] : 'date';
			$request->set_param( 'orderby', $default );
		}
	}

	/**
	 * @param mixed $orderby An orderby value from a request or a query.
	 */
	private static function is_price_order( $orderby ): bool {
		return is_string( $orderby ) && in_array( strtolower( $orderby ), array( 'price', 'price-asc', 'price-desc' ), true );
	}

	/* ---------------- product queries ---------------- */

	/**
	 * Is this a query for products? Everything this engine does to a query, and
	 * to the request a query reads, it does to these and to no other: a blog
	 * search that happens to carry "?min_price=" is none of its business.
	 *
	 * @param \WP_Query $query Query being prepared.
	 */
	private static function is_product_query( \WP_Query $query ): bool {
		if ( 'product_query' === $query->get( 'wc_query' ) ) {
			return true;
		}
		if ( in_array( 'product', (array) $query->get( 'post_type' ), true ) || $query->is_post_type_archive( 'product' ) ) {
			return true;
		}
		$taxonomies = get_object_taxonomies( 'product' );
		if ( $taxonomies && $query->is_tax( $taxonomies ) ) {
			return true;
		}
		// The shop set as the front page: a page until WooCommerce's own
		// pre_get_posts turns it into the product archive.
		return $query->is_main_query() && $query->is_page() && function_exists( 'wc_get_page_id' )
			&& (int) $query->get( 'page_id' ) > 0 && (int) $query->get( 'page_id' ) === (int) wc_get_page_id( 'shop' );
	}

	/**
	 * With everything hidden: drop the price filter and the price ordering from
	 * a product query that is about to run, and from the request it would read
	 * them from.
	 *
	 * @param \WP_Query $query Query being prepared.
	 */
	public function strip_query( $query ): void {
		if ( ! ( $query instanceof \WP_Query ) || ! self::is_product_query( $query ) || ! $this->active() ) {
			return;
		}
		// WooCommerce's classic archive reads these two straight from the request
		// (WC_Query::price_filter_post_clauses), and so do themes and filter
		// widgets. Nothing is read here: the keys are only taken away.
		foreach ( self::FILTER_VARS as $var ) {
			unset( $_GET[ $var ], $_REQUEST[ $var ] );
		}
		foreach ( array_merge( self::FILTER_VARS, array( 'priceRange' ) ) as $var ) {
			if ( ! empty( $query->query_vars[ $var ] ) ) {
				$query->set( $var, '' );
			}
		}
		if ( self::is_price_order( $query->get( 'orderby' ) ) ) {
			$query->set( 'orderby', 'menu_order title' );
			$query->set( 'order', 'ASC' );
		}
	}

	/**
	 * Does this query filter or order its products by price?
	 *
	 * @param \WP_Query $query Query whose SQL is being built.
	 */
	private function asks_price( \WP_Query $query ): bool {
		if ( self::answers_visible_range() ) {
			return true;
		}
		foreach ( array_merge( self::FILTER_VARS, array( 'priceRange' ) ) as $var ) {
			if ( ! empty( $query->query_vars[ $var ] ) ) {
				return true;
			}
		}
		if ( self::is_price_order( $query->get( 'orderby' ) ) ) {
			return true;
		}
		if ( function_exists( 'WC' ) && WC()->query ) {
			// WooCommerce orders by price through a filter it queues for the next
			// query, whichever query that turns out to be.
			if ( has_filter( 'posts_clauses', array( WC()->query, 'order_by_price_asc_post_clauses' ) ) || has_filter( 'posts_clauses', array( WC()->query, 'order_by_price_desc_post_clauses' ) ) ) {
				return true;
			}
		}
		// The archive's own filter is read from the address, by the queries
		// WooCommerce says it applies to (the main one, unless a block opted in).
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence only; a public, read-only catalogue filter.
		if ( isset( $_GET['min_price'] ) || isset( $_GET['max_price'] ) ) {
			// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- WooCommerce's own filter, asked the question WC_Query::price_filter_post_clauses() asks it.
			return (bool) apply_filters( 'woocommerce_enable_post_clause_filtering', $query->is_main_query(), $query );
		}
		return false;
	}

	/**
	 * With part of the catalogue hidden: a query that filters or orders by price
	 * is answered from the priced products alone.
	 *
	 * Done in the WHERE clause, so it holds for whatever the query is otherwise
	 * about — its paging, its counts, its other filters — and for every route a
	 * product query is reached by: the archive, a shortcode, the Product
	 * Collection block, the product filter blocks, the Store API.
	 *
	 * @param mixed $where WHERE clause being built.
	 * @param mixed $query The query it belongs to.
	 * @return mixed
	 */
	public function leave_hidden_out( $where, $query ) {
		if ( ! is_string( $where ) || ! ( $query instanceof \WP_Query ) ) {
			return $where;
		}
		$marked = '' !== (string) $query->get( $this->visible_var );
		if ( ! $marked && ( ! $this->asks_price( $query ) || 'partial' !== $this->mode() ) ) {
			return $where;
		}
		$scope = $this->gate->hidden_scope();
		if ( ! in_array( $scope['mode'], array( 'only', 'except' ), true ) ) {
			return $where;
		}
		global $wpdb;
		// A variation follows its parent's rule, as it does everywhere else.
		return $where
			. $wpdb->prepare( ' AND NOT ( ( %i.post_type = %s AND ', $wpdb->posts, 'product' )
			. $this->hidden_sql( $scope, array( $wpdb->posts, 'ID' ) )
			. $wpdb->prepare( ' ) OR ( %i.post_type = %s AND ', $wpdb->posts, 'product_variation' )
			. $this->hidden_sql( $scope, array( $wpdb->posts, 'post_parent' ) )
			. ' ) ) ';
	}

	/**
	 * WooCommerce keeps the result of a [products] shortcode for every visitor
	 * alike, keyed by its query. A list sorted by price is not the same list for
	 * a visitor part of the catalogue is hidden from, so theirs is kept — and
	 * queried — under a mark of its own.
	 *
	 * @param mixed $query_args The shortcode's query arguments.
	 * @return mixed
	 */
	public function shortcode_query( $query_args ) {
		if ( ! is_array( $query_args ) || ! self::is_price_order( $query_args['orderby'] ?? '' ) || 'partial' !== $this->mode() ) {
			return $query_args;
		}
		$query_args[ $this->visible_var ] = $this->scope_key( $this->gate->hidden_scope() );
		return $query_args;
	}

	/**
	 * With everything hidden, "sort by price" is the same question asked of the
	 * whole list at once. WooCommerce resolves every catalogue ordering here —
	 * the archive, the [products] shortcode, the Store API and wc/v3 — and by
	 * this point it has already queued the SQL that does the sorting, so that is
	 * taken back too.
	 *
	 * @param array  $args    Ordering arguments WooCommerce resolved.
	 * @param string $orderby The ordering asked for.
	 * @return array
	 */
	public function ordering_args( $args, $orderby = '' ) {
		if ( ! self::is_price_order( $orderby ) || ! $this->active() ) {
			return $args;
		}
		if ( function_exists( 'WC' ) && WC()->query ) {
			remove_filter( 'posts_clauses', array( WC()->query, 'order_by_price_asc_post_clauses' ) );
			remove_filter( 'posts_clauses', array( WC()->query, 'order_by_price_desc_post_clauses' ) );
		}
		return array(
			'orderby'  => 'menu_order title',
			'order'    => 'ASC',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- cleared, not queried: this is the shape WooCommerce returns.
			'meta_key' => '',
		);
	}

	/**
	 * A shop whose DEFAULT sorting is "by price" asks the question for every
	 * visitor who never asked it. With part of the catalogue hidden that would
	 * take the hidden products off the shop page altogether — they are left out
	 * of anything sorted by price — so for those visitors the shop opens in its
	 * standard order, and sorting by price is theirs to choose.
	 *
	 * @param mixed $orderby The shop's default catalogue ordering.
	 * @return mixed
	 */
	public function default_orderby( $orderby ) {
		if ( ! self::is_price_order( $orderby ) || 'none' === $this->mode() ) {
			return $orderby;
		}
		return 'menu_order';
	}

	/**
	 * Do not offer an ordering that is not applied.
	 *
	 * @param mixed $options Sorting choices of the catalogue dropdown.
	 * @return mixed
	 */
	public function orderby_options( $options ) {
		if ( ! is_array( $options ) || ! $this->active() ) {
			return $options;
		}
		unset( $options['price'], $options['price-desc'] );
		return $options;
	}

	/* ---------------- the price filter's own range ---------------- */

	/**
	 * With everything hidden, skip the blocks that print the catalogue's price
	 * range where WordPress renders them.
	 *
	 * Stopped BEFORE the block renders, not blanked afterwards: the product
	 * filter block also writes its range into the page's interactivity state,
	 * which is printed apart from the markup and would survive an empty string
	 * returned from the block's own render filter.
	 *
	 * This is the outer of two guards. WooCommerce's Product Filters block
	 * renders its inner blocks itself, without this filter, and that is where
	 * the price filter normally lives — so the range is also taken away where it
	 * is computed (filter_data()).
	 *
	 * @param string|null $pre_render Short-circuit value (null = render as usual).
	 * @param array       $block      Parsed block about to be rendered.
	 * @return string|null
	 */
	public function drop_range_block( $pre_render, $block ) {
		if ( null !== $pre_render || ! is_array( $block ) || empty( $block['blockName'] ) ) {
			return $pre_render;
		}
		$name  = (string) $block['blockName'];
		$range = in_array( $name, self::RANGE_BLOCKS, true )
			// The wrapper that carries the "Filter by price" heading around the
			// older price filter block.
			|| ( 'woocommerce/filter-wrapper' === $name && 'price-filter' === ( $block['attrs']['filterType'] ?? '' ) );
		if ( ! $range || ! $this->active() ) {
			return $pre_render;
		}
		return '';
	}

	/**
	 * The cheapest and dearest price of the products on show, as WooCommerce's
	 * product filter blocks ask for it. This is where the price filter block
	 * gets the range it prints in its markup and in the page's state, however
	 * and wherever the block is rendered.
	 *
	 * With everything hidden there is no range: 0 to 0, which the block draws as
	 * nothing. With part of the catalogue hidden WooCommerce works the range out
	 * a second time, over the priced products alone.
	 *
	 * @param mixed $pre        An answer given already, or null.
	 * @param mixed $type       Which filter is being computed.
	 * @param mixed $query_vars The product query it is computed for.
	 * @return mixed
	 */
	public function filter_data( $pre, $type = '', $query_vars = array() ) {
		$query_vars = is_array( $query_vars ) ? $query_vars : array();
		// The second pass (visible_range()) comes through here as well.
		if ( 'price' !== $type || isset( $query_vars[ $this->visible_var ] ) ) {
			return $pre;
		}
		$mode = $this->mode();
		if ( 'none' === $mode ) {
			return $pre;
		}
		$none = array(
			'min_price' => 0,
			'max_price' => 0,
		);
		// An answer somebody else already gave was worked out over everything.
		if ( 'all' === $mode || is_array( $pre ) ) {
			return $none;
		}
		$range = $this->visible_range( $query_vars );
		return null === $range ? $none : $range;
	}

	/**
	 * Ask WooCommerce for the price range again, marked so that the query it
	 * runs is narrowed to the priced products — and so that the answer is cached
	 * apart from the one a visitor who sees every price gets.
	 *
	 * @param array $query_vars The product query the range is computed for.
	 * @return array{min_price:mixed,max_price:mixed}|null Null when WooCommerce cannot be asked.
	 */
	private function visible_range( array $query_vars ): ?array {
		$provider = 'Automattic\WooCommerce\Internal\ProductFilters\FilterDataProvider';
		$clauses  = 'Automattic\WooCommerce\Internal\ProductFilters\QueryClauses';
		if ( ! function_exists( 'wc_get_container' ) || ! class_exists( $provider ) || ! class_exists( $clauses ) ) {
			return null;
		}
		$query_vars[ $this->visible_var ] = $this->scope_key( $this->gate->hidden_scope() );
		try {
			$container = wc_get_container();
			$range     = $container->get( $provider )->with( $container->get( $clauses ) )->get_filtered_price( $query_vars );
		} catch ( \Throwable $e ) {
			return null;
		}
		$range = is_object( $range ) ? get_object_vars( $range ) : $range;
		if ( ! is_array( $range ) ) {
			return null;
		}
		return array(
			'min_price' => $range['min_price'] ?? 0,
			'max_price' => $range['max_price'] ?? 0,
		);
	}

	/**
	 * The classic "Filter by price" widget works its range out with a statement
	 * of its own. With part of the catalogue hidden, the hidden products are
	 * taken out of it. (With everything hidden PriceHider flattens the range and
	 * WooCommerce drops the widget.)
	 *
	 * @param mixed $sql The widget's min/max statement.
	 * @return mixed
	 */
	public function widget_sql( $sql ) {
		self::$widget_visible = false;
		if ( ! is_string( $sql ) || 'partial' !== $this->mode() ) {
			return $sql;
		}
		self::$widget_visible = true;
		return $sql . ' AND NOT ' . $this->hidden_sql( $this->gate->hidden_scope(), array( 'product_id' ) );
	}

	/**
	 * The widget has read both ends of its range; the next one starts over.
	 *
	 * @param mixed $amount Upper end of the widget's range (passed through).
	 * @return mixed
	 */
	public function widget_done( $amount ) {
		self::$widget_visible = false;
		return $amount;
	}
}
