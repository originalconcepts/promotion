<?php
/**
 * Usage / redemption tracking.
 *
 * Records which promotions were redeemed on which orders. Powers:
 *   - per-customer limit enforcement,
 *   - the dashboard metrics (redemptions / revenue / discounts), and
 *   - the future upstream report to Giorgio (reported_to_giorgio flag).
 *
 * @package PromoEngine
 */

namespace PromoEngine;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Usage {

	/** @var array Per-request memo of has_prior_order(), keyed by identity. */
	private static $prior_memo = array();

	/**
	 * Has this customer already hit the per-customer cap for this promotion?
	 *
	 * @param Promotion $promotion
	 * @param int       $customer_id
	 * @param string    $email
	 */
	public static function customer_reached_limit( Promotion $promotion, $customer_id, $email ) {
		if ( ! $promotion->limit_per_customer ) {
			return false;
		}
		$identity = Restrictions::identity_from_context( array( 'customer_id' => $customer_id, 'customer_email' => $email ) );
		if ( empty( $identity['ids'] ) && empty( $identity['emails'] ) ) {
			return false; // guest with no email yet — can't cap reliably pre-checkout.
		}
		return self::redemptions( array( (int) $promotion->id ), $identity ) >= (int) $promotion->limit_per_customer;
	}

