<?php
/**
 * Plugin Name: WooCommerce Admin Approval Gateway
 * Plugin URI: https://example.com
 * Description: درگاه پرداخت با تایید مدیر - نسخه حرفه‌ای
 * Version: 1.2.0
 * Author: Bahador
 * Author URI: https://example.com
 * Text Domain: wc-admin-approval-gateway
 * Domain Path: /languages
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * WC requires at least: 5.0
 * WC tested up to: 9.0
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

// جلوگیری از دسترسی مستقیم
if (!defined('ABSPATH')) {
    exit;
}

// تعریف مسیرها
define('WC_ADMIN_APPROVAL_GATEWAY_VERSION', '1.2.0');
define('WC_ADMIN_APPROVAL_GATEWAY_PATH', plugin_dir_path(__FILE__));
define('WC_ADMIN_APPROVAL_GATEWAY_URL', plugin_dir_url(__FILE__));

// بررسی وجود ووکامرس
function wc_admin_approval_gateway_check_woocommerce() {
    if (!class_exists('WooCommerce')) {
        add_action('admin_notices', function() {
            echo '<div class="error"><p><strong>درگاه پرداخت با تایید مدیر</strong> نیاز به فعال بودن افزونه ووکامرس دارد.</p></div>';
        });
        return false;
    }
    return true;
}

// بارگذاری کلاس‌ها
function wc_admin_approval_gateway_init() {
    if (!wc_admin_approval_gateway_check_woocommerce()) {
        return;
    }

    // بارگذاری فایل‌های مورد نیاز
    require_once WC_ADMIN_APPROVAL_GATEWAY_PATH . 'includes/class-wc-persian-date.php';
    require_once WC_ADMIN_APPROVAL_GATEWAY_PATH . 'includes/class-wc-admin-approval-gateway.php';
    require_once WC_ADMIN_APPROVAL_GATEWAY_PATH . 'includes/class-wc-admin-approval-manager.php';

    // راه‌اندازی مدیر تایید
    WC_Admin_Approval_Manager::get_instance();

    // افزودن درگاه به ووکامرس
    add_filter('woocommerce_payment_gateways', 'wc_add_admin_approval_gateway');
}
add_action('plugins_loaded', 'wc_admin_approval_gateway_init', 11);

/**
 * افزودن درگاه پرداخت به لیست درگاه‌های ووکامرس
 */
function wc_add_admin_approval_gateway($gateways) {
    $gateways[] = 'WC_Admin_Approval_Gateway';
    return $gateways;
}

/**
 * لینک به تنظیمات در صفحه افزونه‌ها
 */
function wc_admin_approval_gateway_settings_link($links) {
    $settings_link = '<a href="' . admin_url('admin.php?page=wc-settings&tab=checkout&section=admin_approval_gateway') . '">تنظیمات</a>';
    array_unshift($links, $settings_link);
    return $links;
}
add_filter('plugin_action_links_' . plugin_basename(__FILE__), 'wc_admin_approval_gateway_settings_link');

/**
 * فعال‌سازی افزونه
 */
register_activation_hook(__FILE__, function() {
    // ایجاد cron job برای بررسی انقضا
    if (!wp_next_scheduled('wc_admin_approval_check_expirations')) {
        wp_schedule_event(time(), 'hourly', 'wc_admin_approval_check_expirations');
    }

    flush_rewrite_rules();
});

/**
 * غیرفعال‌سازی افزونه
 */
register_deactivation_hook(__FILE__, function() {
    // حذف cron job
    $timestamp = wp_next_scheduled('wc_admin_approval_check_expirations');
    if ($timestamp) {
        wp_unschedule_event($timestamp, 'wc_admin_approval_check_expirations');
    }

    flush_rewrite_rules();
});
