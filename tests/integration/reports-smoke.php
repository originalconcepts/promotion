<?php
/**
 * Analytics smoke test (0.12.6), run ON a WordPress site with WooCommerce
 * 10.3+ and the plugin active and licensed (or Giorgio-connected):
 *
 *     wp eval-file tests/integration/reports-smoke.php
 *     wp eval-file - < tests/integration/reports-smoke.php      (file not on the server)
 *
 * Three products and three promotions of its own: an automatic 10%, a coupon
 * 10% ("rpt-smoke-10") and a coupon buy-2-pay-150 ("rpt-smoke-bxpy"). One
 * order each, made through the real checkout code (pending, cash on
 * delivery), imported into Analytics the way WooCommerce does. Checked: each
 * order has ONE lookup row per promotion, under the promotion's draft coupon
 * post, for what the order recorded as saved, and none under a negative id;
 * the coupon line carries that post's id; the Analytics coupons report names
 * them; importing again changes nothing; recalculating the coupon order keeps
 * its total; the automatic promotion's name typed as a code is refused. Then
 * our rows are taken away (WooCommerce's own sync without our hook) and the
 * backfill puts them back. Everything written is removed.
 *
 * Outgoing HTTP and email are blocked for the whole run, and the orders never
 * leave "pending", so nothing reaches a gateway, Giorgio or a customer.
 */

if ( ! defined( 'ABSPATH' ) ) {
	if ( PHP_SAPI !== 'cli' ) {
		exit( "cli only\n" );
	}
	$promeng_wp_load = getenv( 'PROMENG_WP_LOAD' ) ?: dirname( __DIR__, 5 ) . '/wp-load.php';
	require $promeng_wp_load;
}

add_filter( 'pre_http_request', function () { return new WP_Error( 'promeng_smoke', 'blocked by the smoke test' ); }, 1 );
add_filter( 'pre_wp_mail', '__return_false', 1 );

use Automattic\WooCommerce\Internal\Admin\Schedulers\OrdersScheduler;
use PromoEngine\Reports;
use PromoEngine\Repository;

global $wpdb;
$lookup = $wpdb->prefix . 'wc_order_coupon_lookup';
$fail   = 0;
$pass   = 0;
$check  = function ( $ok, $what, $detail = '' ) use ( &$fail, &$pass ) {
	if ( $ok ) {
		++$pass;
		echo "  ok    {$what}\n";
	} else {
		++$fail;
		echo "  FAIL  {$what}" . ( '' !== $detail ? " — {$detail}" : '' ) . "\n";
	}
};

$map_before = get_option( Reports::MAP_OPTION, null );
$made       = array( 'products' => array(), 'promos' => array(), 'orders' => array() );
$admins     = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ids' ) );
wp_set_current_user( $admins ? (int) $admins[0] : 0 );

$rows_of = function ( $order_id ) use ( $wpdb, $lookup ) {
	$out = array();
	foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT coupon_id, discount_amount FROM {$lookup} WHERE order_id = %d ORDER BY coupon_id", $order_id ), ARRAY_A ) as $r ) { // phpcs:ignore
		$out[ (int) $r['coupon_id'] ] = round( (float) $r['discount_amount'], 2 );
	}
	return $out;
};
$saved_of = function ( $order_id, $promo_id ) {
	$a = wc_get_order( $order_id )->get_meta( '_promeng_applied' );
	return isset( $a[ $promo_id ]['saved'] ) ? round( (float) $a[ $promo_id ]['saved'], 2 ) : null;
};
$place = function ( $pid, $qty, $code = '' ) use ( &$made ) {
	if ( ! WC()->cart ) {
		wc_load_cart();
	}
	WC()->cart->empty_cart();
	WC()->cart->remove_coupons();
	WC()->cart->add_to_cart( $pid, $qty );
	if ( $code ) {
		WC()->cart->apply_coupon( $code );
	}
	WC()->cart->calculate_totals();
	$id = WC()->checkout()->create_order(
		array(
			'payment_method'     => 'cod',
			'billing_first_name' => 'Reports',
			'billing_last_name'  => 'Smoke',
			'billing_email'      => 'reports-smoke@example.invalid',
			'billing_phone'      => '0500000000',
		)
	);
	WC()->cart->empty_cart();
	WC()->cart->remove_coupons();
	if ( is_wp_error( $id ) ) {
		throw new Exception( 'create_order: ' . $id->get_error_message() );
	}
	$made['orders'][] = (int) $id;
	OrdersScheduler::import( (int) $id );
	return (int) $id;
};

