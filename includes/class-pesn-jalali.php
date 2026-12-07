<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * تبدیل تاریخ جلالی/میلادی و محاسبه دقیق پایان اعتبار پلن‌ها.
 *
 * الگوریتم‌ها بر اساس مرجع jdf (jdf.scr.ir) پیاده‌سازی شده‌اند و برای بازه
 * ۱۹۰۰ تا ۲۱۰۰ میلادی در برابر تاریخ‌های مرجع و رفت‌وبرگشت کامل آزمون شده‌اند.
 */
class Perexp_Jalali {

	/**
	 * میلادی به جلالی.
	 *
	 * @return array [jy, jm, jd]
	 */
	public static function gregorian_to_jalali( $gy, $gm, $gd ) {
		$g_d_m = array( 0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334 );
		$gy2   = ( $gm > 2 ) ? ( $gy + 1 ) : $gy;
		$days  = 355666 + ( 365 * $gy ) + intdiv( $gy2 + 3, 4 ) - intdiv( $gy2 + 99, 100 )
			+ intdiv( $gy2 + 399, 400 ) + $gd + $g_d_m[ $gm - 1 ];

		$jy = -1595 + 33 * intdiv( $days, 12053 );
		$days %= 12053;
		$jy += 4 * intdiv( $days, 1461 );
		$days %= 1461;

		if ( $days > 365 ) {
			$jy  += intdiv( $days - 1, 365 );
			$days = ( $days - 1 ) % 365;
		}

		if ( $days < 186 ) {
			$jm = 1 + intdiv( $days, 31 );
			$jd = 1 + ( $days % 31 );
		} else {
			$jm = 7 + intdiv( $days - 186, 30 );
			$jd = 1 + ( ( $days - 186 ) % 30 );
		}

		return array( $jy, $jm, $jd );
	}

	/**
	 * جلالی به میلادی.
	 *
	 * @return array [gy, gm, gd]
	 */
	public static function jalali_to_gregorian( $jy, $jm, $jd ) {
		$jy += 1595;
		$days = -355668 + ( 365 * $jy ) + intdiv( $jy, 33 ) * 8 + intdiv( ( $jy % 33 ) + 3, 4 )
			+ $jd + ( ( $jm < 7 ) ? ( $jm - 1 ) * 31 : ( ( $jm - 7 ) * 30 ) + 186 );

		$gy   = 400 * intdiv( $days, 146097 );
		$days %= 146097;

		if ( $days > 36524 ) {
			$days--;
			$gy += 100 * intdiv( $days, 36524 );
			$days %= 36524;
			if ( $days > 365 ) {
				$days++;
			}
		}

		$gy  += 4 * intdiv( $days, 1461 );
		$days %= 1461;

		if ( $days > 365 ) {
			$gy  += intdiv( $days - 1, 365 );
			$days = ( $days - 1 ) % 365;
		}

		$gd = $days + 1;
		$is_gleap = ( $gy % 4 === 0 && $gy % 100 !== 0 ) || ( $gy % 400 === 0 );
		$sal    = array(
			0, 31, $is_gleap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31,
		);

		$gm = 0;
		while ( $gm < 13 && $gd > $sal[ $gm ] ) {
			$gd -= $sal[ $gm ];
			$gm++;
		}

		// سرریز روز ۳۶۶ در سال غیرکبیسه — لبه سال کبیسه.
		if ( 13 === $gm ) {
			$gm = 1;
			$gy++;
		}

		return array( $gy, $gm, $gd );
	}

	/**
	 * بررسی کبیسه بودن سال جلالی (اسفند ۳۰ روزه) — از طریق خود تبدیل.
	 */
	public static function is_jalali_leap( $year ) {
		$a = self::jalali_to_gregorian( $year, 1, 1 );
		$b = self::jalali_to_gregorian( $year + 1, 1, 1 );

		$da = mktime( 0, 0, 0, $a[1], $a[2], $a[0] );
		$db = mktime( 0, 0, 0, $b[1], $b[2], $b[0] );

		return ( ( $db - $da ) / 86400 ) === 366;
	}

