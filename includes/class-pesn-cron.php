<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * زمان‌بندی و ارسال خودکار پیامک‌های پایان اعتبار (WordPress Cron سازگار با Cron واقعی).
 */
class Perexp_Cron {

	const HOOK_DAILY   = 'perexp_daily_check_event';
	const HOOK_PROCESS = 'perexp_process_sms_event';

	private $ads;
	private $plans;
	private $logger;

	public function __construct( Perexp_Ads $ads, Perexp_Plans $plans, Perexp_Logger $logger ) {
		$this->ads    = $ads;
		$this->plans  = $plans;
		$this->logger = $logger;

		add_action( self::HOOK_DAILY, array( $this, 'run_daily_check' ) );
		add_action( self::HOOK_PROCESS, array( $this, 'process_due_sms' ) );
		add_action( 'init', array( __CLASS__, 'ensure_schedule' ) );
	}

	public static function ensure_schedule() {
		if ( ! wp_next_scheduled( self::HOOK_DAILY ) ) {
			wp_schedule_event( time() + 60, 'daily', self::HOOK_DAILY );
		}
		if ( ! wp_next_scheduled( self::HOOK_PROCESS ) ) {
			wp_schedule_event( time() + 120, 'hourly', self::HOOK_PROCESS );
		}
	}

	public static function clear_schedule() {
		wp_clear_scheduled_hook( self::HOOK_DAILY );
		wp_clear_scheduled_hook( self::HOOK_PROCESS );
	}

	/**
	 * بررسی روزانه: به‌روزرسانی وضعیت اعتبار و صف‌گذاری پیامک‌های سررسید.
	 */
	public function run_daily_check() {
		$this->ads->refresh_statuses();
		self::ensure_schedule();
	}

	/**
	 * پردازش پیامک‌های سررسید. در صورت فعال‌بودن CRON واقعی سرور، WP-Cron هم
	 * از طریق این تابع عمومی قابل فراخوانی است.
	 */
	public function process_due_sms() {
		if ( ! Perexp_SMS_IR::is_configured() ) {
			return;
		}

		$due = $this->ads->get_due_for_sms( 50 );
		foreach ( $due as $record ) {
			$this->send_expiry_sms( $record );
		}
	}

	/**
	 * ارسال پیامک پایان اعتبار برای یک رکورد مشخص.
	 *
	 * @return array {success, error}
	 */
	public function send_expiry_sms( $record ) {
		$message = self::render_template( $record );

		$log_id = $this->logger->record(
			array(
				'ad_record_id' => $record['id'],
				'ad_title'     => $record['ad_title'],
				'phone'        => $record['phone'],
				'message'      => $message,
				'status'       => 'pending',
			)
		);

		$result = Perexp_SMS_IR::send( $record['phone'], $message );

		if ( ! empty( $result['success'] ) ) {
			$this->logger->mark_sent( $log_id, $result['message_id'] );
			$this->ads->mark_sms_sent( $record['id'] );
			return array( 'success' => true, 'error' => '' );
		}

		$this->logger->mark_failed( $log_id, $result['error'] );
		$this->ads->mark_sms_failed( $record['id'] );
		return array( 'success' => false, 'error' => $result['error'] );
	}

	/**
	 * رندر متن پیامک با متغیرهای پویا.
	 */
	public static function render_template( $record ) {
		$template = get_option( 'perexp_sms_default_text', '' );
		if ( '' === trim( (string) $template ) ) {
			$template = 'کاربر گرامی، اعتبار آگهی شما به پایان رسیده است. جهت تمدید آگهی خود وارد حساب کاربری‌تان شوید.';
		}

		$user = get_userdata( $record['user_id'] ?? 0 );
		$user_name = $user ? $user->display_name : '';

		$replacements = array(
			'{user_name}'   => $user_name,
			'{phone}'       => $record['phone'] ?? '',
			'{ad_title}'    => $record['ad_title'] ?? '',
			'{plan_name}'   => $record['plan_name'] ?? '',
			'{start_date}'  => Perexp_Jalali::display( $record['start_date_g'] ?? '' ),
			'{expiry_date}' => Perexp_Jalali::display( $record['expiry_date_g'] ?? '' ),
			'{site_name}'   => get_bloginfo( 'name' ),
		);

		return str_replace( array_keys( $replacements ), array_values( $replacements ), $template );
	}
}
