<?php
/**
 * Promotion engine.
 *
 * Selects active + live promotions, runs each through its type handler against
 * a normalized cart snapshot, and aggregates the results. This is the single
 * place pricing decisions are made — both the cart integration and (later) the
 * REST evaluate endpoint go through here, so there is one source of truth in
 * the plugin.
 *
 * Restricted mode (Hub::licensed() false: no valid OC Pluginz licence and no
 * Giorgio connection): every computation here answers "nothing applies", so
 * the cart charges full prices, shows no savings or nudges and adds no gifts
 * — and a gift line left over from an earlier session is removed, since it
 * is no longer earned. The promotions themselves are untouched.
 *
 * @package PromoEngine
 */

namespace PromoEngine;

use PromoEngine\Types\Type;
use PromoEngine\Types\Discount;
use PromoEngine\Types\BuyXPayY;
use PromoEngine\Types\BuyXGetY;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Engine {

	/** @var Type[] keyed by type key. */
	private $types = array();

	public function __construct() {
		$this->register( new Discount() );
		$this->register( new BuyXPayY() );
		$this->register( new BuyXGetY() );

		/**
		 * Allow add-ons (or the Giorgio module) to register more types.
		 *
		 * @param Engine $engine
		 */
		do_action( 'promeng_register_types', $this );
	}

	public function register( Type $type ) {
		$this->types[ $type->key() ] = $type;
	}

	/**
	 * Evaluate the cart and return aggregated results per promotion.
	 *
	 * @param array $cart    Normalized lines (see Type interface).
	 * @param array $context ['subtotal'=>float,'customer_id'=>int,'customer_email'=>string].
	 *
	 * @return array {
	 *   'line_discounts' => [ cart_key => total_per_unit_discount ],
	 *   'cart_fees'      => [ ['name'=>string,'amount'=>float] ],
	 *   'applied'        => [ promotion_id => ['promotion'=>Promotion,'saved'=>float,'label'=>string] ],
	 *   'messages'       => string[],
	 * }
	 */
	public function evaluate( array $cart, array $context = array() ) {
		$out = array(
			'line_discounts'      => array(),
			'line_discount_units' => array(),
			'cart_fees'           => array(),
			'applied'             => array(),
			'messages'            => array(),
		);

		if ( ! Hub::licensed() ) {
			return $out; // restricted mode: nothing is applied.
		}

		$context = wp_parse_args(
			$context,
			array(
				'subtotal'       => 0.0,
				'customer_id'    => 0,
				'customer_email' => '',
			)
		);

		$identity = Restrictions::identity_from_context( $context );
		$taken    = Restrictions::groups_taken_by_coupons( $context ); // group => promotion id; grows as promotions apply.

		foreach ( Repository::active() as $promotion ) {
			if ( ! isset( $this->types[ $promotion->type ] ) ) {
				continue; // type not implemented yet (e.g. buy_x_* in v0.1).
			}
			if ( ! $promotion->is_live() ) {
				continue;
			}
			if ( ! App::promotion_runs_here( $promotion, isset( $context['channel'] ) ? $context['channel'] : null ) ) {
				continue; // promotion isn't enabled on this platform (web/app).
			}
			if ( ! $promotion->customer_type_allowed( ! empty( $context['is_logged_in'] ) ) ) {
				continue; // promotion isn't for this shopper (registered / guest).
			}
			if ( ! $promotion->is_automatic() ) {
				// Coupon-required. Discount-type coupons are applied natively by
				// WooCommerce (see Coupon), so the engine leaves those alone.
				// Buy-X-Pay-Y / Buy-X-Get-Y can't map to a native coupon, so the
				// engine applies them here once their code is in the cart.
				if ( 'discount' === $promotion->type ) {
					continue;
				}
				$code    = strtolower( (string) $promotion->coupon_code );
				$applied = isset( $context['applied_coupons'] ) ? (array) $context['applied_coupons'] : array();
				if ( '' === $code || ! in_array( $code, $applied, true ) ) {
					continue;
				}
			}
			// Per-customer cap, first order only, exclusive groups — one rule set for every loop (Restrictions).
			if ( Restrictions::blocked( $promotion, $identity ) || Restrictions::group_held_by_other( $promotion, $taken ) ) {
				continue;
			}

			$result = $this->types[ $promotion->type ]->evaluate( $promotion, $cart, $context );
			if ( empty( $result['qualifies'] ) ) {
				continue;
			}
			if ( '' !== $promotion->exclusive_group() ) {
				$taken[ $promotion->exclusive_group() ] = (int) $promotion->id; // one promotion of a group per cart.
			}

			// Merge per-line discounts (largest discount wins per unit; full
			// cross-promotion stacking rules are a deliberate later decision).
			foreach ( $result['line_discounts'] as $key => $per_unit ) {
				$current = isset( $out['line_discounts'][ $key ] ) ? $out['line_discounts'][ $key ] : 0.0;
				if ( $per_unit > $current ) {
					$out['line_discounts'][ $key ] = $per_unit;
					// The winner's partial-unit count travels with it; a
					// uniform discount (no unit info) clears it.
					if ( isset( $result['line_discount_units'][ $key ] ) ) {
						$out['line_discount_units'][ $key ] = (int) $result['line_discount_units'][ $key ];
					} else {
						unset( $out['line_discount_units'][ $key ] );
					}
				}
			}

			if ( ! empty( $result['cart_discount'] ) ) {
				$out['cart_fees'][] = array(
					'name'   => $promotion->name ? $promotion->name : $result['label'],
					'amount' => (float) $result['cart_discount'],
				);
			}

			$out['applied'][ $promotion->id ] = array(
				'promotion'      => $promotion,
				'keys'           => array_map( 'strval', array_keys( (array) $result['line_discounts'] ) ),
				// This promotion's own per-unit line discounts (before the largest-wins merge above), so
				// checkout can attribute each order line's discount to the promotion that produced it.
				'line_discounts' => (array) $result['line_discounts'],
				'saved'          => (float) $result['saved'],
				'label'          => $result['label'],
			);

			if ( ! empty( $result['message'] ) ) {
				$out['messages'][] = $result['message'];
			}
		}

		return $out;
	}

	/**
	 * Collect cart encouragement nudges ("add X to unlock…") from every live,
	 * automatic promotion. Independent of evaluate(): a promotion that doesn't
	 * yet qualify can still produce a nudge.
	 *
	 * @return string[] de-duplicated messages.
	 */
	public function messages( array $cart, array $context = array() ) {
		if ( ! Hub::licensed() ) {
			return array();
		}
		$context = wp_parse_args(
			$context,
			array(
				'subtotal'       => 0.0,
				'customer_id'    => 0,
				'customer_email' => '',
			)
		);

		$messages = array();
		$identity = Restrictions::identity_from_context( $context );
		$taken    = Restrictions::groups_taken_by_coupons( $context ); // no nudge toward a group already held in the cart.

		foreach ( Repository::active() as $promotion ) {
			if ( ! isset( $this->types[ $promotion->type ] ) || ! $promotion->is_live() || ! $promotion->is_automatic() ) {
				continue;
			}
			if ( ! App::promotion_runs_here( $promotion, isset( $context['channel'] ) ? $context['channel'] : null ) ) {
				continue;
			}
			if ( ! $promotion->customer_type_allowed( ! empty( $context['is_logged_in'] ) ) ) {
				continue;
			}
			// Per-customer cap, first order only, exclusive groups — one rule set for every loop (Restrictions).
			if ( Restrictions::blocked( $promotion, $identity ) || Restrictions::group_held_by_other( $promotion, $taken ) ) {
				continue;
			}
			$msg = $this->types[ $promotion->type ]->encouragement( $promotion, $cart, $context );
			if ( is_string( $msg ) && '' !== $msg ) {
				$messages[] = $msg;
			}
		}
		return array_values( array_unique( $messages ) );
	}

	/**
	 * Like messages(), but each entry carries the cart line keys it refers
	 * to — so a mini-cart can pin the nudge to the product it talks about.
	 *
	 * @return array<int,array{text:string,keys:array<int,string>}>
	 */
	public function messages_detailed( array $cart, array $context = array() ) {
		if ( ! Hub::licensed() ) {
			return array();
		}
		$context = wp_parse_args(
			$context,
			array(
				'subtotal'       => 0.0,
				'customer_id'    => 0,
				'customer_email' => '',
			)
		);

		$out  = array();
		$seen = array();
		$identity = Restrictions::identity_from_context( $context );
		$taken    = Restrictions::groups_taken_by_coupons( $context ); // no nudge toward a group already held in the cart.

		foreach ( Repository::active() as $promotion ) {
			if ( ! isset( $this->types[ $promotion->type ] ) || ! $promotion->is_live() || ! $promotion->is_automatic() ) {
				continue;
			}
			if ( ! App::promotion_runs_here( $promotion, isset( $context['channel'] ) ? $context['channel'] : null ) ) {
				continue;
			}
			if ( ! $promotion->customer_type_allowed( ! empty( $context['is_logged_in'] ) ) ) {
				continue;
			}
			// Per-customer cap, first order only, exclusive groups — one rule set for every loop (Restrictions).
			if ( Restrictions::blocked( $promotion, $identity ) || Restrictions::group_held_by_other( $promotion, $taken ) ) {
				continue;
			}
			$msg = $this->types[ $promotion->type ]->encouragement( $promotion, $cart, $context );
			if ( ! is_string( $msg ) || '' === $msg || isset( $seen[ $msg ] ) ) {
				continue;
			}
			$seen[ $msg ] = true;
			$out[]        = array(
				'text'      => $msg,
				'keys'      => $this->types[ $promotion->type ]->related_keys( $promotion, $cart ),
				'promotion' => $promotion,
			);
		}
		return $out;
	}

	/**
	 * Get a registered type handler (used by catalog label rendering).
	 *
	 * @return Type|null
	 */
	public function get_type( $key ) {
		return isset( $this->types[ $key ] ) ? $this->types[ $key ] : null;
	}

	/**
	 * Desired auto-add free gifts for the current cart.
	 *
	 * @param array $cart    Cart lines WITHOUT any auto-added gift items.
	 * @param array $context Cart context.
	 * @return array map of promotion_id => array('product_id'=>int,'qty'=>int)
	 */
	public function auto_gifts( array $cart, array $context = array() ) {
		$out = array();
		if ( ! Hub::licensed() ) {
			return $out; // restricted mode: no gift is earned, so leftover gift lines get removed.
		}
		$identity = Restrictions::identity_from_context( $context );
		$taken    = Restrictions::groups_taken_by_coupons( $context );

		foreach ( Repository::active() as $promotion ) {
			if ( 'buy_x_get_y' !== $promotion->type ) {
				continue;
			}
			if ( ! $promotion->is_live() || ! $promotion->is_automatic() ) {
				continue;
			}
			if ( ! App::promotion_runs_here( $promotion, isset( $context['channel'] ) ? $context['channel'] : null ) ) {
				continue;
			}
			if ( ! $promotion->customer_type_allowed( ! empty( $context['is_logged_in'] ) ) ) {
				continue;
			}
			// Per-customer cap, first order only, exclusive groups — one rule set for every loop (Restrictions).
			if ( Restrictions::blocked( $promotion, $identity ) || Restrictions::group_held_by_other( $promotion, $taken ) ) {
				continue;
			}
			$type = $this->get_type( $promotion->type );
			if ( ! $type || ! method_exists( $type, 'auto_gift' ) ) {
				continue;
			}
			$gift = $type->auto_gift( $promotion, $cart, $context );
			if ( $gift && (int) $gift['product_id'] > 0 && (int) $gift['qty'] > 0 ) {
				$out[ $promotion->id ] = $gift;
				if ( '' !== $promotion->exclusive_group() ) {
					$taken[ $promotion->exclusive_group() ] = (int) $promotion->id;
				}
			}
		}
		return $out;
	}
}
