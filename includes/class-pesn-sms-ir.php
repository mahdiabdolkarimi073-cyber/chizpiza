<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * اتصال به سامانه پیامکی SMS.ir (وب‌سرویس جدید v1).
 *
 * مستندات: https://documenter.getpostman.com/view/47357048/TzzDKJEu (Send SMS)
 * Endpoint: POST https://api.sms.ir/v1/send/bulk
 */
class Perexp_SMS_IR {

	const API_BASE      = 'https://api.sms.ir/v1';
	const OPTION_API_KEY = 'perexp_sms_ir_api_key';
	const OPTION_LINE    = 'perexp_sms_ir_line';
	const OPTION_MASKED  = 'perexp_sms_ir_api_key_masked';

	/**
	 * دریافت کلید API (رمزگشایی‌شده).
	 */
	public static function get_api_key() {
		$enc = get_option( self::OPTION_API_KEY, '' );
		if ( empty( $enc ) ) {
			return '';
		}
		$dec = self::decrypt( $enc );
		return $dec ?: '';
	}

	/** ذخیره امن کلید API با رمزنگاری. */
	public static function set_api_key( $plain_key ) {
		$plain_key = trim( (string) $plain_key );
		if ( '' === $plain_key ) {
			update_option( self::OPTION_API_KEY, '' );
			update_option( self::OPTION_MASKED, '' );
			return;
		}
		update_option( self::OPTION_API_KEY, self::encrypt( $plain_key ) );
		update_option( self::OPTION_MASKED, self::mask( $plain_key ) );
	}

	public static function is_configured() {
		return '' !== self::get_api_key() && '' !== self::get_line();
	}

	public static function get_line() {
		$line = get_option( self::OPTION_LINE, '' );
		// پشتیبانی از فرمت‌های قدیمی ۹۸ / +۹۸ / ۰۹.
		$line = preg_replace( '/\D/', '', (string) $line );
		if ( 0 === strpos( $line, '0098' ) ) {
			$line = substr( $line, 4 );
		}
		return $line;
	}

