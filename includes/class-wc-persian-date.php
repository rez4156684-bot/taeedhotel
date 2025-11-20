<?php
/**
 * کلاس تبدیل تاریخ شمسی
 *
 * @package WC_Admin_Approval_Gateway
 */

if (!defined('ABSPATH')) {
    exit;
}

class WC_Persian_Date {

    /**
     * تبدیل تاریخ میلادی به شمسی
     */
    public static function gregorian_to_jalali($gy, $gm, $gd) {
        $g_d_m = array(0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334);

        if ($gy > 1600) {
            $jy = 979;
            $gy -= 1600;
        } else {
            $jy = 0;
            $gy -= 621;
        }

        if ($gm > 2) {
            $gy2 = $gy + 1;
        } else {
            $gy2 = $gy;
        }

        $days = (365 * $gy) + ((int)(($gy2 + 3) / 4)) - ((int)(($gy2 + 99) / 100)) + ((int)(($gy2 + 399) / 400)) - 80 + $gd + $g_d_m[$gm - 1];
        $jy += 33 * ((int)($days / 12053));
        $days %= 12053;
        $jy += 4 * ((int)($days / 1461));
        $days %= 1461;

        if ($days > 365) {
            $jy += (int)(($days - 1) / 365);
            $days = ($days - 1) % 365;
        }

        if ($days < 186) {
            $jm = 1 + (int)($days / 31);
            $jd = 1 + ($days % 31);
        } else {
            $jm = 7 + (int)(($days - 186) / 30);
            $jd = 1 + (($days - 186) % 30);
        }

        return array($jy, $jm, $jd);
    }

    /**
     * فرمت تاریخ شمسی
     */
    public static function format($format, $timestamp = null) {
        if ($timestamp === null) {
            $timestamp = current_time('timestamp');
        }

        $date_array = getdate($timestamp);
        $gy = $date_array['year'];
        $gm = $date_array['mon'];
        $gd = $date_array['mday'];
        $hour = $date_array['hours'];
        $minute = $date_array['minutes'];
        $second = $date_array['seconds'];

        list($jy, $jm, $jd) = self::gregorian_to_jalali($gy, $gm, $gd);

        $month_names = array(
            '', 'فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور',
            'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند'
        );

        $formatted = $format;
        $formatted = str_replace('Y', $jy, $formatted);
        $formatted = str_replace('m', str_pad($jm, 2, '0', STR_PAD_LEFT), $formatted);
        $formatted = str_replace('d', str_pad($jd, 2, '0', STR_PAD_LEFT), $formatted);
        $formatted = str_replace('H', str_pad($hour, 2, '0', STR_PAD_LEFT), $formatted);
        $formatted = str_replace('i', str_pad($minute, 2, '0', STR_PAD_LEFT), $formatted);
        $formatted = str_replace('s', str_pad($second, 2, '0', STR_PAD_LEFT), $formatted);
        $formatted = str_replace('F', $month_names[$jm], $formatted);

        return $formatted;
    }

    /**
     * تبدیل تاریخ MySQL به شمسی
     */
    public static function mysql_to_jalali($mysql_date, $format = 'Y/m/d H:i') {
        if (empty($mysql_date)) {
            return '-';
        }

        $timestamp = strtotime($mysql_date);
        return self::format($format, $timestamp);
    }
}
