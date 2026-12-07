<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ثبت گزارش پیامک‌های ارسالی و ناموفق.
 */
class Perexp_Logger {

	const TABLE = 'perexp_sms_log';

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
			ad_record_id bigint(20) unsigned NOT NULL DEFAULT 0,
			ad_title varchar(255) NOT NULL DEFAULT '',
			phone varchar(20) NOT NULL DEFAULT '',
			message text NULL,
			status varchar(20) NOT NULL DEFAULT 'pending',
			error_message text NULL,
			provider_message_id varchar(191) NOT NULL DEFAULT '',
			sent_at datetime NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY status (status),
			KEY sent_at (sent_at),
			KEY ad_record_id (ad_record_id)
		) {$charset};" );
	}

	public static function record( $args ) {
		global $wpdb;

		$wpdb->insert(
			self::table_name(),
			array(
				'ad_record_id'         => absint( $args['ad_record_id'] ?? 0 ),
				'ad_title'             => sanitize_text_field( $args['ad_title'] ?? '' ),
				'phone'                => sanitize_text_field( $args['phone'] ?? '' ),
				'message'              => sanitize_textarea_field( $args['message'] ?? '' ),
				'status'               => in_array( $args['status'] ?? '', array( 'sent', 'failed', 'pending' ), true ) ? $args['status'] : 'pending',
				'error_message'        => sanitize_textarea_field( $args['error_message'] ?? '' ),
				'provider_message_id'  => sanitize_text_field( $args['provider_message_id'] ?? '' ),
				'sent_at'              => $args['sent_at'] ?? null,
				'created_at'           => current_time( 'mysql' ),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		return (int) $wpdb->insert_id;
	}

	public static function mark_sent( $log_id, $provider_message_id = '' ) {
		global $wpdb;
		return (bool) $wpdb->update(
			self::table_name(),
			array(
				'status'              => 'sent',
				'provider_message_id' => sanitize_text_field( $provider_message_id ),
				'sent_at'             => current_time( 'mysql' ),
				'error_message'       => '',
			),
			array( 'id' => absint( $log_id ) ),
			array( '%s', '%s', '%s', '%s' ),
			array( '%d' )
		);
	}

	public static function mark_failed( $log_id, $error_message = '' ) {
		global $wpdb;
		return (bool) $wpdb->update(
			self::table_name(),
			array(
				'status'        => 'failed',
				'error_message' => sanitize_textarea_field( $error_message ),
			),
			array( 'id' => absint( $log_id ) ),
			array( '%s', '%s' ),
			array( '%d' )
		);
	}

	public static function query( $args = array() ) {
		global $wpdb;
		$table = self::table_name();

		$defaults = array(
			'search'   => '',
			'status'   => '',
			'per_page' => 20,
			'paged'    => 1,
		);
		$args = wp_parse_args( $args, $defaults );

		$where  = ' WHERE 1=1';
		$params = array();

		if ( '' !== $args['search'] ) {
			$like     = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			$where   .= ' AND (phone LIKE %s OR ad_title LIKE %s OR message LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}
		if ( '' !== $args['status'] ) {
			$where   .= ' AND status = %s';
			$params[] = $args['status'];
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

	public static function delete( $id ) {
		global $wpdb;
		return (bool) $wpdb->delete( self::table_name(), array( 'id' => absint( $id ) ), array( '%d' ) );
	}

	public static function stats() {
		global $wpdb;
		$table = self::table_name();
		return array(
			'sent'   => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status = 'sent'" ),
			'failed' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status = 'failed'" ),
			'total'  => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ),
		);
	}
}