try {
	// ---- fixtures
	foreach ( array( 'auto', 'code', 'bxpy' ) as $k ) {
		$p = new WC_Product_Simple();
		$p->set_name( "Reports smoke {$k}" );
		$p->set_regular_price( '100' );
		$p->set_status( 'publish' );
		$p->save();
		$made['products'][ $k ] = $p->get_id();
	}
	$base = array( 'active' => 1, 'customer_type' => 'all', 'channels' => array( 'web' ), 'show_label' => 0, 'source' => 'local', 'priority' => 1 );
	$made['promos']['auto'] = Repository::save( $base + array(
		'name'   => 'בדיקת דוחות אוטומטי',
		'type'   => 'discount',
		'config' => array( 'applies_to' => 'products', 'discount_type' => 'percent', 'discount_value' => 10, 'product_ids' => array( $made['products']['auto'] ), 'category_ids' => array(), 'excluded_product_ids' => array() ),
	) );
	$made['promos']['code'] = Repository::save( $base + array(
		'name'            => 'בדיקת דוחות קוד',
		'type'            => 'discount',
		'requires_coupon' => 1,
		'coupon_code'     => 'rpt-smoke-10',
		'config'          => array( 'applies_to' => 'products', 'discount_type' => 'percent', 'discount_value' => 10, 'product_ids' => array( $made['products']['code'] ), 'category_ids' => array(), 'excluded_product_ids' => array() ),
	) );
	$made['promos']['bxpy'] = Repository::save( $base + array(
		'name'            => 'בדיקת דוחות 2 ב-150',
		'type'            => 'buy_x_pay_y',
		'requires_coupon' => 1,
		'coupon_code'     => 'rpt-smoke-bxpy',
		'config'          => array( 'scope' => 'product', 'buy_quantity' => 2, 'pay_amount' => 150, 'product_ids' => array( $made['products']['bxpy'] ), 'category_ids' => array(), 'excluded_product_ids' => array() ),
	) );

	echo "orders\n";
	$o_auto = $place( $made['products']['auto'], 1 );
	$o_code = $place( $made['products']['code'], 1, 'rpt-smoke-10' );
	$o_bxpy = $place( $made['products']['bxpy'], 2, 'rpt-smoke-bxpy' );
	echo "  {$o_auto} {$o_code} {$o_bxpy}: totals " . wc_get_order( $o_auto )->get_total() . ' / ' . wc_get_order( $o_code )->get_total() . ' / ' . wc_get_order( $o_bxpy )->get_total() . "\n";

	$sh_auto = (int) Reports::coupon_id( $made['promos']['auto'] );
	$sh_code = (int) Reports::coupon_id( $made['promos']['code'] );
	$sh_bxpy = (int) Reports::coupon_id( $made['promos']['bxpy'] );
	$expect  = function () use ( $check, $rows_of, $saved_of, $o_auto, $o_code, $o_bxpy, $sh_auto, $sh_code, $sh_bxpy, $made ) {
		$r = $rows_of( $o_auto );
		$s = $saved_of( $o_auto, $made['promos']['auto'] );
		$check( isset( $r[ $sh_auto ] ) && abs( $r[ $sh_auto ] - $s ) < 0.01 && $s > 0, "automatic: one row under its coupon post, {$s}", wp_json_encode( $r ) );
		$check( ! array_filter( array_keys( $r ), function ( $k ) { return $k <= 0; } ), 'automatic: no unnamed row', wp_json_encode( $r ) );
		// The site's own promotions may apply to the test orders too: each of those must have a row of its own.
		$others = function ( $order_id, $own ) {
			$n = 0;
			foreach ( (array) wc_get_order( $order_id )->get_meta( '_promeng_applied' ) as $pid => $i ) {
				$n += ( (int) $pid !== (int) $own && (float) $i['saved'] > 0 ) ? 1 : 0;
			}
			return $n;
		};
		$r = $rows_of( $o_code );
		$n = $others( $o_code, $made['promos']['code'] );
		$check( isset( $r[ $sh_code ] ) && abs( $r[ $sh_code ] - 10 ) < 0.01 && 1 + $n === count( $r ) && ! array_filter( array_keys( $r ), function ( $k ) { return $k <= 0; } ), "coupon 10%: its row under its coupon post, 10 (+{$n} of the site's promotions), none unnamed", wp_json_encode( $r ) );
		$r = $rows_of( $o_bxpy );
		$s = $saved_of( $o_bxpy, $made['promos']['bxpy'] );
		$n = $others( $o_bxpy, $made['promos']['bxpy'] );
		$check( isset( $r[ $sh_bxpy ] ) && abs( $r[ $sh_bxpy ] - 50 ) < 0.01 && 1 + $n === count( $r ) && ! array_filter( array_keys( $r ), function ( $k ) { return $k <= 0; } ), "buy 2 pay 150 with a code: ONE row for it, 50 (recorded {$s}; +{$n} of the site's)", wp_json_encode( $r ) );
	};
	$expect();

	echo "coupon posts\n";
	foreach ( array( 'auto' => $sh_auto, 'code' => $sh_code, 'bxpy' => $sh_bxpy ) as $k => $id ) {
		$post = get_post( $id );
		$check( $post && 'shop_coupon' === $post->post_type && 'draft' === $post->post_status && 0.0 === (float) get_post_meta( $id, 'coupon_amount', true ), "{$k}: draft shop_coupon, amount 0 ({$id} \"" . ( $post ? $post->post_title : '' ) . '")' );
	}
	$check( 'בדיקת דוחות אוטומטי' === get_post( $sh_auto )->post_title, 'automatic: named after the promotion' );
	$check( 'rpt-smoke-10' === get_post( $sh_code )->post_title, 'coupon: named after its code' );
	$info = json_decode( (string) current( wc_get_order( $o_code )->get_items( 'coupon' ) )->get_meta( 'coupon_info' ), true );
	$check( isset( $info[0] ) && (int) $info[0] === $sh_code && 'rpt-smoke-10' === $info[1] && 'percent' === $info[2], 'coupon line: coupon_info carries the post id, code and type unchanged', wp_json_encode( $info ) );

	echo "analytics report\n";
	$req = new WP_REST_Request( 'GET', '/wc-analytics/reports/coupons' );
	$req->set_query_params( array( 'extended_info' => true, 'coupons' => array( $sh_auto, $sh_code, $sh_bxpy ), 'after' => gmdate( 'Y-m-d\T00:00:00', time() - DAY_IN_SECONDS ), 'before' => gmdate( 'Y-m-d\T23:59:59', time() + DAY_IN_SECONDS ), 'per_page' => 10 ) );
	$res   = rest_do_request( $req );
	$names = array();
	foreach ( (array) $res->get_data() as $row ) {
		$names[ (int) $row['coupon_id'] ] = isset( $row['extended_info']['code'] ) ? $row['extended_info']['code'] : '?';
	}
	$check( 200 === $res->get_status() && 3 === count( $names ) && ! in_array( '(Deleted)', $names, true ), 'coupons report: the three promotions, each by name', $res->get_status() . ' ' . wp_json_encode( $names, JSON_UNESCAPED_UNICODE ) );

	echo "again\n";
	OrdersScheduler::import( $o_auto );
	OrdersScheduler::import( $o_code );
	OrdersScheduler::import( $o_bxpy );
	$expect();

	echo "not redeemable, recalculation\n";
	wc_load_cart();
	WC()->cart->empty_cart();
	WC()->cart->add_to_cart( $made['products']['auto'], 1 );
	$check( false === WC()->cart->apply_coupon( 'בדיקת דוחות אוטומטי' ) && ! WC()->cart->get_coupons(), "the automatic promotion's name typed as a code is refused" );
	wc_clear_notices();
	WC()->cart->empty_cart();
	$rows_before_recalc = $rows_of( $o_code );
	$order  = wc_get_order( $o_code );
	$before = (float) $order->get_total();
	$order->recalculate_coupons();
	$order->save();
	$after = (float) wc_get_order( $o_code )->get_total();
	$check( abs( $before - $after ) < 0.01, "recalculating the coupon order keeps its total ({$before} → {$after})" );
	OrdersScheduler::import( $o_code );
	$check( $rows_of( $o_code ) === $rows_before_recalc, 'after recalculation: the same rows', wp_json_encode( $rows_of( $o_code ) ) );

	echo "backfill\n";
	remove_action( 'woocommerce_order_scheduler_after_import_order', array( Reports::class, 'sync_order_and_flush' ), 10 );
	foreach ( array( $o_auto, $o_code, $o_bxpy ) as $id ) {
		// As an order of before 0.12.6: the coupon line without the post id, and WooCommerce's sync only.
		if ( $id === $o_code || $id === $o_bxpy ) {
			$o = wc_get_order( $id );
			foreach ( $o->get_items( 'coupon' ) as $item ) {
				$i    = json_decode( (string) $item->get_meta( 'coupon_info' ), true );
				$i[0] = 0;
				$item->update_meta_data( 'coupon_info', wp_json_encode( $i ) );
				$item->save();
			}
		}
		OrdersScheduler::import( $id );
	}
	add_action( 'woocommerce_order_scheduler_after_import_order', array( Reports::class, 'sync_order_and_flush' ), 10, 1 );
	$old_state = array( $rows_of( $o_auto ), $rows_of( $o_code ), $rows_of( $o_bxpy ) );
	$check( array( -1 ) === array_keys( $old_state[1] ) && ! $old_state[0], 'old state reproduced: the code under -1, the automatic one absent', wp_json_encode( $old_state ) );
	$since = wp_date( 'Y-m-d' );
	$dry   = Reports::run_backfill( $since, true );
	$check( array( $rows_of( $o_auto ), $rows_of( $o_code ), $rows_of( $o_bxpy ) ) === $old_state && $dry['added'] > 0, 'dry run: writes nothing', wp_json_encode( $dry, JSON_UNESCAPED_UNICODE ) );
	$real = Reports::run_backfill( $since, false );
	echo '  backfill: ' . wp_json_encode( $real, JSON_UNESCAPED_UNICODE ) . "\n";
	$check( abs( $dry['added'] - $real['added'] ) < 0.01 && $dry['orders'] === $real['orders'], 'dry run predicted the real run', $dry['added'] . ' / ' . $real['added'] );
	$expect();
	$again = Reports::run_backfill( $since, false );
	$check( abs( $again['added'] ) < 0.01, 'backfill again: adds nothing', wp_json_encode( $again, JSON_UNESCAPED_UNICODE ) );
} catch ( Throwable $e ) {
	++$fail;
	echo '  FAIL  ' . get_class( $e ) . ': ' . $e->getMessage() . ' @ ' . basename( $e->getFile() ) . ':' . $e->getLine() . "\n";
} finally {
	// ---- cleanup
	foreach ( $made['orders'] as $id ) {
		$o = wc_get_order( $id );
		if ( $o ) {
			$o->delete( true );
		}
		$wpdb->delete( $lookup, array( 'order_id' => $id ) );
		$wpdb->delete( $wpdb->prefix . 'wc_order_stats', array( 'order_id' => $id ) );
		$wpdb->delete( $wpdb->prefix . 'wc_order_product_lookup', array( 'order_id' => $id ) );
	}
	$map = get_option( Reports::MAP_OPTION, array() );
	foreach ( $made['promos'] as $pid ) {
		if ( ! empty( $map[ $pid ] ) && (int) get_post_meta( (int) $map[ $pid ], Reports::POST_META, true ) === (int) $pid ) {
			wp_delete_post( (int) $map[ $pid ], true );
		}
		if ( empty( $made['site_promos'] ) || ! in_array( (int) $pid, $made['site_promos'], true ) ) {
			Repository::delete( $pid );
		}
	}
	// Coupon posts made during the run for the site's own promotions (not there before): removed, so the site is as it was.
	foreach ( array_diff_key( (array) get_option( Reports::MAP_OPTION, array() ), (array) $map_before, array_flip( $made['promos'] ) ) as $pid => $cid ) {
		if ( (int) get_post_meta( (int) $cid, Reports::POST_META, true ) === (int) $pid ) {
			wp_delete_post( (int) $cid, true );
		}
		$made['promos'][] = (int) $pid; // drop its map entry below (the promotion itself is the site's: not deleted).
		$made['site_promos'][] = (int) $pid;
	}
	foreach ( $made['products'] as $pid ) {
		wp_delete_post( $pid, true );
	}
	if ( null === $map_before ) {
		$keep = array_diff_key( (array) get_option( Reports::MAP_OPTION, array() ), array_flip( $made['promos'] ) );
		$keep ? update_option( Reports::MAP_OPTION, $keep, false ) : delete_option( Reports::MAP_OPTION );
	} else {
		update_option( Reports::MAP_OPTION, array_diff_key( (array) get_option( Reports::MAP_OPTION, array() ), array_flip( $made['promos'] ) ) + (array) $map_before, false );
	}
	if ( class_exists( '\Automattic\WooCommerce\Admin\API\Reports\Cache' ) ) {
		\Automattic\WooCommerce\Admin\API\Reports\Cache::invalidate();
	}
	$left = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE 'Reports smoke %' OR post_title LIKE 'rpt-smoke%' OR post_title LIKE 'בדיקת דוחות%'" ); // phpcs:ignore
	echo "cleanup: leftover posts {$left}\n";
}

echo "\n{$pass} passed, {$fail} failed\n";