	/**
	 * WHERE fragment matching a shopper by user id OR any of their emails — so a
	 * customer who once ordered as a guest, or whose billing email differs from
	 * the account's, is still recognised.
	 *
	 * @param array $identity ids + emails (Restrictions).
	 * @param array $params   Prepared-statement params, appended to.
	 * @return string '' when the identity is empty.
	 */
	private static function identity_sql( array $identity, array &$params ) {
		$parts = array();
		$ids   = array_values( array_filter( array_map( 'intval', isset( $identity['ids'] ) ? (array) $identity['ids'] : array() ) ) );
		$mails = array_values( array_filter( isset( $identity['emails'] ) ? (array) $identity['emails'] : array() ) );
		if ( $ids ) {
			$parts[] = 'customer_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')';
			$params  = array_merge( $params, $ids );
		}
		if ( $mails ) {
			$parts[] = 'LOWER(customer_email) IN (' . implode( ',', array_fill( 0, count( $mails ), '%s' ) ) . ')';
			$params  = array_merge( $params, $mails );
		}
		return $parts ? '(' . implode( ' OR ', $parts ) . ')' : '';
	}

	/**
	 * How many orders of this shopper carried any of these promotions.
	 *
	 * @param int[] $promotion_ids Promotion ids.
	 * @param array $identity      ids + emails.
	 * @return int
	 */
	public static function redemptions( array $promotion_ids, array $identity ) {
		global $wpdb;
		$promotion_ids = array_values( array_filter( array_map( 'intval', $promotion_ids ) ) );
		$params        = $promotion_ids;
		$who           = self::identity_sql( $identity, $params );
		$count         = 0;
		if ( $promotion_ids && '' !== $who ) {
			$table = Installer::usage_table();
			$sql   = "SELECT COUNT(DISTINCT order_id) FROM {$table} WHERE promotion_id IN (" . implode( ',', array_fill( 0, count( $promotion_ids ), '%d' ) ) . ") AND {$who}";
			$count = (int) $wpdb->get_var( $wpdb->prepare( $sql, $params ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		return (int) apply_filters( 'promeng_redemptions', $count, $promotion_ids, $identity );
	}

	/**
	 * The first of these promotions this shopper redeemed (0 = none).
	 *
	 * @param int[] $promotion_ids Promotion ids.
	 * @param array $identity      ids + emails.
	 * @return int
	 */
	public static function first_redeemed( array $promotion_ids, array $identity ) {
		global $wpdb;
		$promotion_ids = array_values( array_filter( array_map( 'intval', $promotion_ids ) ) );
		$params        = $promotion_ids;
		$who           = self::identity_sql( $identity, $params );
		$id            = 0;
		if ( $promotion_ids && '' !== $who ) {
			$table = Installer::usage_table();
			$sql   = "SELECT promotion_id FROM {$table} WHERE promotion_id IN (" . implode( ',', array_fill( 0, count( $promotion_ids ), '%d' ) ) . ") AND {$who} ORDER BY id ASC LIMIT 1";
			$id    = (int) $wpdb->get_var( $wpdb->prepare( $sql, $params ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		return (int) apply_filters( 'promeng_first_redeemed', $id, $promotion_ids, $identity );
	}

	/**
	 * Has this shopper placed an order before? Unpaid, failed, cancelled,
	 * refunded and draft orders do not count; every other status does.
	 *
	 * @param array $identity ids + emails.
	 * @return bool
	 */
	public static function has_prior_order( array $identity ) {
		$key = md5( (string) json_encode( $identity ) ); // internal key only
		if ( ! isset( self::$prior_memo[ $key ] ) ) {
			$has = false;
			if ( function_exists( 'wc_get_orders' ) && function_exists( 'wc_get_order_statuses' ) ) {
				$statuses = array_values( array_diff( array_keys( wc_get_order_statuses() ), array( 'wc-pending', 'wc-failed', 'wc-cancelled', 'wc-refunded', 'wc-checkout-draft' ) ) );
				foreach ( isset( $identity['ids'] ) ? (array) $identity['ids'] : array() as $id ) {
					if ( wc_get_orders( array( 'customer_id' => (int) $id, 'status' => $statuses, 'limit' => 1, 'return' => 'ids' ) ) ) {
						$has = true;
						break;
					}
				}
				if ( ! $has ) {
					foreach ( isset( $identity['emails'] ) ? (array) $identity['emails'] : array() as $email ) {
						if ( wc_get_orders( array( 'billing_email' => $email, 'status' => $statuses, 'limit' => 1, 'return' => 'ids' ) ) ) {
							$has = true;
							break;
						}
					}
				}
			}
			self::$prior_memo[ $key ] = $has;
		}
		return (bool) apply_filters( 'promeng_has_prior_order', self::$prior_memo[ $key ], $identity );
	}

	/** Forget memoised prior-order answers (Restrictions::reset()). */
	public static function reset_memo() {
		self::$prior_memo = array();
	}

	/**
	 * Aggregate stats for a promotion: number of redemptions, total discount
	 * given, and revenue from the orders that used it.
	 *
	 * @param int $promotion_id
	 * @return array{redemptions:int,discount:float,revenue:float}
	 */
	public static function stats( $promotion_id, $from = null, $to = null ) {
		global $wpdb;
		$table        = Installer::usage_table();
		$promotion_id = (int) $promotion_id;

		$where  = 'promotion_id = %d';
		$params = array( $promotion_id );
		if ( $from ) {
			$where   .= ' AND created_at >= %s';
			$params[] = $from;
		}
		if ( $to ) {
			$where   .= ' AND created_at <= %s';
			$params[] = $to;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT order_id, discount_amount FROM {$table} WHERE {$where}", $params ), ARRAY_A );

		$redemptions = is_array( $rows ) ? count( $rows ) : 0;
		$discount    = 0.0;
		$order_ids   = array();
		foreach ( (array) $rows as $r ) {
			$discount                       += (float) $r['discount_amount'];
			$order_ids[ (int) $r['order_id'] ] = true;
		}
		$revenue = 0.0;
		foreach ( array_keys( $order_ids ) as $oid ) {
			$order = wc_get_order( $oid );
			if ( $order ) {
				$revenue += (float) $order->get_total();
			}
		}
		return array(
			'redemptions' => $redemptions,
			'orders'      => count( $order_ids ),
			'discount'    => $discount,
			'revenue'     => $revenue,
		);
	}

	/**
	 * Earliest recorded usage date for a promotion (fallback for created_at).
	 *
	 * @param int $promotion_id
	 * @return string|null Y-m-d H:i:s or null.
	 */
	public static function first_usage_date( $promotion_id ) {
		global $wpdb;
		$table = Installer::usage_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$date = $wpdb->get_var( $wpdb->prepare( "SELECT MIN(created_at) FROM {$table} WHERE promotion_id = %d", (int) $promotion_id ) );
		return ( $date && 0 !== strpos( (string) $date, '0000' ) ) ? (string) $date : null;
	}

	/**
	 * Distinct order IDs that redeemed a promotion.
	 *
	 * @param int $promotion_id
	 * @return int[]
	 */
	public static function order_ids( $promotion_id ) {
		global $wpdb;
		$table = Installer::usage_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT order_id FROM {$table} WHERE promotion_id = %d", (int) $promotion_id ) );
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Record redemptions for an order. Hooked on order processing/completion.
	 *
	 * The discount breakdown per promotion is stored on the order meta at
	 * checkout time (see Cart::store_applied_on_order) so we can attribute the
	 * saved amount accurately here.
	 *
	 * @param int $order_id
	 */
	public static function record_for_order( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		// Idempotency: don't double-record.
		if ( $order->get_meta( '_promeng_usage_recorded' ) ) {
			return;
		}

		$applied = $order->get_meta( '_promeng_applied' );
		$applied = is_array( $applied ) ? $applied : array();
		// Coupon-required discount promotions are applied by WooCommerce, not the
		// engine, so they travel separately (Cart::store_applied_on_order). Their
		// rows are what per-customer limits and exclusive groups count.
		$coupons = $order->get_meta( '_promeng_applied_coupons' );
		if ( is_array( $coupons ) ) {
			$applied += $coupons;
		}
		if ( empty( $applied ) ) {
			return;
		}

		global $wpdb;
		$table = Installer::usage_table();

		foreach ( $applied as $promotion_id => $info ) {
			$wpdb->insert(
				$table,
				array(
					'promotion_id'        => (int) $promotion_id,
					'order_id'            => (int) $order_id,
					'customer_id'         => (int) $order->get_customer_id(),
					'customer_email'      => $order->get_billing_email(),
					'channel'             => 'app' === $order->get_meta( '_promeng_channel' ) ? 'app' : 'web',
					'discount_amount'     => isset( $info['saved'] ) ? (float) $info['saved'] : 0.0,
					'reported_to_giorgio' => 0,
					'created_at'          => current_time( 'mysql' ),
				)
			);
		}

		$order->update_meta_data( '_promeng_usage_recorded', 1 );
		$order->save();
		Restrictions::reset(); // this customer now has an order: later checks in the same process must see it.

		do_action( 'promeng_usage_recorded', $order_id );
	}

	/**
	 * Usage rows not yet reported to Giorgio, joined with the promotion's
	 * external id (Giorgio identifies promotions by external_id, not our id).
	 *
	 * @param int $limit Max rows per batch.
	 * @return array
	 */
	public static function pending( $limit = 100 ) {
		global $wpdb;
		$usage = Installer::usage_table();
		$promo = Installer::promotions_table();
		$limit = max( 1, (int) $limit );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT u.*, p.external_id, p.name AS promotion_name
				 FROM {$usage} u
				 LEFT JOIN {$promo} p ON p.id = u.promotion_id
				 WHERE u.reported_to_giorgio = 0
				 ORDER BY u.id ASC
				 LIMIT %d",
				$limit
			),
			ARRAY_A
		);
	}

	/**
	 * Mark usage rows as reported to Giorgio.
	 *
	 * @param int[] $ids
	 */
	public static function mark_reported( array $ids ) {
		$ids = array_filter( array_map( 'intval', $ids ) );
		if ( empty( $ids ) ) {
			return;
		}
		global $wpdb;
		$usage        = Installer::usage_table();
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE {$usage} SET reported_to_giorgio = 1 WHERE id IN ({$placeholders})", $ids ) );
	}
}
