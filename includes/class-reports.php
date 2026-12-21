<?php
/**
 * WooCommerce Analytics: the promotions' discounts in the reports.
 *
 * Analytics counts a discount only when it is a row of wc_order_coupon_lookup
 * (order, coupon post, amount), and names it after that coupon post. Our
 * discounts never were: an automatic promotion lowers the line price and adds
 * no coupon line, and a coupon promotion is a virtual coupon (id 0), which
 * Analytics stores as -1 ("(Deleted)", no name). So "Coupons" and "Gross
 * sales" missed them, though the orders and the amounts paid were right.
 *
 * Here every promotion gets a coupon post of its own, used only as a name for
 * the reports: a draft (WooCommerce only finds published coupons by code, so
 * it can never be redeemed), amount 0, marked with _promeng_promotion_id. When
 * a store coupon with the promotion's code already exists, that one is used and
 * nothing is created. Then:
 *
 * - a coupon promotion's order line carries that post's id in coupon_info, so
 *   WooCommerce itself writes the row under the right name;
 * - after WooCommerce has synced an order into Analytics (which deletes every
 *   row that is not one of the order's coupon lines), the promotions recorded
 *   on the order (_promeng_applied) are added as rows, and a coupon line of
 *   ours that WooCommerce stored as -N is moved to its post. A coupon
 *   promotion of the buy-X-pay-Y kind already has a line (discount 0): its row
 *   gets the promotion's saving, and no second row is added.
 *
 * Nothing here changes an order, its totals or what the gateway and Giorgio
 * receive: only the Analytics lookup table and the coupon posts used as names.
 *
 * Past orders: `wp promeng reports-backfill` (see run_backfill()).
 *
 * @package PromoEngine
 */

namespace PromoEngine;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Reports {

	const MAP_OPTION = 'promeng_report_coupons';
	const POST_META  = '_promeng_promotion_id';

	/** @var array|null promotion id => coupon post id */
	private static $map = null;

	/** @var array|null lower-case coupon code => promotion id, for every promotion with a code */
	private static $codes = null;

