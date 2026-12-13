<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Server-side WooCommerce tracking.
 *
 * Design rules
 *  - Hooks, not page scraping: AJAX, classic and Blocks carts all fire the same WooCommerce actions.
 *  - Events attach to the session that the core tracker already created.
 *  - One cart snapshot per request (shutdown), never one per hook.
 *  - Repeatable events use a unique (session, dedupe) key + INSERT IGNORE.
 *  - Nothing from payment fields is ever read. Only IDs, amounts, coupon codes and error codes are kept.
 */
class VLW_Tracker {

	private static $dirty    = false;
	private static $checkout = false;

	public static function init() {
		// Cart.
		add_action( 'woocommerce_add_to_cart', array( __CLASS__, 'on_add_to_cart' ), 20, 6 );
		add_action( 'woocommerce_remove_cart_item', array( __CLASS__, 'on_remove' ), 20, 2 );
		add_action( 'woocommerce_after_cart_item_quantity_update', array( __CLASS__, 'on_quantity' ), 20, 4 );
		// Coupons.
		add_action( 'woocommerce_applied_coupon', array( __CLASS__, 'on_coupon_applied' ), 20, 1 );
		add_action( 'woocommerce_removed_coupon', array( __CLASS__, 'on_coupon_removed' ), 20, 1 );
		add_filter( 'woocommerce_coupon_error', array( __CLASS__, 'on_coupon_error' ), 20, 3 );
		// Page level: cart / checkout / product search.
		add_action( 'template_redirect', array( __CLASS__, 'on_template' ), 30 );
		// Checkout and payment.
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'on_checkout_validation' ), 20, 2 );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'on_order_processed' ), 20, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'on_store_api_order' ), 20, 1 );
		add_action( 'woocommerce_order_status_failed', array( __CLASS__, 'on_order_failed' ), 20, 2 );
		foreach ( array( 'processing', 'completed', 'on-hold' ) as $st ) {
			add_action( 'woocommerce_order_status_' . $st, array( __CLASS__, 'record_order' ), 20, 1 );
		}
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'on_refund' ), 20, 2 );

		// Front-end beacon for category / shop views (cache-proof).
		add_filter( 'vl_tracker_config', array( __CLASS__, 'tracker_config' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ), 20 );
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'wp_ajax_nopriv_vl_woo_collect', array( __CLASS__, 'ajax' ) );
		add_action( 'wp_ajax_vl_woo_collect', array( __CLASS__, 'ajax' ) );

		// Cron: cart abandonment.
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) );
		add_action( 'vl_woo_cron', array( __CLASS__, 'abandon' ) );

		// Privacy tools.
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
	}

	public static function schedules( $s ) {
		$s['vl_woo_quarter'] = array( 'interval' => 900, 'display' => 'Every 15 minutes (VisitorLens)' );
		return $s;
	}

	/* ------------------------------------------------------------------ */
	/* Writer                                                              */
	/* ------------------------------------------------------------------ */

	/**
	 * Insert one event.
	 *
	 * @param string     $type Event type.
	 * @param array      $a    product_id, variation_id, term_id, qty, value, order_id, coupon, label, path, dedupe, ts.
	 * @param array|null $ctx  Context (defaults to the current request).
	 * @return bool Inserted.
	 */
	public static function log( $type, $a = array(), $ctx = null ) {
		global $wpdb;
		if ( null === $ctx ) {
			$ctx = VLW_Context::current();
		}
		if ( ! $ctx ) {
			return false;
		}
		$a = array_merge( array( 'product_id' => 0, 'variation_id' => 0, 'term_id' => 0, 'qty' => 0, 'value' => 0, 'order_id' => 0, 'coupon' => '', 'label' => '', 'path' => '', 'dedupe' => null, 'ts' => '' ), $a );
		$ts = $a['ts'] ? $a['ts'] : gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) );

		$vals = array(
			'ts'           => $ts,
			'session_id'   => (int) $ctx['sid'],
			'visitor_id'   => (string) $ctx['vid'],
			'user_id'      => (int) $ctx['uid'],
			'type'         => $type,
			'product_id'   => (int) $a['product_id'],
			'variation_id' => (int) $a['variation_id'],
			'term_id'      => (int) $a['term_id'],
			'qty'          => (int) $a['qty'],
			'value'        => number_format( (float) $a['value'], 2, '.', '' ),
			'order_id'     => (int) $a['order_id'],
			'coupon'       => mb_substr( (string) $a['coupon'], 0, 60 ),
			'label'        => mb_substr( (string) $a['label'], 0, 190 ),
			'path'         => mb_substr( (string) $a['path'], 0, 190 ),
			'cc'           => (string) $ctx['cc'],
			'device'       => (string) $ctx['device'],
			'src'          => (string) $ctx['src'],
		);
		$table = VLW_DB::t( 'events' );
		if ( null === $a['dedupe'] ) {
			return (bool) $wpdb->insert( $table, $vals );
		}
		$vals['dedupe'] = mb_substr( (string) $a['dedupe'], 0, 40 );
		$cols = implode( ',', array_keys( $vals ) );
		$ph   = implode( ',', array_fill( 0, count( $vals ), '%s' ) );
		// INSERT IGNORE + unique(session_id, dedupe): duplicates are dropped by the database at no cost.
		return 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$table} ({$cols}) VALUES ({$ph})", array_values( $vals ) ) ); // phpcs:ignore
	}

	/** Primary (first) product category of a product. */
	public static function primary_term( $product_id ) {
		$list = get_the_terms( (int) $product_id, 'product_cat' );
		if ( is_array( $list ) && $list ) {
			$first = reset( $list );
			return (int) $first->term_id;
		}
		return 0;
	}

	private static function price( $product_id, $variation_id ) {
		$p = wc_get_product( $variation_id ? $variation_id : $product_id );
		return $p ? (float) $p->get_price() : 0.0;
	}

	/* ------------------------------------------------------------------ */
	/* Cart                                                                */
	/* ------------------------------------------------------------------ */

	public static function on_add_to_cart( $key, $product_id, $quantity, $variation_id = 0 ) {
		$ctx = VLW_Context::current();
		if ( ! $ctx ) {
			return;
		}
		self::log( 'add_to_cart', array(
			'product_id'   => $product_id,
			'variation_id' => $variation_id,
			'term_id'      => self::primary_term( $product_id ),
			'qty'          => $quantity,
			'value'        => self::price( $product_id, $variation_id ) * (int) $quantity,
		), $ctx );
		self::mark_dirty();
	}

	public static function on_remove( $key, $cart ) {
		$ctx = VLW_Context::current();
		if ( ! $ctx || ! $cart ) {
			return;
		}
		$item = $cart->get_cart_item( $key );
		if ( ! $item ) {
			return;
		}
		$pid = (int) $item['product_id'];
		$vid = (int) $item['variation_id'];
		$qty = (int) $item['quantity'];
		self::log( 'remove_from_cart', array(
			'product_id'   => $pid,
			'variation_id' => $vid,
			'term_id'      => self::primary_term( $pid ),
			'qty'          => $qty,
			'value'        => self::price( $pid, $vid ) * $qty,
		), $ctx );
		self::mark_dirty();
	}

	public static function on_quantity( $key, $quantity, $old, $cart ) {
		$ctx = VLW_Context::current();
		if ( ! $ctx || ! $cart || (int) $quantity === (int) $old || (int) $quantity < 1 ) {
			return;
		}
		$item = $cart->get_cart_item( $key );
		if ( ! $item ) {
			return;
		}
		$pid = (int) $item['product_id'];
		$vid = (int) $item['variation_id'];
		self::log( 'cart_update', array(
			'product_id'   => $pid,
			'variation_id' => $vid,
			'term_id'      => self::primary_term( $pid ),
			'qty'          => (int) $quantity,
			'value'        => self::price( $pid, $vid ) * (int) $quantity,
			'label'        => (int) $old . '>' . (int) $quantity,
		), $ctx );
		self::mark_dirty();
	}

	private static function mark_dirty( $checkout = false ) {
		if ( $checkout ) {
			self::$checkout = true;
		}
		if ( ! self::$dirty ) {
			self::$dirty = true;
			register_shutdown_function( array( __CLASS__, 'snapshot' ) );
		}
	}

	/** One cart upsert per request. */
	public static function snapshot() {
		global $wpdb;
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return;
		}
		$ctx = VLW_Context::current();
		if ( ! $ctx ) {
			return;
		}
		$cart  = WC()->cart;
		$items = 0;
		$qty   = 0;
		$value = 0.0;
		$parts = array();
		foreach ( $cart->get_cart() as $it ) {
			$items++;
			$q      = (int) $it['quantity'];
			$qty   += $q;
			$value += ( $it['data'] ? (float) $it['data']->get_price() : 0 ) * $q;
			$parts[] = (int) $it['product_id'] . ':' . $q;
		}
		$contents = mb_substr( implode( ',', $parts ), 0, 255 );
		if ( mb_strlen( implode( ',', $parts ) ) > 255 ) {
			$contents = mb_substr( $contents, 0, (int) mb_strrpos( $contents, ',' ) );
		}
		$t   = VLW_DB::t( 'carts' );
		$now = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, status, checkout_at FROM {$t} WHERE visitor_id = %s AND status IN ('open','checkout') ORDER BY id DESC LIMIT 1", $ctx['vid'] ) );

		if ( ! $items ) {
			if ( $row ) {
				$wpdb->update( $t, array( 'status' => 'emptied', 'items' => 0, 'qty' => 0, 'value' => 0, 'contents' => '', 'updated' => $now ), array( 'id' => (int) $row->id ) );
			}
			return;
		}
		$data = array(
			'user_id'  => (int) $ctx['uid'],
			'items'    => $items,
			'qty'      => $qty,
			'value'    => number_format( $value, 2, '.', '' ),
			'currency' => substr( get_woocommerce_currency(), 0, 3 ),
			'coupons'  => mb_substr( implode( ',', $cart->get_applied_coupons() ), 0, 120 ),
			'contents' => $contents,
			'updated'  => $now,
		);
		if ( self::$checkout || ( $row && 'checkout' === $row->status ) ) {
			$data['status'] = 'checkout';
			if ( ! $row || ! $row->checkout_at ) {
				$data['checkout_at'] = $now;
			}
		}
		if ( $row ) {
			$wpdb->update( $t, $data, array( 'id' => (int) $row->id ) );
		} else {
			$data = array_merge( $data, array( 'visitor_id' => $ctx['vid'], 'session_id' => $ctx['sid'], 'created' => $now, 'cc' => $ctx['cc'], 'device' => $ctx['device'], 'src' => $ctx['src'], 'status' => isset( $data['status'] ) ? $data['status'] : 'open' ) );
			$wpdb->insert( $t, $data );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Coupons                                                             */
	/* ------------------------------------------------------------------ */

	private static function clean_code( $code ) {
		return mb_substr( strtoupper( preg_replace( '/[^\p{L}\p{N}_\-]/u', '', (string) $code ) ), 0, 40 );
	}

	public static function on_coupon_applied( $code ) {
		if ( ! VLW_Settings::get( 'track_coupons' ) ) {
			return;
		}
		$c = self::clean_code( $code );
		self::log( 'coupon_applied', array( 'coupon' => $c, 'dedupe' => 'ca:' . substr( md5( $c ), 0, 16 ) ) );
		self::mark_dirty();
	}

	public static function on_coupon_removed( $code ) {
		if ( ! VLW_Settings::get( 'track_coupons' ) ) {
			return;
		}
		self::log( 'coupon_removed', array( 'coupon' => self::clean_code( $code ) ) );
		self::mark_dirty();
	}

	/** Filter: log failed coupon attempts and pass the message through untouched. */
	public static function on_coupon_error( $err, $err_code = 0, $coupon = null ) {
		if ( VLW_Settings::get( 'track_coupons' ) && $coupon && is_object( $coupon ) && method_exists( $coupon, 'get_code' ) ) {
			$c = self::clean_code( $coupon->get_code() );
			if ( '' !== $c ) {
				self::log( 'coupon_failed', array( 'coupon' => $c, 'label' => 'e' . (int) $err_code, 'dedupe' => 'cf:' . (int) $err_code . ':' . substr( md5( $c ), 0, 12 ) ) );
			}
		}
		return $err;
	}

	/* ------------------------------------------------------------------ */
	/* Cart / checkout page views, product search                          */
	/* ------------------------------------------------------------------ */

	public static function on_template() {
		if ( is_admin() || wp_doing_ajax() || ! VLW_Context::allowed() ) {
			return;
		}
		if ( function_exists( 'is_cart' ) && is_cart() ) {
			self::log( 'cart_view', array( 'dedupe' => 'cart' ) );
			return;
		}
		if ( function_exists( 'is_checkout' ) && is_checkout() && ! is_order_received_page() && ! is_wc_endpoint_url( 'order-pay' ) ) {
			if ( self::log( 'checkout_start', array( 'dedupe' => 'checkout' ) ) ) {
				self::mark_dirty( true );
			} else {
				self::mark_dirty( true ); // keep cart status in step on repeat visits.
			}
			return;
		}
		if ( VLW_Settings::get( 'track_search' ) && is_search() && 'product' === get_query_var( 'post_type' ) ) {
			global $wp_query;
			$kw = mb_strtolower( trim( mb_substr( wp_strip_all_tags( get_search_query( false ) ), 0, 100 ) ) );
			if ( '' !== $kw ) {
				self::log( 'search', array( 'label' => $kw, 'qty' => (int) $wp_query->found_posts, 'dedupe' => 's:' . substr( md5( $kw ), 0, 16 ) ) );
			}
		}
	}

	/* ------------------------------------------------------------------ */
	/* Checkout, payment, orders                                           */
	/* ------------------------------------------------------------------ */

	/** Validation failed: store the error CODES only (never messages or submitted values). */
	public static function on_checkout_validation( $data, $errors ) {
		if ( ! $errors || ! is_wp_error( $errors ) || ! $errors->has_errors() ) {
			return;
		}
		$codes = array();
		foreach ( array_slice( $errors->get_error_codes(), 0, 6 ) as $c ) {
			$codes[] = sanitize_key( $c );
		}
		self::log( 'checkout_error', array( 'label' => implode( ',', $codes ), 'qty' => count( $errors->get_error_codes() ) ) );
	}

	public static function on_order_processed( $order_id, $posted = array(), $order = null ) {
		self::attempt( $order ? $order : wc_get_order( $order_id ) );
	}

	public static function on_store_api_order( $order ) {
		self::attempt( $order );
	}

	/** An order was created from the checkout = payment attempt. Link the visitor to the order. */
	private static function attempt( $order ) {
		global $wpdb;
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$ctx = VLW_Context::current();
		if ( ! $ctx ) {
			return;
		}
		$order->update_meta_data( '_vl_vid', $ctx['vid'] );
		$order->update_meta_data( '_vl_sid', (int) $ctx['sid'] );
		$order->save_meta_data();
		self::log( 'payment_attempt', array( 'order_id' => $order->get_id(), 'value' => (float) $order->get_total(), 'label' => $order->get_payment_method(), 'dedupe' => 'pa:' . $order->get_id() ), $ctx );
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . VLW_DB::t( 'carts' ) . " SET order_id = %d WHERE visitor_id = %s AND status IN ('open','checkout') AND order_id = 0", $order->get_id(), $ctx['vid'] ) );
		self::mark_dirty( true );
	}

	/** Context of an order, from the visitor link stored at checkout. */
	private static function order_ctx( $order ) {
		$sid = (int) $order->get_meta( '_vl_sid' );
		$ctx = $sid ? VLW_Context::from_session( $sid ) : null;
		if ( ! $ctx ) {
			$vid = (string) $order->get_meta( '_vl_vid' );
			$ctx = array(
				'sid'    => 0,
				'vid'    => preg_match( '/^[a-f0-9]{32}$/', $vid ) ? $vid : '',
				'uid'    => VLW_Settings::get( 'link_users' ) ? (int) $order->get_customer_id() : 0,
				'cc'     => strtoupper( substr( (string) $order->get_billing_country(), 0, 2 ) ),
				'device' => '',
				'src'    => '',
				'new'    => 0,
			);
		} elseif ( VLW_Settings::get( 'link_users' ) && ! $ctx['uid'] ) {
			$ctx['uid'] = (int) $order->get_customer_id();
		}
		return $ctx;
	}

	public static function on_order_failed( $order_id, $order = null ) {
		if ( ! VLW_Settings::get( 'enabled' ) ) {
			return;
		}
		$order = $order ? $order : wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || ! $order->get_meta( '_vl_vid' ) ) {
			return;
		}
		self::log( 'payment_failed', array( 'order_id' => $order->get_id(), 'value' => (float) $order->get_total(), 'label' => $order->get_payment_method() ), self::order_ctx( $order ) );
	}

	/** First time an order reaches a paid / placed status. Idempotent (order_id is the primary key). */
	public static function record_order( $order_id ) {
		global $wpdb;
		if ( ! VLW_Settings::get( 'enabled' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || 'shop_order_refund' === $order->get_type() ) {
			return;
		}
		$ctx   = self::order_ctx( $order );
		$uid   = (int) $ctx['uid'];
		$vid   = (string) $ctx['vid'];
		$codes = $order->get_coupon_codes();

		$repeat = 0;
		$ot     = VLW_DB::t( 'orders' );
		if ( $uid && (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$ot} WHERE user_id = %d AND order_id <> %d", $uid, $order->get_id() ) ) ) {
			$repeat = 1;
		} elseif ( '' !== $vid && (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$ot} WHERE visitor_id = %s AND order_id <> %d", $vid, $order->get_id() ) ) ) {
			$repeat = 1;
		} elseif ( $uid && function_exists( 'wc_get_customer_order_count' ) && wc_get_customer_order_count( $uid ) > 1 ) {
			$repeat = 1;
		}

		$ts   = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) );
		$f    = function ( $n ) {
			return number_format( (float) $n, 2, '.', '' );
		};
		$ins = $wpdb->query( $wpdb->prepare(
			"INSERT IGNORE INTO {$ot} (order_id, ts, session_id, visitor_id, user_id, status, total, subtotal, tax, shipping, discount, refunded, qty, currency, coupons, payment_method, is_repeat, cc, device, src) VALUES (%d,%s,%d,%s,%d,%s,%s,%s,%s,%s,%s,%s,%d,%s,%s,%s,%d,%s,%s,%s)",
			$order->get_id(),
			$ts,
			(int) $ctx['sid'],
			$vid,
			$uid,
			$order->get_status(),
			$f( $order->get_total() ),
			$f( $order->get_subtotal() ),
			$f( $order->get_total_tax() ),
			$f( $order->get_shipping_total() ),
			$f( $order->get_total_discount() ),
			'0.00',
			(int) $order->get_item_count(),
			substr( $order->get_currency(), 0, 3 ),
			mb_substr( implode( ',', $codes ), 0, 120 ),
			mb_substr( (string) $order->get_payment_method(), 0, 40 ),
			$repeat,
			(string) $ctx['cc'],
			(string) $ctx['device'],
			(string) $ctx['src']
		) );
		if ( 1 !== (int) $ins ) {
			return; // already recorded.
		}

		$it = VLW_DB::t( 'items' );
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			$pid = (int) $item->get_product_id();
			$wpdb->insert( $it, array(
				'order_id'     => $order->get_id(),
				'ts'           => $ts,
				'product_id'   => $pid,
				'variation_id' => (int) $item->get_variation_id(),
				'term_id'      => self::primary_term( $pid ),
				'qty'          => (int) $item->get_quantity(),
				'total'        => $f( $item->get_total() ),
			) );
		}

		// Events need a visitor; orders without one (admin-created, expired link) still count as revenue.
		self::log( 'purchase', array( 'order_id' => $order->get_id(), 'value' => (float) $order->get_total(), 'qty' => (int) $order->get_item_count(), 'label' => $order->get_payment_method(), 'dedupe' => 'order:' . $order->get_id() ), $ctx['vid'] ? $ctx : self::anon_ctx( $ctx ) );
		foreach ( $order->get_items( 'coupon' ) as $ci ) {
			$c = self::clean_code( $ci->get_code() );
			self::log( 'coupon_used', array( 'coupon' => $c, 'order_id' => $order->get_id(), 'value' => (float) $ci->get_discount(), 'dedupe' => 'cu:' . $order->get_id() . ':' . substr( md5( $c ), 0, 10 ) ), $ctx['vid'] ? $ctx : self::anon_ctx( $ctx ) );
		}

		// Close the cart episode; earlier abandoned episodes of the same visitor become "recovered".
		if ( '' !== $vid ) {
			$ct = VLW_DB::t( 'carts' );
			$wpdb->query( $wpdb->prepare( "UPDATE {$ct} SET status = 'ordered', order_id = %d, updated = %s WHERE visitor_id = %s AND status IN ('open','checkout')", $order->get_id(), $ts, $vid ) );
			$wpdb->query( $wpdb->prepare( "UPDATE {$ct} SET status = 'recovered', order_id = %d WHERE visitor_id = %s AND status = 'abandoned' AND abandoned_at > %s", $order->get_id(), $vid, gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - 7 * DAY_IN_SECONDS ) ) );
		}
	}

	/** Placeholder context for orders that cannot be linked to a visitor (events keyed by order only). */
	private static function anon_ctx( $ctx ) {
		$ctx['vid'] = '';
		return $ctx;
	}

	public static function on_refund( $order_id, $refund_id ) {
		global $wpdb;
		$order  = wc_get_order( $order_id );
		$refund = wc_get_order( $refund_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$wpdb->update( VLW_DB::t( 'orders' ), array( 'refunded' => number_format( (float) $order->get_total_refunded(), 2, '.', '' ) ), array( 'order_id' => (int) $order_id ) );
		$ctx = self::order_ctx( $order );
		self::log( 'refund', array( 'order_id' => (int) $order_id, 'value' => $refund ? abs( (float) $refund->get_amount() ) : 0, 'dedupe' => 'rf:' . (int) $refund_id ), $ctx );
	}

	/* ------------------------------------------------------------------ */
	/* Abandonment (cron)                                                  */
	/* ------------------------------------------------------------------ */

	public static function abandon() {
		global $wpdb;
		if ( ! VLW_Settings::get( 'enabled' ) ) {
			return;
		}
		$t   = VLW_DB::t( 'carts' );
		$cut = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - (int) VLW_Settings::get( 'abandon_minutes' ) * MINUTE_IN_SECONDS );
		$now = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) );
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE status IN ('open','checkout') AND order_id = 0 AND items > 0 AND updated < %s ORDER BY id ASC LIMIT 300", $cut ), ARRAY_A );
		foreach ( $rows as $r ) {
			$ctx = array( 'sid' => (int) $r['session_id'], 'vid' => $r['visitor_id'], 'uid' => (int) $r['user_id'], 'cc' => $r['cc'], 'device' => $r['device'], 'src' => $r['src'] );
			self::log( 'checkout' === $r['status'] ? 'checkout_abandoned' : 'cart_abandoned', array( 'value' => (float) $r['value'], 'qty' => (int) $r['qty'], 'label' => $r['contents'], 'dedupe' => 'ab:' . $r['id'], 'ts' => $r['updated'] ), $ctx );
			$reached = $r['checkout_at'] ? $r['checkout_at'] : ( 'checkout' === $r['status'] ? $r['updated'] : null );
			$wpdb->update( $t, array( 'status' => 'abandoned', 'abandoned_at' => $now, 'checkout_at' => $reached ), array( 'id' => (int) $r['id'] ) );
		}
		// Carts left in the "emptied" state are noise after a day.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE status = 'emptied' AND updated < %s", gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - DAY_IN_SECONDS ) ) );
	}

	/* ------------------------------------------------------------------ */
	/* Front-end beacon (category / shop views)                            */
	/* ------------------------------------------------------------------ */

	public static function tracker_config( $cfg ) {
		if ( ! VLW_Settings::get( 'enabled' ) || ! function_exists( 'is_shop' ) ) {
			return $cfg;
		}
		$k = '';
		$c = 0;
		if ( is_product_category() ) {
			$k = 'category';
			$c = (int) get_queried_object_id();
		} elseif ( is_shop() ) {
			$k = 'shop';
		}
		if ( $k ) {
			$ajax        = ( 'ajax' === VL_Settings::get( 'endpoint' ) );
			$cfg['woo']  = array(
				'u' => $ajax ? admin_url( 'admin-ajax.php?action=vl_woo_collect' ) : rest_url( 'visitorlens/v1/woo' ),
				'k' => $k,
				'c' => $c,
			);
		}
		return $cfg;
	}

	public static function enqueue() {
		if ( wp_script_is( 'vl-tracker', 'enqueued' ) && function_exists( 'is_shop' ) && ( is_shop() || is_product_category() ) ) {
			wp_enqueue_script( 'vl-woo-tracker', VLW_Loader::url() . 'assets/woo-tracker.js', array( 'vl-tracker' ), VLW_Loader::VERSION, true );
		}
	}

	public static function register_routes() {
		register_rest_route( 'visitorlens/v1', '/woo', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'rest_collect' ),
			'permission_callback' => '__return_true',
		) );
	}

	public static function rest_collect( $request ) {
		$d = json_decode( $request->get_body(), true );
		nocache_headers();
		return new WP_REST_Response( self::collect( is_array( $d ) ? $d : $request->get_params() ), 200 );
	}

	public static function ajax() {
		$d = json_decode( file_get_contents( 'php://input' ), true );
		nocache_headers();
		wp_send_json( self::collect( is_array( $d ) ? $d : wp_unslash( $_POST ) ) ); // phpcs:ignore
	}

	private static function collect( $d ) {
		$kind = isset( $d['k'] ) ? (string) $d['k'] : '';
		if ( ! in_array( $kind, array( 'category', 'shop' ), true ) ) {
			return array( 'ok' => 0 );
		}
		$ctx = VLW_Context::current();
		if ( ! $ctx ) {
			// The core pageview may not have created the session yet: ask the client to retry once.
			return array( 'ok' => 0, 'retry' => 1 );
		}
		if ( ! VL_Tracker::rate_ok( VL_Tracker::client_ip() ) ) {
			return array( 'ok' => 0 );
		}
		if ( 'category' === $kind ) {
			$tid = isset( $d['c'] ) ? absint( $d['c'] ) : 0;
			$term = $tid ? get_term( $tid, 'product_cat' ) : null;
			if ( ! $term || is_wp_error( $term ) ) {
				return array( 'ok' => 0 );
			}
			self::log( 'category_view', array( 'term_id' => $tid, 'label' => $term->name, 'dedupe' => 'c:' . $tid ), $ctx );
		} else {
			self::log( 'shop_view', array( 'dedupe' => 'shop' ), $ctx );
		}
		return array( 'ok' => 1 );
	}

	/* ------------------------------------------------------------------ */
	/* Privacy: WordPress personal data eraser                             */
	/* ------------------------------------------------------------------ */

	public static function register_eraser( $erasers ) {
		$erasers['visitorlens-woo'] = array(
			'eraser_friendly_name' => __( 'VisitorLens WooCommerce analytics', 'visitorlens' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Removes browsing / cart events linked to the person and unlinks their orders from visitor IDs.
	 * Order financial rows are kept (accounting) but anonymised.
	 */
	public static function erase( $email, $page = 1 ) {
		global $wpdb;
		$user = get_user_by( 'email', $email );
		$uids = $user ? array( (int) $user->ID ) : array();
		$vids = array();
		$oids = array();

		if ( function_exists( 'wc_get_orders' ) ) {
			$oids = array_map( 'intval', (array) wc_get_orders( array( 'billing_email' => $email, 'limit' => -1, 'return' => 'ids' ) ) );
			foreach ( $oids as $oid ) {
				$o = wc_get_order( $oid );
				if ( $o && $o->get_meta( '_vl_vid' ) ) {
					$vids[] = (string) $o->get_meta( '_vl_vid' );
					$o->delete_meta_data( '_vl_vid' );
					$o->delete_meta_data( '_vl_sid' );
					$o->save_meta_data();
				}
			}
		}
		if ( $uids ) {
			$in    = implode( ',', $uids );
			$extra = $wpdb->get_col( 'SELECT DISTINCT visitor_id FROM ' . VL_DB::t( 'sessions' ) . " WHERE user_id IN ({$in})" ); // phpcs:ignore
			$vids  = array_merge( $vids, (array) $extra );
		}
		$vids = array_values( array_unique( array_filter( $vids, function ( $v ) {
			return preg_match( '/^[a-f0-9]{32}$/', $v );
		} ) ) );

		$removed = false;
		foreach ( array( 'events', 'carts' ) as $tb ) {
			$t = VLW_DB::t( $tb );
			if ( $uids ) {
				$removed = ( $wpdb->query( "DELETE FROM {$t} WHERE user_id IN (" . implode( ',', $uids ) . ')' ) > 0 ) || $removed; // phpcs:ignore
			}
			if ( $vids ) {
				$ph      = implode( ',', array_fill( 0, count( $vids ), '%s' ) );
				$removed = ( $wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE visitor_id IN ({$ph})", $vids ) ) > 0 ) || $removed; // phpcs:ignore
			}
		}
		$ot       = VLW_DB::t( 'orders' );
		$retained = false;
		if ( $oids ) {
			$retained = $wpdb->query( "UPDATE {$ot} SET visitor_id = '', session_id = 0, user_id = 0 WHERE order_id IN (" . implode( ',', $oids ) . ')' ) > 0; // phpcs:ignore
		}
		if ( $uids ) {
			$retained = ( $wpdb->query( "UPDATE {$ot} SET visitor_id = '', session_id = 0, user_id = 0 WHERE user_id IN (" . implode( ',', $uids ) . ')' ) > 0 ) || $retained; // phpcs:ignore
		}
		return array(
			'items_removed'  => $removed,
			'items_retained' => $retained,
			'messages'       => $retained ? array( __( 'Order totals are kept for accounting but were unlinked from the visitor and user.', 'visitorlens' ) ) : array(),
			'done'           => true,
		);
	}
}