	/**
	 * ارسال پیامک.
	 *
	 * @param string $phone   شماره موبایل گیرنده (۰۹xxxxxxxxx).
	 * @param string $message متن پیامک.
	 * @return array {success: bool, message_id: string, error: string}
	 */
	public static function send( $phone, $message ) {
		$api_key = self::get_api_key();
		$line    = self::get_line();

		if ( '' === $api_key || '' === $line ) {
			return array(
				'success'    => false,
				'message_id' => '',
				'error'      => 'تنظیمات سامانه پیامکی (کلید API یا خط ارسال) کامل نیست.',
			);
		}

		$phone = self::normalize_phone( $phone );
		if ( ! self::is_valid_phone( $phone ) ) {
			return array(
				'success'    => false,
				'message_id' => '',
				'error'      => 'شماره موبایل گیرنده معتبر نیست.',
			);
		}

		$payload = array(
			'lineNumber' => self::to_english_digits( $line ),
			'messageText' => (string) $message,
			'mobiles'    => array( self::to_english_digits( $phone ) ),
			'sendDateTime' => null,
		);

		$response = wp_remote_post(
			self::API_BASE . '/send/bulk',
			array(
				'timeout' => 20,
				'headers' => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
					'X-API-KEY'    => $api_key,
				),
				'body'    => wp_json_encode( $payload ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'success'    => false,
				'message_id' => '',
				'error'      => 'خطای اتصال به سامانه پیامکی: ' . $response->get_error_message(),
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		// SMS.ir: status=1 یعنی موفق.
		if ( $code >= 200 && $code < 300 && isset( $body['status'] ) && 1 === (int) $body['status'] ) {
			$msg_id = '';
			if ( isset( $body['data'] ) ) {
				if ( isset( $body['data']['messageId'] ) ) {
					$msg_id = (string) $body['data']['messageId'];
				} elseif ( isset( $body['data']['packId'] ) ) {
					$msg_id = (string) $body['data']['packId'];
				} elseif ( is_numeric( $body['data'] ) ) {
					$msg_id = (string) $body['data'];
				}
			}
			return array(
				'success'    => true,
				'message_id' => $msg_id,
				'error'      => '',
			);
		}

		$err = 'خطای ناشناخته سامانه پیامکی (کد HTTP: ' . $code . ')';
		if ( isset( $body['comment'] ) ) {
			$err = sanitize_text_field( (string) $body['comment'] );
		} elseif ( isset( $body['message'] ) ) {
			$err = sanitize_text_field( (string) $body['message'] );
		}

		return array(
			'success'    => false,
			'message_id' => '',
			'error'      => $err,
		);
	}

	/**
	 * بررسی وضعیت اتصال (اعتبارسنجی کلید با فراخوانی خطوط کاربری).
	 */
	public static function test_connection() {
		$api_key = self::get_api_key();
		if ( '' === $api_key ) {
			return array(
				'success' => false,
				'error'   => 'کلید API تنظیم نشده است.',
			);
		}

		$response = wp_remote_get(
			self::API_BASE . '/lines',
			array(
				'timeout' => 15,
				'headers' => array(
					'Accept'    => 'application/json',
					'X-API-KEY' => $api_key,
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'success' => false,
				'error'   => 'خطای اتصال: ' . $response->get_error_message(),
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code >= 200 && $code < 300 && isset( $body['status'] ) && 1 === (int) $body['status'] ) {
			$lines = array();
			if ( isset( $body['data'] ) && is_array( $body['data'] ) ) {
				foreach ( $body['data'] as $item ) {
					if ( is_array( $item ) && isset( $item['lineNumber'] ) ) {
						$lines[] = (string) $item['lineNumber'];
					} elseif ( is_string( $item ) ) {
						$lines[] = $item;
					}
				}
			}
			return array(
				'success' => true,
				'lines'   => $lines,
				'error'   => '',
			);
		}

		$err = 'کلید API نامعتبر است.';
		if ( isset( $body['comment'] ) ) {
			$err = sanitize_text_field( (string) $body['comment'] );
		}

		return array(
			'success' => false,
			'error'   => $err,
		);
	}

	public static function normalize_phone( $phone ) {
		$phone = self::to_english_digits( (string) $phone );
		$phone = preg_replace( '/\D/', '', $phone );

		if ( 0 === strpos( $phone, '0098' ) ) {
			$phone = '0' . substr( $phone, 4 );
		} elseif ( 0 === strpos( $phone, '98' ) && 12 > strlen( $phone ) ) {
			$phone = '0' . substr( $phone, 2 );
		}

		return $phone;
	}

	public static function is_valid_phone( $phone ) {
		return (bool) preg_match( '/^09\d{9}$/', (string) $phone );
	}

	private static function to_english_digits( $str ) {
		return strtr( (string) $str, array(
			'۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
			'۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
		) );
	}

	private static function mask( $key ) {
		$len = strlen( $key );
		if ( $len <= 8 ) {
			return str_repeat( '•', $len );
		}
		return substr( $key, 0, 4 ) . str_repeat( '•', $len - 8 ) . substr( $key, -4 );
	}

	/**
	 * رمزنگاری کلید API برای ذخیره در دیتابیس.
	 */
	private static function encrypt( $plaintext ) {
		if ( ! function_exists( 'openssl_encrypt' ) ) {
			// در نبود openssl، حداقل در گزینه‌های عمومی نمایش داده نمی‌شود.
			return base64_encode( $plaintext );
		}

		$key = self::encryption_key();
		$iv  = openssl_random_pseudo_bytes( 16 );
		$ct  = openssl_encrypt( $plaintext, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv );

		return 'enc1:' . base64_encode( $iv . $ct );
	}

	private static function decrypt( $ciphertext ) {
		if ( 0 !== strpos( (string) $ciphertext, 'enc1:' ) ) {
			// فرمت قدیمی/بدون رمزنگاری.
			return base64_decode( $ciphertext ) ?: '';
		}

		if ( ! function_exists( 'openssl_decrypt' ) ) {
			return '';
		}

		$raw = base64_decode( substr( $ciphertext, 5 ), true );
		if ( false === $raw || strlen( $raw ) <= 16 ) {
			return '';
		}

		$iv  = substr( $raw, 0, 16 );
		$ct  = substr( $raw, 16 );
		$key = self::encryption_key();

		$pt = openssl_decrypt( $ct, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv );
		return $pt ?: '';
	}

	private static function encryption_key() {
		$salt = get_option( 'perexp_encryption_salt' );
		if ( ! $salt ) {
			$salt = wp_generate_password( 32, true, true );
			add_option( 'perexp_encryption_salt', $salt );
		}
		return hash( 'sha256', $salt . wp_salt( 'auth' ), true );
	}
}
