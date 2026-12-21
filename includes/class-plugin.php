<?php
/**
 * Main plugin orchestrator.
 *
 * @package PromoEngine
 */

namespace PromoEngine;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Plugin {

	/** @var Plugin|null */
	private static $instance = null;

	/** @var Engine */
	public $engine;

	/** @var Catalog the catalog display layer, which also answers price questions. */
	public $catalog;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		// Safety net: make sure tables exist even if activation hook was missed.
		if ( get_option( Installer::DB_VERSION_OPTION ) !== Installer::DB_VERSION ) {
			Installer::create_tables();
			update_option( Installer::DB_VERSION_OPTION, Installer::DB_VERSION );
		}

		// One-time: end dates saved from the edit form as the first second of the day now cover the whole day.
		if ( ! get_option( 'promeng_end_of_day_fixed' ) ) {
			Installer::fix_end_of_day();
			update_option( 'promeng_end_of_day_fixed', PROMENG_VERSION, false );
		}

		$this->engine = new Engine();

		// Front-end application.
		new Cart( $this->engine );
		$this->catalog = new Catalog();
		new Coupon();

		// WooCommerce Analytics: the promotions' discounts as named coupon rows.
		Reports::boot();

		// Page-cache invalidation when a promotion changes.
		( new Cache() )->hooks();

		// Influencer Dashboard integration (only when that plugin is present).
		if ( Influencer::is_active() ) {
			( new Influencer() )->hooks();
		}

		// Store-wide settings (catalog label position, OC Pluginz account tab).
		$settings = new Settings();
		$settings->hooks();

		// OC Pluginz hub: licence (hourly re-check, notices), the hub's own notices
		// for the admin, and, once a key is connected, updates from the hub instead
		// of GitHub.
		Hub::boot();
		Notices::boot();
		HubUpdater::boot();

		// Giorgio sync layer (inbound REST push, outbound usage reporting).
		$giorgio = new \PromoEngine\Giorgio\Settings();
		$giorgio->hooks();
		( new \PromoEngine\Giorgio\Rest() )->hooks();
		( new \PromoEngine\Giorgio\Client() )->hooks();

		// Admin: the entry under the shared "OC Pluginz" menu, with the Settings and
		// Giorgio Sync screens as its tabs.
		if ( is_admin() ) {
			new Admin( $settings, $giorgio );
		}

		add_action( 'wp_enqueue_scripts', array( $this, 'frontend_assets' ) );
	}

	public function frontend_assets() {
		wp_enqueue_style( 'promeng-front', PROMENG_URL . 'assets/front.css', array(), PROMENG_VERSION );
		wp_enqueue_script( 'promeng-front', PROMENG_URL . 'assets/front.js', array(), PROMENG_VERSION, true );
	}
}
