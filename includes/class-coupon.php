<?php
/**
 * Coupon support.
 *
 * Coupon-required discount promotions are exposed to WooCommerce as virtual
 * coupons via `woocommerce_get_shop_coupon_data`. This reuses WooCommerce's
 * native coupon box, validation, tax handling and removal — no second engine.
 *
 * The automatic-promotion engine deliberately skips coupon-required promos
 * (Promotion::is_automatic() === false), so there is no double application.
 *
 * Note: WooCommerce's minimum-quantity is not a native coupon feature, so the
 * `condition_min_items` rule is enforced here via `woocommerce_coupon_is_valid`.
 * Per-customer caps, first-order-only and exclusive groups cannot be left to
 * WooCommerce: the coupons are virtual (no coupon post, id 0), so it has nothing
 * to count usage against. They are enforced here from the usage table
 * (Restrictions), both when the code is entered and again at checkout, where the
 * billing email lets a guest be recognised.
 *
 * @package PromoEngine
 */

namespace PromoEngine;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Coupon {

	public function __construct() {
		add_filter( 'woocommerce_get_shop_coupon_data', array( $this, 'provide' ), 10, 2 );
		add_filter( 'woocommerce_coupon_is_valid', array( $this, 'validate_min_items' ), 10, 2 );
		add_filter( 'woocommerce_coupon_is_valid', array( $this, 'validate_restrictions' ), 15, 2 );
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'validate_at_checkout' ), 20, 2 );
	}

	/**
	 * Find an active, live, coupon-required discount promotion by code.
	 *
	 * @return Promotion|null
	 */
	private function find_by_code( $code ) {
		return self::lookup( $code );
	}

	/**
	 * The live coupon-required promotion behind a code, or null. Public so the
	 * rules (Restrictions) and the order record (Cart) resolve codes the same way.
	 *
	 * @param string $code Coupon code.
	 * @return Promotion|null
	 */
	public static function lookup( $code ) {
		$code = strtolower( trim( (string) $code ) );
		if ( '' === $code || ! Hub::licensed() ) {
			return null; // restricted mode: the plugin's coupon codes do not exist.
		}
		foreach ( Repository::active() as $p ) {
			if ( ! $p->requires_coupon || ! $p->coupon_code ) {
				continue;
			}
			if ( strtolower( $p->coupon_code ) === $code && $p->is_live() && App::promotion_runs_here( $p ) && $p->customer_type_allowed( is_user_logged_in() ) ) {
				return $p;
			}
		}
		return null;
	}

	/**
	 * Supply virtual coupon data when the entered code matches one of our promos.
	 *
	 * @param mixed  $data WC coupon data (false when not found).
	 * @param string $code Entered code.
	 */
	public function provide( $data, $code ) {
		$promo = $this->find_by_code( $code );
		if ( ! $promo ) {
			return $data;
		}

		// Buy-X-Pay-Y / Buy-X-Get-Y don't map to a native coupon. The code acts
		// as an "unlock token" (zero WooCommerce discount); the engine applies the
		// real, cart-aware discount once the code is present.
		if ( 'discount' !== $promo->type ) {
			$coupon = array(
				'discount_type'  => 'fixed_cart',
				'amount'         => 0,
				'individual_use' => false,
			);
			if ( $promo->ends_at ) {
				$coupon['date_expires'] = strtotime( $promo->ends_at );
			}
			return $coupon;
		}

		$applies = $promo->get( 'applies_to', 'all' );
		$dtype   = $promo->get( 'discount_type', 'percent' );
		$value   = (float) $promo->get( 'discount_value', 0 );

		if ( 'percent' === $dtype ) {
			$wc_type = 'percent';
		} else {
			$wc_type = ( 'cart' === $applies ) ? 'fixed_cart' : 'fixed_product';
		}

		$coupon = array(
			'discount_type'        => $wc_type,
			'amount'               => $value,
			'individual_use'       => false,
			'product_ids'          => 'products' === $applies ? array_map( 'intval', (array) $promo->get( 'product_ids', array() ) ) : array(),
			'product_categories'   => 'categories' === $applies ? array_map( 'intval', (array) $promo->get( 'category_ids', array() ) ) : array(),
			'excluded_product_ids' => array_map( 'intval', (array) $promo->get( 'excluded_product_ids', array() ) ),
			'minimum_amount'       => (float) $promo->get( 'condition_min_amount', 0 ) ?: '',
			'usage_limit_per_user' => $promo->limit_per_customer ? (int) $promo->limit_per_customer : '',
			'limit_usage_to_x_items' => $promo->get( 'limit_discounted_items' ) ? (int) $promo->get( 'limit_discounted_items' ) : '',
		);

		if ( $promo->ends_at ) {
			$coupon['date_expires'] = strtotime( $promo->ends_at );
		}

		return $coupon;
	}

	/**
	 * Enforce condition_min_items for our virtual coupons (WC has no native
	 * minimum-quantity rule).
	 *
	 * @param bool       $valid
	 * @param \WC_Coupon $coupon
	 */
	public function validate_min_items( $valid, $coupon ) {
		if ( ! $valid || ! $coupon instanceof \WC_Coupon ) {
			return $valid;
		}
		$promo = $this->find_by_code( $coupon->get_code() );
		if ( ! $promo ) {
			return $valid; // not one of ours.
		}
		$min_items = (int) $promo->get( 'condition_min_items', 0 );
		if ( $min_items <= 0 ) {
			return $valid;
		}
		$count = 0.0;
		if ( WC()->cart ) {
			foreach ( WC()->cart->get_cart() as $item ) {
				$count += (float) $item['quantity'];
			}
		}
		if ( $count < $min_items ) {
			throw new \Exception(
				sprintf(
					/* translators: %d: minimum number of items */
					esc_html__( 'This coupon requires at least %d items in the cart.', 'promotion-engine' ),
					$min_items
				)
			);
		}
		return $valid;
	}
	/**
	 * Refuse one of our codes that this shopper may not use: per-customer cap,
	 * first order only, or a promotion of the same exclusive group already in the
	 * cart or redeemed before. WooCommerce shows the thrown message, and asks
	 * again on every cart check, so a code that became invalid is taken out.
	 *
	 * @param bool       $valid  Valid so far.
	 * @param \WC_Coupon $coupon The coupon.
	 * @return bool
	 * @throws \Exception With the reason, which WooCommerce shows the shopper.
	 */
	public function validate_restrictions( $valid, $coupon ) {
		if ( ! $valid || ! $coupon instanceof \WC_Coupon || self::is_admin_order_edit() ) {
			return $valid;
		}
		$promo = self::lookup( $coupon->get_code() );
		if ( ! $promo ) {
			return $valid; // not one of ours.
		}
		$applied = ( function_exists( 'WC' ) && WC()->cart ) ? (array) WC()->cart->get_applied_coupons() : array();
		$why     = $this->refusal( $promo, $applied, Restrictions::current_identity() );
		if ( '' !== $why ) {
			throw new \Exception( esc_html( $why ), 100 );
		}
		return $valid;
	}

	/**
	 * Checkout: the billing email is known now, so a guest who already redeemed
	 * the promotion (or one of its group) under that email is stopped too.
	 *
	 * @param array     $data   Posted checkout data.
	 * @param \WP_Error $errors Checkout errors.
	 */
	public function validate_at_checkout( $data, $errors ) {
		if ( ! function_exists( 'WC' ) || ! WC()->cart || ! $errors instanceof \WP_Error ) {
			return;
		}
		$identity = Restrictions::current_identity( isset( $data['billing_email'] ) ? (string) $data['billing_email'] : '' );
		$applied  = (array) WC()->cart->get_applied_coupons();
		foreach ( $applied as $code ) {
			$promo = self::lookup( $code );
			if ( ! $promo ) {
				continue;
			}
			$why = $this->refusal( $promo, $applied, $identity );
			if ( '' !== $why ) {
				$errors->add( 'promeng_coupon_restricted', esc_html( $why ) );
				return;
			}
		}
	}

	/**
	 * Why this code may not be used now ('' = it may).
	 *
	 * @param Promotion $promo    The code's promotion.
	 * @param string[]  $applied  Codes in the cart, in the order they were applied.
	 * @param array     $identity The shopper (Restrictions).
	 * @return string
	 */
	private function refusal( Promotion $promo, array $applied, array $identity ) {
		$group = $promo->exclusive_group();
		if ( '' !== $group ) {
			// Same cart: the code applied first keeps its place, a later one is refused.
			$applied = array_values( array_map( 'strtolower', $applied ) );
			$code    = strtolower( (string) $promo->coupon_code );
			$mine    = array_search( $code, $applied, true );
			foreach ( $applied as $i => $other_code ) {
				if ( $other_code === $code ) {
					continue;
				}
				$other = self::lookup( $other_code );
				if ( $other && $other->exclusive_group() === $group && ( false === $mine || $i < $mine ) ) {
					/* translators: 1: this coupon, 2: the coupon already in the cart. */
					return sprintf( __( '%1$s cannot be combined with %2$s — only one of them can be used.', 'promotion-engine' ), Restrictions::label( $promo ), Restrictions::label( $other ) );
				}
			}
		}
		return Restrictions::message( $promo, Restrictions::blocked( $promo, $identity ) );
	}

	/**
	 * A shop manager adding a coupon to a customer's order in wp-admin is not the
	 * shopper, so the shopper rules are not theirs to trip over.
	 *
	 * @return bool
	 */
	private static function is_admin_order_edit() {
		if ( ! is_admin() ) {
			return false;
		}
		if ( ! wp_doing_ajax() ) {
			return true;
		}
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		return in_array( $action, array( 'woocommerce_add_coupon_discount', 'woocommerce_remove_order_coupon', 'woocommerce_calc_line_taxes', 'woocommerce_add_order_item' ), true );
	}
}
