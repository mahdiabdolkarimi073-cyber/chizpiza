<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * مدیریت پلن‌های زمانی آگهی‌ها.
 */
class Perexp_Plans {

	const TABLE = 'perexp_plans';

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
			plan_name varchar(191) NOT NULL,
			description text NULL,
			duration_months int(11) NOT NULL DEFAULT 3,
			is_active tinyint(1) NOT NULL DEFAULT 1,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY is_active (is_active)
		) {$charset};" );
	}

	public static function get_all( $only_active = false ) {
		global $wpdb;
		$table = self::table_name();
		$sql   = "SELECT * FROM {$table}";
		if ( $only_active ) {
			$sql .= ' WHERE is_active = 1';
		}
		$sql .= ' ORDER BY duration_months ASC, id ASC';
		return $wpdb->get_results( $sql, ARRAY_A );
	}

	public static function get( $id ) {
		global $wpdb;
		$table = self::table_name();
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", absint( $id ) ), ARRAY_A );
	}

	private static function sanitize( $data ) {
		return array(
			'plan_name'       => isset( $data['plan_name'] ) ? sanitize_text_field( wp_unslash( $data['plan_name'] ) ) : '',
			'description'     => isset( $data['description'] ) ? sanitize_textarea_field( wp_unslash( $data['description'] ) ) : '',
			'duration_months' => isset( $data['duration_months'] ) ? max( 1, absint( $data['duration_months'] ) ) : 0,
			'is_active'       => empty( $data['is_active'] ) ? 0 : 1,
		);
	}

	public static function create( $data ) {
		global $wpdb;
		$clean = self::sanitize( $data );

		if ( '' === $clean['plan_name'] || $clean['duration_months'] < 1 ) {
			return new WP_Error( 'perexp_invalid_plan', 'نام پلن و مدت (حداقل ۱ ماه) الزامی است.' );
		}

		$ok = $wpdb->insert(
			self::table_name(),
			array_merge( $clean, array( 'created_at' => current_time( 'mysql' ) ) ),
			array( '%s', '%s', '%d', '%d', '%s' )
		);

		if ( ! $ok ) {
			return new WP_Error( 'perexp_db_error', 'خطا در ذخیره پلن.' );
		}
		return (int) $wpdb->insert_id;
	}

	public static function update( $id, $data ) {
		global $wpdb;
		$clean = self::sanitize( $data );

		if ( '' === $clean['plan_name'] || $clean['duration_months'] < 1 ) {
			return new WP_Error( 'perexp_invalid_plan', 'نام پلن و مدت (حداقل ۱ ماه) الزامی است.' );
		}

		$ok = $wpdb->update( self::table_name(), $clean, array( 'id' => absint( $id ) ), array( '%s', '%s', '%d', '%d' ), array( '%d' ) );
		if ( false === $ok ) {
			return new WP_Error( 'perexp_db_error', 'خطا در به‌روزرسانی پلن.' );
		}
		return true;
	}

	public static function delete( $id ) {
		global $wpdb;
		return (bool) $wpdb->delete( self::table_name(), array( 'id' => absint( $id ) ), array( '%d' ) );
	}

	public static function toggle_active( $id, $active ) {
		global $wpdb;
		return (bool) $wpdb->update(
			self::table_name(),
			array( 'is_active' => $active ? 1 : 0 ),
			array( 'id' => absint( $id ) ),
			array( '%d' ),
			array( '%d' )
		);
	}

	public static function count_usage( $plan_id ) {
		global $wpdb;
		$ads_table = Perexp_Ads::table_name();
		return (int) $wpdb->get_var( Perexp_Ads::prepare_query( "SELECT COUNT(*) FROM {$ads_table} WHERE plan_id = %d", absint( $plan_id ) ) );
	}
}
