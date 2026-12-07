<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * مدیریت سوابق اعتبار آگهی‌ها (پیوند آگهی، کاربر، پلن و تاریخ‌ها).
 */
class Perexp_Ads {

	const TABLE            = 'perexp_ads';
	const STATUS_ACTIVE    = 'active';
	const STATUS_EXPILING  = 'near_expiry';
	const STATUS_EXPIRED   = 'expired';
	const STATUS_RENEWED   = 'renewed';

	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table_name();
		$charset = $wpdb->get_charset_collate();

		dbDelta( "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			ad_id bigint(20) unsigned NOT NULL,
			ad_title varchar(255) NOT NULL DEFAULT '',
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			phone varchar(20) NOT NULL DEFAULT '',
			plan_id bigint(20) unsigned NOT NULL DEFAULT 0,
			plan_name varchar(191) NOT NULL DEFAULT '',
			plan_months int(11) NOT NULL DEFAULT 0,
			start_date_g date NOT NULL,
			expiry_date_g date NOT NULL,
			credit_status varchar(20) NOT NULL DEFAULT 'active',
			sms_status varchar(20) NOT NULL DEFAULT 'pending',
			created_at datetime NOT NULL,
			updated_at datetime NULL,
			PRIMARY KEY  (id),
			KEY ad_id (ad_id),
			KEY user_id (user_id),
			KEY expiry_date_g (expiry_date_g),
			KEY credit_status (credit_status),
			KEY sms_status (sms_status)
		) {$charset};" );
	}

	public static function prepare_query( $sql, ...$args ) {
		global $wpdb;
		return $wpdb->prepare( $sql, $args );
	}

	public static function get_status_labels() {
		return array(
			self::STATUS_ACTIVE   => 'فعال',
			self::STATUS_EXPILING => 'نزدیک به انقضا',
			self::STATUS_EXPIRED  => 'منقضی‌شده',
			self::STATUS_RENEWED  => 'تمدیدشده',
		);
	}

	public static function get_sms_status_labels() {
		return array(
			'pending'   => 'در انتظار ارسال',
			'sent'      => 'ارسال‌شده',
			'failed'    => 'ناموفق',
			'disabled'  => 'غیرفعال',
		);
	}

	/**
	 * ثبت اعتبار جدید برای یک آگهی.
	 *
	 * @param array $args {ad_id, ad_title, user_id, phone, plan_id}
	 * @return int|WP_Error شناسه رکورد اعتبار
	 */
	public static function assign_plan( $args ) {
		global $wpdb;

		$ad_id = absint( $args['ad_id'] ?? 0 );
		$plan_id = absint( $args['plan_id'] ?? 0 );

		if ( $ad_id < 1 || $plan_id < 1 ) {
			return new WP_Error( 'perexp_invalid_args', 'آگهی و پلن باید مشخص باشند.' );
		}

		$plan = Perexp_Plans::get( $plan_id );
		if ( ! $plan || ! (int) $plan['is_active'] ) {
			return new WP_Error( 'perexp_plan_not_found', 'پلن یافت نشد یا غیرفعال است.' );
		}

		$user_id = absint( $args['user_id'] ?? 0 );
		if ( $user_id < 1 ) {
			return new WP_Error( 'perexp_user_required', 'کاربر آگهی مشخص نیست.' );
		}

		$phone = sanitize_text_field( $args['phone'] ?? '' );
		if ( '' === $phone ) {
			return new WP_Error( 'perexp_phone_required', 'شماره موبایل کاربر الزامی است.' );
		}

		$ad_title = sanitize_text_field( $args['ad_title'] ?? '' );

		// تاریخ شروع بر اساس منطقه زمانی وردپرس.
		$now       = Perexp_Jalali::now();
		$start_ymd = $now->format( 'Y-m-d' );
		$expiry    = Perexp_Jalali::calculate_expiry( $start_ymd, (int) $plan['duration_months'] );

		$wpdb->insert(
			self::table_name(),
			array(
				'ad_id'         => $ad_id,
				'ad_title'      => $ad_title,
				'user_id'       => $user_id,
				'phone'         => $phone,
				'plan_id'       => $plan_id,
				'plan_name'     => $plan['plan_name'],
				'plan_months'   => (int) $plan['duration_months'],
				'start_date_g'  => $start_ymd,
				'expiry_date_g' => $expiry,
				'credit_status' => self::STATUS_ACTIVE,
				'sms_status'    => 'pending',
				'created_at'    => $now->format( 'Y-m-d H:i:s' ),
			),
			array( '%d', '%s', '%d', '%s', '%d', '%s', '%d', '%s', '%s', '%s', '%s', '%s' )
		);

		return (int) $wpdb->insert_id;
	}

	public static function get( $id ) {
		global $wpdb;
		$table = self::table_name();
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", absint( $id ) ), ARRAY_A );
	}

	public static function get_by_ad( $ad_id ) {
		global $wpdb;
		$table = self::table_name();
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE ad_id = %d ORDER BY id DESC", absint( $ad_id ) ), ARRAY_A );
	}

	/**
	 * رکوردهایی که تاریخ انقضایشان امروز یا گذشته است و پیامکشان ارسال نشده.
	 */
	public static function get_due_for_sms( $limit = 50 ) {
		global $wpdb;
		$table = self::table_name();
		$today = Perexp_Jalali::now()->format( 'Y-m-d' );

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table}
				 WHERE expiry_date_g <= %s
				   AND sms_status IN ('pending','failed')
				   AND credit_status != 'renewed'
				 ORDER BY expiry_date_g ASC
				 LIMIT %d",
				$today,
				absint( $limit )
			),
			ARRAY_A
		);
	}

	public static function mark_sms_sent( $id ) {
		global $wpdb;
		return (bool) $wpdb->update(
			self::table_name(),
			array( 'sms_status' => 'sent', 'updated_at' => current_time( 'mysql' ) ),
			array( 'id' => absint( $id ) ),
			array( '%s', '%s' ),
			array( '%d' )
		);
	}

	public static function mark_sms_failed( $id ) {
		global $wpdb;
		return (bool) $wpdb->update(
			self::table_name(),
			array( 'sms_status' => 'failed', 'updated_at' => current_time( 'mysql' ) ),
			array( 'id' => absint( $id ) ),
			array( '%s', '%s' ),
			array( '%d' )
		);
	}

	public static function refresh_statuses() {
		global $wpdb;
		$table = self::table_name();
		$today = Perexp_Jalali::now()->format( 'Y-m-d' );

		// منقضی‌شده.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET credit_status = %s
				 WHERE expiry_date_g < %s AND credit_status IN ('active','near_expiry')",
				self::STATUS_EXPIRED,
				$today
			)
		);

		// نزدیک به انقضا (۷ روز مانده).
		$near = date( 'Y-m-d', strtotime( $today . ' +7 days' ) );
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET credit_status = %s
				 WHERE expiry_date_g <= %s AND expiry_date_g >= %s AND credit_status = 'active'",
				self::STATUS_EXPILING,
				$near,
				$today
			)
		);
	}

	/**
	 * تمدید آگهی: رکورد قبلی «تمدیدشده» و رکورد جدید با پلن جدید ساخته می‌شود.
	 */
	public static function renew( $record_id, $new_plan_id ) {
		global $wpdb;
		$record = self::get( $record_id );
		if ( ! $record ) {
			return new WP_Error( 'perexp_not_found', 'رکورد اعتبار یافت نشد.' );
		}

		$wpdb->update(
			self::table_name(),
			array( 'credit_status' => self::STATUS_RENEWED, 'updated_at' => current_time( 'mysql' ) ),
			array( 'id' => absint( $record_id ) ),
			array( '%s', '%s' ),
			array( '%d' )
		);

		return self::assign_plan(
			array(
				'ad_id'    => $record['ad_id'],
				'ad_title' => $record['ad_title'],
				'user_id'  => $record['user_id'],
				'phone'    => $record['phone'],
				'plan_id'  => $new_plan_id,
			)
		);
	}

	public static function delete( $id ) {
		global $wpdb;
		return (bool) $wpdb->delete( self::table_name(), array( 'id' => absint( $id ) ), array( '%d' ) );
	}

	/**
	 * فهرست رکوردها با فیلتر و جستجو (برای گزارش و مدیریت).
	 */
	public static function query( $args = array() ) {
		global $wpdb;
		$table = self::table_name();

		$defaults = array(
			'search'    => '',
			'status'    => '',
			'sms'       => '',
			'per_page'  => 20,
			'paged'     => 1,
		);
		$args = wp_parse_args( $args, $defaults );

		$where  = ' WHERE 1=1';
		$params = array();

		if ( '' !== $args['search'] ) {
			$like     = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			$where   .= ' AND (ad_title LIKE %s OR phone LIKE %s)';
			$params[] = $like;
			$params[] = $like;
		}
		if ( '' !== $args['status'] ) {
			$where   .= ' AND credit_status = %s';
			$params[] = $args['status'];
		}
		if ( '' !== $args['sms'] ) {
			$where   .= ' AND sms_status = %s';
			$params[] = $args['sms'];
		}

		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table}{$where}", $params ) );

		$per_page = max( 1, absint( $args['per_page'] ) );
		$paged    = max( 1, absint( $args['paged'] ) );
		$offset   = ( $paged - 1 ) * $per_page;

		$params[] = $per_page;
		$params[] = $offset;

		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table}{$where} ORDER BY id DESC LIMIT %d OFFSET %d", $params ),
			ARRAY_A
		);

		return array(
			'rows'  => is_array( $rows ) ? $rows : array(),
			'total' => $total,
		);
	}
}