	public static function boot() {
		add_action( 'woocommerce_checkout_create_order_coupon_item', array( __CLASS__, 'name_coupon_line' ), 20, 4 );
		// WooCommerce 10.3+: fires after an order was imported into the Analytics tables (also on "Import historical data").
		add_action( 'woocommerce_order_scheduler_after_import_order', array( __CLASS__, 'sync_order_and_flush' ), 10, 1 );
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
			\WP_CLI::add_command( 'promeng reports-backfill', array( __CLASS__, 'cli_backfill' ) );
		}
	}

	/* ------------------------------------------------------------------ */
	/* The coupon posts used as names                                     */
	/* ------------------------------------------------------------------ */

	private static function map() {
		if ( null === self::$map ) {
			$map       = get_option( self::MAP_OPTION, array() );
			self::$map = is_array( $map ) ? $map : array();
		}
		return self::$map;
	}

	/**
	 * Lower-case code => promotion id, for every promotion that has a code (active or not:
	 * an old order may carry the code of a promotion that has since ended).
	 */
	private static function codes() {
		if ( null === self::$codes ) {
			self::$codes = array();
			foreach ( Repository::all() as $p ) {
				if ( $p->coupon_code ) {
					$code = wc_format_coupon_code( $p->coupon_code );
					if ( '' !== $code && ! isset( self::$codes[ $code ] ) ) {
						self::$codes[ $code ] = (int) $p->id;
					}
				}
			}
		}
		return self::$codes;
	}

	/**
	 * The coupon post that names a promotion in the reports, created when missing.
	 *
	 * @param int    $promotion_id Promotion id.
	 * @param string $name         Fallback name (from the order) when the promotion was deleted.
	 * @param string $code         Fallback coupon code (from the order).
	 * @param bool   $create       false (dry run): create nothing, and answer 'new:<id>' when a post would be created.
	 * @return int|string Coupon post id, 0 when none could be had.
	 */
	public static function coupon_id( $promotion_id, $name = '', $code = '', $create = true ) {
		$promotion_id = (int) $promotion_id;
		if ( $promotion_id <= 0 ) {
			return 0;
		}
		$promotion = Repository::find( $promotion_id );
		if ( $promotion ) {
			$name = (string) $promotion->name;
			$code = (string) $promotion->coupon_code;
		}
		$code  = wc_format_coupon_code( (string) $code );
		$title = '' !== $code ? $code : trim( wp_strip_all_tags( (string) $name ) );
		if ( '' === $title ) {
			/* translators: %d: promotion id */
			$title = sprintf( __( 'Promotion #%d', 'promotion-engine' ), $promotion_id );
		}

		$map = self::map();
		if ( ! empty( $map[ $promotion_id ] ) ) {
			$post = get_post( (int) $map[ $promotion_id ] );
			if ( $post && 'shop_coupon' === $post->post_type && 'trash' !== $post->post_status ) {
				// Ours: keep the name in step with the promotion's (a store coupon of the same code is left alone).
				if ( $create && (int) get_post_meta( $post->ID, self::POST_META, true ) === $promotion_id && $post->post_title !== $title && $promotion ) {
					wp_update_post( array( 'ID' => $post->ID, 'post_title' => $title ) );
				}
				return (int) $post->ID;
			}
		}

		$id = 0;
		if ( '' !== $code ) {
			$id = (int) wc_get_coupon_id_by_code( $code ); // a store coupon of that code: report under it.
		}
		if ( ! $id ) {
			$found = get_posts(
				array(
					'post_type'      => 'shop_coupon',
					'post_status'    => 'any',
					'posts_per_page' => 1,
					'fields'         => 'ids',
					'meta_key'       => self::POST_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_query_meta_key
					'meta_value'     => $promotion_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_query_meta_value
				)
			);
			$id = $found ? (int) $found[0] : 0;
		}
		if ( ! $id && ! $create ) {
			return 'new:' . $promotion_id;
		}
		if ( ! $id ) {
			$id = wp_insert_post(
				array(
					'post_type'    => 'shop_coupon',
					'post_status'  => 'draft', // never published: wc_get_coupon_id_by_code() only finds published coupons.
					'post_title'   => $title,
					'post_excerpt' => __( 'Created by the promotions plugin so that WooCommerce reports show this promotion by name. Not active, gives no discount: edit the promotion in the promotions plugin.', 'promotion-engine' ),
					'meta_input'   => array(
						self::POST_META => $promotion_id,
						'discount_type' => 'fixed_cart',
						'coupon_amount' => '0',
						'usage_count'   => '0',
					),
				),
				true
			);
			if ( is_wp_error( $id ) ) {
				return 0;
			}
		}
		if ( $create ) {
			$map[ $promotion_id ] = (int) $id;
			self::$map            = $map;
			update_option( self::MAP_OPTION, $map, false );
		}
		return (int) $id;
	}

	/* ------------------------------------------------------------------ */
	/* New orders: the coupon line of a coupon promotion                  */
	/* ------------------------------------------------------------------ */

	/**
	 * Give our virtual coupon's order line the id of its coupon post (coupon_info[0]),
	 * so Analytics names it. Only the id changes; code, type and amount stay as they were.
	 *
	 * @param \WC_Order_Item_Coupon $item
	 * @param string                $code
	 * @param \WC_Coupon            $coupon
	 * @param \WC_Order             $order
	 */
	public static function name_coupon_line( $item, $code, $coupon, $order ) {
		if ( ! $item instanceof \WC_Order_Item_Coupon || ! $coupon instanceof \WC_Coupon || $coupon->get_id() ) {
			return; // a real store coupon already has its id.
		}
		$codes = self::codes();
		$code  = wc_format_coupon_code( (string) $code );
		if ( ! isset( $codes[ $code ] ) ) {
			return; // a virtual coupon of some other plugin.
		}
		$id = self::coupon_id( $codes[ $code ] );
		if ( ! $id ) {
			return;
		}
		$info = json_decode( (string) $item->get_meta( 'coupon_info', true ), true );
		if ( ! is_array( $info ) || ! $info ) {
			return;
		}
		$info[0] = $id;
		$item->update_meta_data( 'coupon_info', wp_json_encode( $info ) );
	}

	/* ------------------------------------------------------------------ */
	/* The Analytics rows of an order                                     */
	/* ------------------------------------------------------------------ */

	/**
	 * Rows this order should have for our promotions, and the WooCommerce rows they replace.
	 *
	 * @param \WC_Order $order
	 * @param bool      $create false (dry run): create no coupon posts (ids of posts still to be created are 'new:<id>').
	 * @return array { rows: coupon_id => amount, replace: old coupon ids to delete, names: coupon_id => label }
	 */
	public static function plan( $order, $create = true ) {
		$out = array( 'rows' => array(), 'replace' => array(), 'names' => array() );
		if ( ! $order instanceof \WC_Order || 'shop_order' !== $order->get_type() ) {
			return $out;
		}
		$codes    = self::codes();
		$decimals = wc_get_price_decimals();

		// The order's coupon lines, with the id WooCommerce stored each under (same rule as its sync).
		$lines   = array();
		$deleted = 0;
		foreach ( $order->get_items( 'coupon' ) as $item ) {
			$stored = 0;
			$info   = json_decode( (string) $item->get_meta( 'coupon_info', true ), true );
			if ( is_array( $info ) && isset( $info[0] ) ) {
				$stored = (int) $info[0];
			} else {
				$data   = $item->get_meta( 'coupon_data', true );
				$stored = isset( $data['id'] ) ? (int) $data['id'] : (int) wc_get_coupon_id_by_code( $item->get_code() );
			}
			if ( ! $stored ) {
				$stored = -1 * ( ++$deleted );
			}
			$lines[ wc_format_coupon_code( $item->get_code() ) ] = array(
				'stored'   => $stored,
				'discount' => (float) $item->get_discount(),
			);
		}

		// Our coupon lines: under their coupon post, at the line's discount.
		$by_code = array();
		foreach ( $lines as $code => $line ) {
			if ( ! isset( $codes[ $code ] ) ) {
				continue;
			}
			$id = self::coupon_id( $codes[ $code ], '', '', $create );
			if ( ! $id ) {
				continue;
			}
			$by_code[ $code ] = $id;
			if ( $line['stored'] !== $id ) {
				$out['replace'][] = $line['stored'];
			}
			$out['rows'][ $id ]  = round( $line['discount'], $decimals );
			$out['names'][ $id ] = $code;
		}

		// The promotions recorded on the order.
		$applied = $order->get_meta( '_promeng_applied' );
		if ( is_array( $applied ) ) {
			foreach ( $applied as $promotion_id => $info ) {
				$saved = isset( $info['saved'] ) ? round( (float) $info['saved'], $decimals ) : 0.0;
				if ( $saved <= 0 ) {
					continue;
				}
				$code = isset( $info['coupon_code'] ) ? wc_format_coupon_code( (string) $info['coupon_code'] ) : '';
				if ( '' !== $code && isset( $by_code[ $code ] ) ) {
					// Its coupon line is already a row (a buy-X-pay-Y code carries 0 there): one row, the larger amount.
					$id                 = $by_code[ $code ];
					$out['rows'][ $id ] = max( $out['rows'][ $id ], $saved );
					continue;
				}
				$id = self::coupon_id( $promotion_id, isset( $info['name'] ) ? $info['name'] : '', $code, $create );
				if ( ! $id ) {
					continue;
				}
				$out['rows'][ $id ]  = round( ( isset( $out['rows'][ $id ] ) ? $out['rows'][ $id ] : 0 ) + $saved, $decimals );
				$out['names'][ $id ] = isset( $info['name'] ) ? (string) $info['name'] : (string) $promotion_id;
			}
		}
		return $out;
	}

	/**
	 * Write the order's rows (after WooCommerce wrote its own). Idempotent.
	 *
	 * @param int $order_id
	 * @return int Rows written.
	 */
	public static function sync_order( $order_id ) {
		global $wpdb;
		$order = wc_get_order( $order_id );
		if ( ! $order || 'shop_order' !== $order->get_type() || ! $order->get_date_created() ) {
			return 0;
		}
		$plan = self::plan( $order );
		if ( ! $plan['rows'] ) {
			return 0;
		}
		$table = $wpdb->prefix . 'wc_order_coupon_lookup';
		foreach ( array_unique( $plan['replace'] ) as $old ) {
			$wpdb->delete( $table, array( 'order_id' => $order->get_id(), 'coupon_id' => (int) $old ), array( '%d', '%d' ) );
		}
		$date    = $order->get_date_created( 'edit' )->date( 'Y-m-d H:i:s' ); // as WooCommerce writes it.
		$written = 0;
		foreach ( $plan['rows'] as $coupon_id => $amount ) {
			$ok = $wpdb->replace(
				$table,
				array(
					'order_id'        => $order->get_id(),
					'coupon_id'       => (int) $coupon_id,
					'discount_amount' => (float) $amount,
					'date_created'    => $date,
				),
				array( '%d', '%d', '%f', '%s' )
			);
			if ( false !== $ok ) {
				++$written;
			}
		}
		return $written;
	}

	/**
	 * After WooCommerce imported an order into Analytics: our rows, then the reports cache.
	 *
	 * @param int $order_id
	 */
	public static function sync_order_and_flush( $order_id ) {
		if ( self::sync_order( $order_id ) ) {
			self::flush_reports_cache();
		}
	}

	private static function flush_reports_cache() {
		if ( class_exists( '\Automattic\WooCommerce\Admin\API\Reports\Cache' ) ) {
			\Automattic\WooCommerce\Admin\API\Reports\Cache::invalidate();
		}
	}

	/* ------------------------------------------------------------------ */
	/* Past orders                                                        */
	/* ------------------------------------------------------------------ */

	/**
	 * Orders that may need rows: the ones a promotion was recorded on, and the ones whose
	 * coupon line Analytics stored as -N (our virtual coupons; others' are skipped by plan()).
	 *
	 * @param string $since Y-m-d, or '' for all.
	 * @return int[]
	 */
	public static function backfill_order_ids( $since = '' ) {
		global $wpdb;
		$args = array(
			'limit'    => -1,
			'return'   => 'ids',
			'type'     => 'shop_order',
			'status'   => 'any',
			'meta_key' => '_promeng_applied', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_query_meta_key
		);
		if ( $since ) {
			$args['date_created'] = '>=' . strtotime( $since . ' 00:00:00' );
		}
		$ids   = wc_get_orders( $args );
		$table = $wpdb->prefix . 'wc_order_coupon_lookup';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sql = "SELECT DISTINCT order_id FROM {$table} WHERE coupon_id <= 0";
		if ( $since ) {
			$sql .= $wpdb->prepare( ' AND date_created >= %s', $since . ' 00:00:00' );
		}
		$ids = array_merge( (array) $ids, array_map( 'intval', (array) $wpdb->get_col( $sql ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		sort( $ids );
		return $ids;
	}

	/**
	 * Add the missing rows to past orders.
	 *
	 * @param string $since   Y-m-d, or '' for all.
	 * @param bool   $dry_run Report only; write nothing (coupon posts are not created either).
	 * @return array { orders, rows, amount, by_name, replaced }
	 */
	public static function run_backfill( $since = '', $dry_run = false ) {
		global $wpdb;
		$table  = $wpdb->prefix . 'wc_order_coupon_lookup';
		$result = array( 'orders' => 0, 'rows' => 0, 'amount' => 0.0, 'added' => 0.0, 'by_name' => array(), 'replaced' => 0 );
		foreach ( self::backfill_order_ids( $since ) as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				continue;
			}
			// Only orders Analytics holds (a stats row): the rest are not in the reports at all.
			$in_stats = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_order_stats WHERE order_id = %d", $order_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( ! $in_stats ) {
				continue;
			}
			$before = (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(discount_amount),0) FROM {$table} WHERE order_id = %d", $order_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$plan = self::plan( $order, ! $dry_run );
			if ( ! $plan['rows'] ) {
				continue;
			}
			if ( ! $dry_run ) {
				self::sync_order( $order_id );
			}
			$after_rows = $plan['rows'];
			$after      = (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(discount_amount),0) FROM {$table} WHERE order_id = %d", $order_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			++$result['orders'];
			$result['rows']     += count( $after_rows );
			$result['replaced'] += count( $plan['replace'] );
			$result['amount']   += array_sum( $after_rows );
			$result['added']    += $dry_run ? ( self::planned_total( $order_id, $plan ) - $before ) : ( $after - $before );
			foreach ( $after_rows as $id => $amount ) {
				$label                       = isset( $plan['names'][ $id ] ) ? $plan['names'][ $id ] : (string) $id;
				$result['by_name'][ $label ] = ( isset( $result['by_name'][ $label ] ) ? $result['by_name'][ $label ] : 0 ) + $amount;
			}
		}
		if ( ! $dry_run ) {
			self::flush_reports_cache();
		}
		return $result;
	}

	/** Dry run: what the order's rows would sum to (its other rows stay, the replaced ones go). */
	private static function planned_total( $order_id, $plan ) {
		global $wpdb;
		$table = $wpdb->prefix . 'wc_order_coupon_lookup';
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT coupon_id, discount_amount FROM {$table} WHERE order_id = %d", $order_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$total = 0.0;
		foreach ( (array) $rows as $r ) {
			$id = (int) $r['coupon_id'];
			if ( in_array( $id, $plan['replace'], true ) || isset( $plan['rows'][ $id ] ) ) {
				continue;
			}
			$total += (float) $r['discount_amount'];
		}
		return $total + array_sum( $plan['rows'] );
	}

	/**
	 * Adds the promotions' discounts to WooCommerce Analytics for past orders.
	 *
	 * ## OPTIONS
	 *
	 * [--since=<date>]
	 * : Only orders created on or after this date (Y-m-d).
	 *
	 * [--dry-run]
	 * : Show what would be written; write nothing.
	 *
	 * ## EXAMPLES
	 *
	 *     wp promeng reports-backfill --since=2026-10-27 --dry-run
	 *
	 * @param array $args
	 * @param array $assoc
	 */
	public static function cli_backfill( $args, $assoc ) {
		$since = isset( $assoc['since'] ) ? (string) $assoc['since'] : '';
		if ( $since && ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $since ) ) {
			\WP_CLI::error( '--since must be Y-m-d' );
		}
		$dry = ! empty( $assoc['dry-run'] );
		$r   = self::run_backfill( $since, $dry );
		\WP_CLI::log( ( $dry ? '[dry run] ' : '' ) . sprintf( 'orders: %d, rows: %d (of them moved from an unnamed id: %d), promotions\' discounts in these rows: %s, added to "Coupons": %s', $r['orders'], $r['rows'], $r['replaced'], wc_format_decimal( $r['amount'], 2 ), wc_format_decimal( $r['added'], 2 ) ) );
		arsort( $r['by_name'] );
		foreach ( $r['by_name'] as $name => $amount ) {
			\WP_CLI::log( sprintf( '  %s: %s', $name, wc_format_decimal( $amount, 2 ) ) );
		}
		\WP_CLI::success( $dry ? 'nothing written' : 'done; the reports cache was cleared' );
	}
}
