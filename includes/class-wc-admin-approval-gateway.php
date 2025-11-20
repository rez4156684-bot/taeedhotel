<?php
/**
 * کلاس درگاه پرداخت با تایید مدیر
 *
 * @package WC_Admin_Approval_Gateway
 */

if (!defined('ABSPATH')) {
    exit;
}

class WC_Admin_Approval_Gateway extends WC_Payment_Gateway {

    /**
     * Constructor
     */
    public function __construct() {
        $this->id = 'admin_approval_gateway';
        $this->icon = '';
        $this->has_fields = false;
        $this->method_title = 'درگاه تایید مدیر';
        $this->method_description = 'سفارشات باید توسط مدیر تایید شوند قبل از اینکه مشتری بتواند پرداخت کند';

        // بارگذاری تنظیمات
        $this->init_form_fields();
        $this->init_settings();

        // تنظیمات عمومی
        $this->title = $this->get_option('title');
        $this->description = $this->get_option('description');
        $this->enabled = $this->get_option('enabled');

        // تنظیمات پیشرفته
        $this->approval_timeout = $this->get_option('approval_timeout', 1440);
        $this->payment_timeout = $this->get_option('payment_timeout', 1440);
        $this->auto_reject_expired = $this->get_option('auto_reject_expired', 'yes');

        // ایمیل‌ها
        $this->admin_email_enabled = $this->get_option('admin_email_enabled', 'yes');
        $this->customer_email_enabled = $this->get_option('customer_email_enabled', 'yes');

        // پیامک
        $this->sms_enabled = $this->get_option('sms_enabled', 'no');
        $this->admin_phone = $this->get_option('admin_phone', '');

        // ذخیره تنظیمات
        add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));

        // اضافه کردن توضیحات در صفحه چک‌اوت
        add_action('woocommerce_after_checkout_form', array($this, 'add_checkout_notice'));

        // محدود کردن درگاه‌ها - با priority بالا
        add_filter('woocommerce_available_payment_gateways', array($this, 'filter_payment_gateways'), 999, 1);
    }

    /**
     * تعریف فیلدهای تنظیمات
     */
    public function init_form_fields() {
        $this->form_fields = array(
            'enabled' => array(
                'title' => 'فعال/غیرفعال',
                'type' => 'checkbox',
                'label' => 'فعال کردن درگاه تایید مدیر',
                'default' => 'no'
            ),
            'title' => array(
                'title' => 'عنوان',
                'type' => 'text',
                'description' => 'عنوانی که کاربر در صفحه چک‌اوت می‌بیند',
                'default' => 'پرداخت با تایید مدیر',
                'desc_tip' => true,
            ),
            'description' => array(
                'title' => 'توضیحات',
                'type' => 'textarea',
                'description' => 'توضیحاتی که در صفحه چک‌اوت نمایش داده می‌شود',
                'default' => 'سفارش شما پس از تایید مدیر قابل پرداخت خواهد بود.',
                'desc_tip' => true,
            ),

            // تنظیمات زمان
            'timing_section' => array(
                'title' => 'تنظیمات زمان‌بندی',
                'type' => 'title',
                'description' => 'تنظیم زمان انقضای تایید و پرداخت',
            ),
            'approval_timeout' => array(
                'title' => 'زمان انقضای تایید (دقیقه)',
                'type' => 'number',
                'description' => 'مدت زمانی که مدیر برای تایید سفارش وقت دارد',
                'default' => 1440,
                'custom_attributes' => array(
                    'min' => 1,
                    'step' => 1
                ),
                'desc_tip' => true,
            ),
            'payment_timeout' => array(
                'title' => 'زمان انقضای پرداخت (دقیقه)',
                'type' => 'number',
                'description' => 'مدت زمانی که مشتری پس از تایید برای پرداخت وقت دارد',
                'default' => 1440,
                'custom_attributes' => array(
                    'min' => 1,
                    'step' => 1
                ),
                'desc_tip' => true,
            ),
            'auto_reject_expired' => array(
                'title' => 'رد خودکار سفارشات منقضی',
                'type' => 'checkbox',
                'label' => 'سفارشات منقضی شده به صورت خودکار لغو شوند',
                'default' => 'yes'
            ),

            // تنظیمات ایمیل
            'email_section' => array(
                'title' => 'تنظیمات ایمیل',
                'type' => 'title',
                'description' => 'تنظیمات ارسال ایمیل به مدیر و مشتری',
            ),
            'admin_email_enabled' => array(
                'title' => 'ایمیل به مدیر',
                'type' => 'checkbox',
                'label' => 'ارسال ایمیل به مدیر هنگام ثبت سفارش جدید',
                'default' => 'yes'
            ),
            'customer_email_enabled' => array(
                'title' => 'ایمیل به مشتری',
                'type' => 'checkbox',
                'label' => 'ارسال ایمیل به مشتری هنگام تایید/رد سفارش',
                'default' => 'yes'
            ),

            // تنظیمات پیامک
            'sms_section' => array(
                'title' => 'تنظیمات پیامک',
                'type' => 'title',
                'description' => 'برای استفاده از پیامک، باید یک افزونه پیامک نصب شده باشد',
            ),
            'sms_enabled' => array(
                'title' => 'فعالسازی پیامک',
                'type' => 'checkbox',
                'label' => 'ارسال پیامک برای تغییر وضعیت سفارش',
                'default' => 'no'
            ),
            'admin_phone' => array(
                'title' => 'شماره تلفن مدیر',
                'type' => 'text',
                'description' => 'شماره تلفن مدیر برای دریافت پیامک سفارشات جدید',
                'default' => '',
                'desc_tip' => true,
            ),
        );
    }

    /**
     * پردازش پرداخت
     */
    public function process_payment($order_id) {
        $order = wc_get_order($order_id);

        if (!$order) {
            wc_add_notice('خطا در پردازش سفارش', 'error');
            return array('result' => 'failure');
        }

        // تنظیم وضعیت سفارش به "منتظر تایید مدیر"
        $order->update_status('awaiting-approval', 'در انتظار تایید مدیر - ');

        // ذخیره اطلاعات مورد نیاز - همه سفارشات نیاز به تایید دارند
        update_post_meta($order_id, '_requires_admin_approval', 'yes');
        update_post_meta($order_id, '_approval_request_time', current_time('mysql'));

        // محاسبه زمان انقضا
        $approval_timeout_minutes = intval($this->approval_timeout);
        $current_timestamp = current_time('timestamp');
        $expiration_timestamp = $current_timestamp + ($approval_timeout_minutes * 60);
        update_post_meta($order_id, '_approval_expiration_timestamp', $expiration_timestamp);

        // خالی کردن سبد خرید
        WC()->cart->empty_cart();

        // ارسال ایمیل به مدیر
        if ($this->admin_email_enabled === 'yes') {
            $this->send_admin_notification($order);
        }

        // ارسال پیامک به مدیر
        if ($this->sms_enabled === 'yes' && !empty($this->admin_phone)) {
            $this->send_admin_sms($order);
        }

        // انتقال به صفحه تشکر
        return array(
            'result' => 'success',
            'redirect' => $this->get_return_url($order)
        );
    }

    /**
     * ارسال ایمیل اطلاع‌رسانی به مدیر
     */
    private function send_admin_notification($order) {
        $admin_email = get_option('admin_email');
        $subject = sprintf('سفارش جدید در انتظار تایید - #%s', $order->get_order_number());

        $message = sprintf(
            "سفارش جدیدی در انتظار تایید شماست:\n\n" .
            "شماره سفارش: #%s\n" .
            "مشتری: %s\n" .
            "مبلغ: %s\n" .
            "تاریخ: %s\n\n" .
            "برای مشاهده و تایید سفارش به پنل مدیریت مراجعه کنید:\n%s",
            $order->get_order_number(),
            $order->get_billing_first_name() . ' ' . $order->get_billing_last_name(),
            wc_price($order->get_total()),
            WC_Persian_Date::format('Y/m/d H:i'),
            admin_url('admin.php?page=wc-admin-approval-orders')
        );

        wp_mail($admin_email, $subject, $message);
    }

    /**
     * استخراج اطلاعات رزرو هتل از JetBooking
     */
    private function get_booking_details($order) {
        $booking_details = array(
            'hotel_name' => '',
            'room_name' => '',
            'checkin_date' => '',
            'checkout_date' => '',
        );

        $items = $order->get_items();

        if (!empty($items)) {
            // دریافت اولین آیتم سفارش (معمولا یک رزرو هتل است)
            $item = reset($items);
            $item_id = $item->get_id();

            // نام هتل - ابتدا از متای JetBooking، در غیر این صورت نام محصول
            $booking_details['hotel_name'] = wc_get_order_item_meta($item_id, '_property_name', true);
            if (empty($booking_details['hotel_name'])) {
                $booking_details['hotel_name'] = $item->get_name();
            }

            // نام اتاق - ابتدا از متای JetBooking، در غیر این صورت نام محصول
            $booking_details['room_name'] = wc_get_order_item_meta($item_id, '_room_name', true);
            if (empty($booking_details['room_name'])) {
                $booking_details['room_name'] = $item->get_name();
            }

            // تاریخ ورود
            $checkin = wc_get_order_item_meta($item_id, '_checkin_date', true);
            if (!empty($checkin)) {
                // تبدیل به تاریخ شمسی
                $booking_details['checkin_date'] = WC_Persian_Date::format('Y/m/d', strtotime($checkin));
            }

            // تاریخ خروج
            $checkout = wc_get_order_item_meta($item_id, '_checkout_date', true);
            if (!empty($checkout)) {
                // تبدیل به تاریخ شمسی
                $booking_details['checkout_date'] = WC_Persian_Date::format('Y/m/d', strtotime($checkout));
            }
        }

        return $booking_details;
    }

    /**
     * ارسال پیامک به مدیر
     */
    private function send_admin_sms($order) {
        // استخراج اطلاعات رزرو هتل
        $booking = $this->get_booking_details($order);

        // اگر اطلاعات رزرو موجود است، پیام مفصل ارسال کن
        if (!empty($booking['checkin_date']) && !empty($booking['checkout_date'])) {
            $message = sprintf(
                "رزرو جدید #%s\n%s\nاتاق: %s\nورود: %s\nخروج: %s\n%s - %s",
                $order->get_order_number(),
                $booking['hotel_name'],
                $booking['room_name'],
                $booking['checkin_date'],
                $booking['checkout_date'],
                $order->get_billing_first_name() . ' ' . $order->get_billing_last_name(),
                wc_price($order->get_total())
            );
        } else {
            // اگر اطلاعات رزرو موجود نیست، پیام ساده ارسال کن
            $message = sprintf(
                "سفارش جدید #%s - %s - %s",
                $order->get_order_number(),
                $order->get_billing_first_name() . ' ' . $order->get_billing_last_name(),
                wc_price($order->get_total())
            );
        }

        // استفاده از هوک برای افزونه‌های پیامک
        do_action('wc_admin_approval_send_sms', $this->admin_phone, $message, $order);
    }

    /**
     * نمایش پیام در صفحه چک‌اوت
     */
    public function add_checkout_notice() {
        if ($this->enabled === 'yes' && is_checkout() && !is_wc_endpoint_url('order-pay')) {
            ?>
            <style>
                .wc-admin-approval-notice {
                    background: #e7f3ff;
                    border: 2px solid #007bff;
                    border-radius: 5px;
                    padding: 15px;
                    margin: 20px 0;
                    display: none;
                }
                .wc-admin-approval-notice.show {
                    display: block;
                }
                .wc-admin-approval-notice h4 {
                    margin: 0 0 10px 0;
                    color: #004085;
                }
                .wc-admin-approval-notice p {
                    margin: 0;
                    color: #004085;
                }
                .wc-admin-approval-notice ul {
                    margin: 10px 0 0 20px;
                }
                .wc-admin-approval-notice ul li {
                    color: #004085;
                }
            </style>

            <div class="wc-admin-approval-notice show">
                <h4>📋 توجه: سفارش شما نیاز به تایید مدیر دارد</h4>
                <p>تمام سفارشات باید قبل از پرداخت توسط مدیر تایید شوند.</p>
                <ul>
                    <li><strong>مرحله 1:</strong> سفارش شما ثبت و برای مدیر ارسال می‌شود</li>
                    <li><strong>مرحله 2:</strong> مدیر سفارش را بررسی و تایید می‌کند</li>
                    <li><strong>مرحله 3:</strong> لینک پرداخت برای شما ارسال می‌شود</li>
                    <li><strong>مرحله 4:</strong> شما می‌توانید با درگاه دلخواه پرداخت کنید</li>
                </ul>
                <p style="margin-top: 10px;"><strong>زمان انقضا برای تایید:</strong> <?php echo intval($this->approval_timeout); ?> دقیقه</p>
                <p style="margin-top: 5px;"><strong>زمان انقضا برای پرداخت (بعد از تایید):</strong> <?php echo intval($this->payment_timeout); ?> دقیقه</p>
            </div>
            <?php
        }
    }

    /**
     * بررسی اینکه آیا درگاه در دسترس است
     */
    public function is_available() {
        if ($this->enabled === 'no') {
            return false;
        }

        return parent::is_available();
    }

    /**
     * فیلتر کردن درگاه‌های پرداخت
     *
     * منطق جدید:
     * 1. در صفحه checkout (قبل از ثبت سفارش): فقط درگاه تایید مدیر نمایش داده شود
     * 2. در صفحه order-pay (بعد از تایید): همه درگاه‌ها بجز تایید مدیر نمایش داده شود
     */
    public function filter_payment_gateways($available_gateways) {
        // اگر درگاه غیرفعال است، هیچ کاری نکن
        if ($this->enabled === 'no') {
            return $available_gateways;
        }

        // بررسی آیا در حال پرداخت سفارش موجود هستیم (order-pay)
        $is_order_pay = is_wc_endpoint_url('order-pay');

        if ($is_order_pay) {
            // در صفحه order-pay
            global $wp;
            $order_id = null;

            if (isset($wp->query_vars['order-pay'])) {
                $order_id = absint($wp->query_vars['order-pay']);
            }

            if ($order_id) {
                $order = wc_get_order($order_id);

                if ($order) {
                    $requires_approval = get_post_meta($order_id, '_requires_admin_approval', true);

                    // اگر سفارش نیاز به تایید داشت و الان تایید شده (pending)
                    if ($requires_approval === 'yes' && $order->get_status() === 'pending') {
                        // درگاه تایید مدیر را حذف کن - بقیه درگاه‌ها نمایش داده شوند
                        if (isset($available_gateways['admin_approval_gateway'])) {
                            unset($available_gateways['admin_approval_gateway']);
                        }
                        return $available_gateways;
                    }
                }
            }
        } else if (is_checkout()) {
            // در صفحه checkout (قبل از ثبت سفارش)
            // فقط درگاه تایید مدیر را نگه دار، بقیه را حذف کن
            $filtered_gateways = array();
            if (isset($available_gateways['admin_approval_gateway'])) {
                $filtered_gateways['admin_approval_gateway'] = $available_gateways['admin_approval_gateway'];
            }
            return $filtered_gateways;
        }

        return $available_gateways;
    }
}
