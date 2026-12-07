<?php
/**
 * Plugin Name: مدیریت پیامک و اعتبار آگهی‌ها
 * Plugin URI:  https://example.com/persian-expiry-sms-notifier
 * Description: مدیریت پلن‌های زمانی آگهی‌ها، محاسبه خودکار تاریخ انقضا (شمسی و میلادی) و ارسال پیامک اطلاع‌رسانی از طریق SMS.ir هنگام پایان اعتبار.
 * Version:     1.0.0
 * Author:      Persian Expiry SMS
 * Text Domain: persian-expiry-sms
 * Domain Path: /languages
 * Requires PHP: 7.2
 * Requires at least: 5.2
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PESN_VERSION', '1.0.0' );
define( 'PESN_PLUGIN_FILE', __FILE__ );
define( 'PESN_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'PESN_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

require_once PESN_PLUGIN_DIR . 'includes/class-pesn-jalali.php';
require_once PESN_PLUGIN_DIR . 'includes/class-pesn-plans.php';
require_once PESN_PLUGIN_DIR . 'includes/class-pesn-ads.php';
require_once PESN_PLUGIN_DIR . 'includes/class-pesn-logger.php';
require_once PESN_PLUGIN_DIR . 'includes/class-pesn-sms-ir.php';
require_once PESN_PLUGIN_DIR . 'includes/class-pesn-cron.php';
require_once PESN_PLUGIN_DIR . 'includes/class-pesn-admin.php';

final class Perexp_SMSIR {

	private static $instance = null;

	private $plans;
	private $ads;
	private $logger;
	private $cron;
	private $admin;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		register_activation_hook( PESN_PLUGIN_FILE, array( $this, 'activate' ) );
		register_deactivation_hook( PESN_PLUGIN_FILE, array( $this, 'deactivate' ) );

		$this->plans  = new Perexp_Plans();
		$this->ads    = new Perexp_Ads();
		$this->logger = new Perexp_Logger();
		$this->cron   = new Perexp_Cron( $this->ads, $this->plans, $this->logger );
		$this->admin  = new Perexp_Admin( $this->plans, $this->ads, $this->logger, $this->cron );
	}

	public function activate() {
		Perexp_Plans::install();
		Perexp_Ads::install();
		Perexp_Logger::install();
		Perexp_Admin::seed_default_sms_text();

		if ( ! get_option( Perexp_SMS_IR::OPTION_API_KEY ) ) {
			add_option( Perexp_SMS_IR::OPTION_API_KEY, '' );
			add_option( Perexp_SMS_IR::OPTION_MASKED, '' );
		}
		add_option( 'perexp_sms_ir_line', '' );

		Perexp_Cron::ensure_schedule();
		update_option( 'perexp_plugin_version', PESN_VERSION );
	}

	public function deactivate() {
		Perexp_Cron::clear_schedule();
	}
}

function perexp_smsir() {
	return Perexp_SMSIR::instance();
}

perexp_smsir();
