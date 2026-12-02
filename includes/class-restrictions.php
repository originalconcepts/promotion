<?php
/**
 * Who may still use a promotion.
 *
 * Three rules, one place, read by every engine loop (apply, cart messages,
 * auto gifts) and by the coupon box, so a promotion a shopper may not have is
 * never applied, never nudged toward and never handed out as a gift:
 *
 *   limit_per_customer  how many orders of this customer may carry it
 *   first_order_only    only for a customer with no earlier order
 *   exclusive_group     promotions sharing a group name exclude each other:
 *                       a customer gets at most one of the group, ever, and
 *                       never two of the group in one cart
 *
 * WooCommerce cannot do this for the plugin's coupons: they are virtual (no
 * coupon post, id 0), so it has nothing to count usage against. The usage
 * table is the record instead. Automatic promotions were always written there;
 * from 0.13.0 coupon-required discount promotions are too
 * (Cart::store_applied_on_order → _promeng_applied_coupons).
 *
 * A shopper is identified by user id and by every email tied to them (account
 * and billing), so a customer who once ordered as a guest is still recognised.
 * A guest with no email yet cannot be recognised before checkout; the checkout
 * check (Coupon::validate_at_checkout) closes that gap for coupon codes.
 *
 * @package PromoEngine
 */

namespace PromoEngine;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Restrictions {

	const LIMIT       = 'limit';
	const FIRST_ORDER = 'first_order';
	const GROUP       = 'group';

	/** @var array Per-request memo of blocked() verdicts. */
	private static $memo = array();

	/**
	 * The shopper from an engine context (Cart::snapshot).
	 *
	 * @param array $context Engine context.
	 * @return array{ids:int[],emails:string[]}
	 */
	public static function identity_from_context( array $context ) {
		return self::build(
			isset( $context['customer_id'] ) ? (int) $context['customer_id'] : 0,
			array( isset( $context['customer_email'] ) ? (string) $context['customer_email'] : '' )
		);
	}

	/**
	 * The current shopper; $extra_email is the billing email posted at checkout.
	 *
	 * @param string $extra_email Optional email.
	 * @return array{ids:int[],emails:string[]}
	 */
	public static function current_identity( $extra_email = '' ) {
		$emails = array( (string) $extra_email );
		if ( function_exists( 'WC' ) && WC()->customer ) {
			$emails[] = (string) WC()->customer->get_billing_email();
		}
		return self::build( get_current_user_id(), $emails );
	}

	/**
	 * @param int      $user_id User id (0 for a guest).
	 * @param string[] $emails  Candidate emails.
	 * @return array{ids:int[],emails:string[]}
	 */
	private static function build( $user_id, array $emails ) {
		$ids = array();
		if ( $user_id > 0 ) {
			$ids[] = (int) $user_id;
			$user  = get_userdata( $user_id );
			if ( $user && $user->user_email ) {
				$emails[] = $user->user_email;
			}
		}
		$clean = array();
		foreach ( $emails as $email ) {
			$email = strtolower( trim( (string) $email ) );
			if ( '' !== $email && is_email( $email ) ) {
				$clean[ $email ] = true;
			}
		}
		return array(
			'ids'    => $ids,
			'emails' => array_keys( $clean ),
		);
	}