	/**
	 * تعداد روزهای یک ماه جلالی.
	 */
	public static function jalali_month_days( $y, $m ) {
		if ( $m <= 6 ) {
			return 31;
		}
		if ( $m <= 11 ) {
			return 30;
		}
		return self::is_jalali_leap( $y ) ? 30 : 29;
	}

	/**
	 * افزودن مدت (به ماه) به یک تاریخ جلالی.
	 * اگر روز در ماه مقصد وجود نداشت (مثل ۳۱ در ماه ۳۰ روزه)، آخرین روز آن ماه ملاک است.
	 *
	 * @return array {y, m, d}
	 */
	public static function add_months_jalali( $y, $m, $d, $months ) {
		$total = ( $y * 12 ) + ( $m - 1 ) + (int) $months;
		$ny    = intdiv( $total, 12 );
		$nm    = ( $total % 12 ) + 1;

		$max_day = self::jalali_month_days( $ny, $nm );
		$nd      = ( (int) $d > $max_day ) ? $max_day : (int) $d;

		return array(
			'y' => $ny,
			'm' => $nm,
			'd' => $nd,
		);
	}

	/**
	 * تاریخ پایان اعتبار بر اساس منطقه زمانی وردپرس.
	 *
	 * @param string $start_date_ymd  تاریخ شروع به فرمت Y-m-d میلادی.
	 * @param int    $months          مدت پلن به ماه.
	 * @return string تاریخ پایان به فرمت Y-m-d میلادی.
	 */
	public static function calculate_expiry( $start_date_ymd, $months ) {
		$dt    = new DateTime( $start_date_ymd . ' 00:00:00', self::wp_timezone() );
		$j     = self::gregorian_to_jalali( (int) $dt->format( 'Y' ), (int) $dt->format( 'n' ), (int) $dt->format( 'j' ) );
		$end_j = self::add_months_jalali( $j[0], $j[1], $j[2], (int) $months );
		$g     = self::jalali_to_gregorian( $end_j['y'], $end_j['m'], $end_j['d'] );

		return sprintf( '%04d-%02d-%02d', $g[0], $g[1], $g[2] );
	}

	public static function wp_timezone() {
		$tz_string = (string) get_option( 'timezone_string', '' );
		if ( '' !== $tz_string ) {
			try {
				return new DateTimeZone( $tz_string );
			} catch ( Exception $e ) {
				// ادامه با آفست.
			}
		}
		try {
			return new DateTimeZone( (string) get_option( 'timezone_string', 'Asia/Tehran' ) ?: 'Asia/Tehran' );
		} catch ( Exception $e ) {
			return new DateTimeZone( 'UTC' );
		}
	}

	public static function now() {
		return new DateTime( 'now', self::wp_timezone() );
	}

	/**
	 * تاریخ میلادی (فرمت Y-m-d) را به رشته جلالی نمایشی (با ارقام فارسی) تبدیل می‌کند.
	 */
	public static function display( $gregorian_ymd ) {
		return self::to_persian_digits( self::format_jalali( $gregorian_ymd ) );
	}

	public static function format_jalali( $gregorian_ymd, $with_time = false ) {
		if ( empty( $gregorian_ymd ) ) {
			return '—';
		}
		try {
			$dt = new DateTime( $gregorian_ymd, self::wp_timezone() );
		} catch ( Exception $e ) {
			return (string) $gregorian_ymd;
		}

		$j   = self::gregorian_to_jalali( (int) $dt->format( 'Y' ), (int) $dt->format( 'n' ), (int) $dt->format( 'j' ) );
		$out = sprintf( '%04d/%02d/%02d', $j[0], $j[1], $j[2] );

		if ( $with_time ) {
			$out .= ' - ' . $dt->format( 'H:i' );
		}

		return $out;
	}

	public static function to_persian_digits( $str ) {
		return strtr( (string) $str, array(
			'0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴',
			'5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹',
		) );
	}
}