	/**
	 * Is this shopper barred from the promotion by its history rules?
	 *
	 * @param Promotion $promotion The promotion.
	 * @param array     $identity  From identity_from_context() / current_identity().
	 * @return array|null null when allowed; otherwise array( 'rule' => LIMIT|FIRST_ORDER|GROUP, 'other' => Promotion|null ).
	 */
	public static function blocked( Promotion $promotion, array $identity ) {
		$key = (int) $promotion->id . '|' . md5( (string) json_encode( $identity ) ); // internal key only
		if ( array_key_exists( $key, self::$memo ) ) {
			return self::$memo[ $key ];
		}

		$verdict = null;
		$known   = ! empty( $identity['ids'] ) || ! empty( $identity['emails'] );

		if ( $known && $promotion->limit_per_customer
			&& Usage::redemptions( array( (int) $promotion->id ), $identity ) >= (int) $promotion->limit_per_customer ) {
			$verdict = array( 'rule' => self::LIMIT, 'other' => null );
		} elseif ( $known && $promotion->first_order_only() && Usage::has_prior_order( $identity ) ) {
			$verdict = array( 'rule' => self::FIRST_ORDER, 'other' => null );
		} elseif ( $known && '' !== $promotion->exclusive_group() ) {
			$siblings = array_values( array_diff( Repository::group_member_ids( $promotion->exclusive_group() ), array( (int) $promotion->id ) ) );
			$used     = $siblings ? Usage::first_redeemed( $siblings, $identity ) : 0;
			if ( $used ) {
				$verdict = array( 'rule' => self::GROUP, 'other' => Repository::find( $used ) );
			}
		}

		self::$memo[ $key ] = $verdict;
		return $verdict;
	}

	/**
	 * Groups already taken in this cart by coupon codes the shopper entered.
	 * A code is the shopper's own choice, so it holds its group against the
	 * automatic promotions of the same group.
	 *
	 * @param array $context Engine context (applied_coupons).
	 * @return array group => promotion id
	 */
	public static function groups_taken_by_coupons( array $context ) {
		$taken = array();
		$codes = isset( $context['applied_coupons'] ) ? (array) $context['applied_coupons'] : array();
		foreach ( $codes as $code ) {
			$promo = Coupon::lookup( $code );
			if ( $promo && '' !== $promo->exclusive_group() && ! isset( $taken[ $promo->exclusive_group() ] ) ) {
				$taken[ $promo->exclusive_group() ] = (int) $promo->id;
			}
		}
		return $taken;
	}

	/**
	 * Is the promotion's group already held in this cart by another promotion?
	 *
	 * @param Promotion $promotion The promotion.
	 * @param array     $taken     group => promotion id.
	 */
	public static function group_held_by_other( Promotion $promotion, array $taken ) {
		$group = $promotion->exclusive_group();
		return '' !== $group && isset( $taken[ $group ] ) && (int) $taken[ $group ] !== (int) $promotion->id;
	}

	/**
	 * What the shopper sees: the code they typed, or the promotion's name.
	 *
	 * @param Promotion|null $promotion The promotion.
	 */
	public static function label( $promotion ) {
		if ( ! $promotion instanceof Promotion ) {
			return __( 'another promotion', 'promotion-engine' );
		}
		if ( $promotion->requires_coupon && $promotion->coupon_code ) {
			return strtoupper( (string) $promotion->coupon_code );
		}
		return (string) $promotion->name;
	}

	/**
	 * The shopper-facing reason for a blocked() verdict.
	 *
	 * @param Promotion  $promotion The promotion refused.
	 * @param array|null $verdict   From blocked().
	 */
	public static function message( Promotion $promotion, $verdict ) {
		if ( ! $verdict ) {
			return '';
		}
		$me = self::label( $promotion );
		switch ( $verdict['rule'] ) {
			case self::LIMIT:
				/* translators: %s: coupon code or promotion name. */
				return sprintf( __( 'You have already used %s.', 'promotion-engine' ), $me );
			case self::FIRST_ORDER:
				/* translators: %s: coupon code or promotion name. */
				return sprintf( __( '%s is for a first order only.', 'promotion-engine' ), $me );
			case self::GROUP:
				/* translators: 1: this coupon or promotion, 2: the one already used. */
				return sprintf( __( 'You have already used %2$s, so %1$s cannot be used as well.', 'promotion-engine' ), $me, self::label( $verdict['other'] ) );
		}
		return '';
	}

	/** Forget memoised verdicts (tests; after an order is recorded, a long process may ask again). */
	public static function reset() {
		self::$memo = array();
		Usage::reset_memo();
	}
}
