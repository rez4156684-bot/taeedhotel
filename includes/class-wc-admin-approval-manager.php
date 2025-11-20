<?php
/**
 * کلاس مدیریت تایید سفارشات
 *
 * @package WC_Admin_Approval_Gateway
 */

if (!defined('ABSPATH')) {
    exit;
}

class WC_Admin_Approval_Manager {

    private static $instance = null;

    const DEFAULT_APPROVAL_TIMEOUT = 1440;
    const DEFAULT_PAYMENT_TIMEOUT = 1440;

    /**
     * Singleton instance
     */
    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Constructor
     */
    private function __construct() {
        $this->init_hooks();
    }

    /**
     * Initialize hooks
     */
    private function init_hooks() {
        // ثبت وضعیت‌های سفارشی
        add_action('init', array($this, 'register_custom_order_statuses'));
        add_filter('wc_order_statuses', array($this, 'add_custom_order_statuses'));
        add_filter('bulk_actions-edit-shop_order', array($this, 'add_bulk_actions'));
        add_filter('woocommerce_reports_order_statuses', array($this, 'add_custom_statuses_to_reports'));

        // مدیریت محصولات - حذف شد چون دیگر نیاز نیست
        // همه محصولات به صورت پیش‌فرض نیاز به تایید دارند

        // مدیریت سفارشات
        add_filter('woocommerce_payment_complete_order_status', array($this, 'prevent_auto_complete'), 10, 3);

        // نمایش در صفحه thankyou
        add_action('woocommerce_thankyou', array($this, 'show_payment_link_with_timer'), 5);

        // پنل مدیریت
        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('admin_post_approve_order_payment', array($this, 'approve_order_payment'));
        add_action('admin_post_reject_order_payment', array($this, 'reject_order_payment'));

        // پنل کاربری
        add_filter('woocommerce_account_menu_items', array($this, 'add_my_account_menu_item'));
        add_action('woocommerce_account_pending-payments_endpoint', array($this, 'pending_payments_content'));
        add_action('init', array($this, 'add_pending_payments_endpoint'), 20);

        // ستون‌ها و نمایش
        add_filter('manage_edit-shop_order_columns', array($this, 'add_approval_column'));
        add_action('manage_shop_order_posts_custom_column', array($this, 'approval_column_content'), 10, 2);
        add_action('woocommerce_admin_order_data_after_order_details', array($this, 'display_approval_status_in_order'));

        // AJAX
        add_action('wp_ajax_check_approval_status', array($this, 'ajax_check_approval_status'));
        add_action('wp_ajax_nopriv_check_approval_status', array($this, 'ajax_check_approval_status'));

        // اکشن‌های سفارش
        add_filter('woocommerce_admin_order_actions', array($this, 'add_custom_order_actions'), 10, 2);
        add_action('admin_action_approve_order', array($this, 'process_approve_order_action'));
        add_action('admin_action_reject_order', array($this, 'process_reject_order_action'));

        // استایل
        add_action('admin_head', array($this, 'add_custom_status_colors'));
        add_action('wp_head', array($this, 'add_frontend_styles'));

        // Cron
        add_action('wc_admin_approval_check_expirations', array($this, 'check_order_expirations'));

        // Hook بعد از تایید
        add_action('woocommerce_order_status_pending', array($this, 'handle_order_approved_to_pending'), 10, 2);

        // پیامک
        add_filter('woocommerce_order_status_changed', array($this, 'set_sms_global_order'), 10, 4);
        add_filter('wc_parsgreen_sms_text', array($this, 'replace_sms_placeholders'), 999, 2);
        add_filter('woocommerce_sms_text', array($this, 'replace_sms_placeholders'), 999, 2);
    }

    /**
     * ثبت وضعیت‌های سفارشی
     */
    public function register_custom_order_statuses() {
        register_post_status('wc-awaiting-approval', array(
            'label' => 'منتظر تایید مدیر',
            'public' => true,
            'exclude_from_search' => false,
            'show_in_admin_all_list' => true,
            'show_in_admin_status_list' => true,
            'label_count' => _n_noop('منتظر تایید مدیر <span class="count">(%s)</span>', 'منتظر تایید مدیر <span class="count">(%s)</span>')
        ));

        register_post_status('wc-approval-expired', array(
            'label' => 'منقضی شده',
            'public' => true,
            'exclude_from_search' => false,
            'show_in_admin_all_list' => true,
            'show_in_admin_status_list' => true,
            'label_count' => _n_noop('منقضی شده <span class="count">(%s)</span>', 'منقضی شده <span class="count">(%s)</span>')
        ));
    }

    /**
     * افزودن وضعیت‌های سفارشی به لیست
     */
    public function add_custom_order_statuses($order_statuses) {
        $new_order_statuses = array();

        foreach ($order_statuses as $key => $status) {
            $new_order_statuses[$key] = $status;

            if ('wc-processing' === $key) {
                $new_order_statuses['wc-awaiting-approval'] = 'منتظر تایید مدیر';
                $new_order_statuses['wc-approval-expired'] = 'منقضی شده';
            }
        }

        return $new_order_statuses;
    }

    /**
     * افزودن به گزارشات
     */
    public function add_custom_statuses_to_reports($statuses) {
        $statuses[] = 'awaiting-approval';
        $statuses[] = 'approval-expired';
        return $statuses;
    }

    /**
     * افزودن عملیات گروهی
     */
    public function add_bulk_actions($actions) {
        $actions['approve_orders'] = 'تایید سفارشات';
        $actions['reject_orders'] = 'رد سفارشات';
        return $actions;
    }

    /**
     * جلوگیری از تکمیل خودکار
     */
    public function prevent_auto_complete($status, $order_id, $order) {
        $requires_approval = get_post_meta($order_id, '_requires_admin_approval', true);

        if ($requires_approval === 'yes') {
            return 'processing';
        }

        return $status;
    }

    /**
     * نمایش لینک پرداخت با تایمر
     */
    public function show_payment_link_with_timer($order_id) {
        $order = wc_get_order($order_id);

        if (!$order) {
            return;
        }

        $requires_approval = get_post_meta($order_id, '_requires_admin_approval', true);

        if ($requires_approval !== 'yes') {
            return;
        }

        $order_status = $order->get_status();

        ?>
        <style>
            .approval-status-box {
                background: #f8f9fa;
                border: 2px solid #dee2e6;
                border-radius: 8px;
                padding: 25px;
                margin: 20px 0;
                text-align: center;
            }
            .approval-status-box.awaiting {
                border-color: #ffc107;
                background: #fff3cd;
            }
            .approval-status-box.approved {
                border-color: #28a745;
                background: #d4edda;
            }
            .approval-status-box.expired {
                border-color: #6c757d;
                background: #e2e3e5;
            }
            .approval-status-box h3 {
                margin: 0 0 15px 0;
                font-size: 24px;
            }
            .approval-timer {
                font-size: 36px;
                font-weight: bold;
                margin: 20px 0;
                font-family: monospace;
                direction: ltr;
            }
            .approval-timer.warning {
                color: #dc3545;
                animation: pulse 1s infinite;
            }
            @keyframes pulse {
                0%, 100% { opacity: 1; }
                50% { opacity: 0.5; }
            }
            .payment-link-box {
                background: #e7f3ff;
                border: 2px solid #007bff;
                border-radius: 8px;
                padding: 20px;
                margin: 20px 0;
            }
            .payment-link-box input {
                width: 100%;
                padding: 12px;
                font-size: 14px;
                border: 1px solid #ced4da;
                border-radius: 4px;
                margin-top: 10px;
            }
            .payment-button {
                display: inline-block;
                background: #28a745;
                color: white;
                padding: 15px 30px;
                border-radius: 5px;
                text-decoration: none;
                font-size: 18px;
                font-weight: bold;
                margin-top: 15px;
                transition: background 0.3s;
            }
            .payment-button:hover {
                background: #218838;
                color: white;
            }
        </style>

        <?php if ($order_status === 'awaiting-approval'):
            $expiration_timestamp = get_post_meta($order_id, '_approval_expiration_timestamp', true);
            $current_timestamp = current_time('timestamp');
            $remaining_seconds = $expiration_timestamp ? ($expiration_timestamp - $current_timestamp) : 0;
        ?>
            <div class="approval-status-box awaiting">
                <h3>⏳ سفارش شما در انتظار تایید مدیر است</h3>
                <p>سفارش شما با موفقیت ثبت شد و در حال بررسی توسط مدیر می‌باشد.</p>

                <?php if ($remaining_seconds > 0): ?>
                    <div class="approval-timer" id="approval-timer"
                         data-expiration="<?php echo esc_attr($expiration_timestamp); ?>"
                         data-current="<?php echo esc_attr($current_timestamp); ?>">
                        <?php echo $this->format_remaining_time($remaining_seconds); ?>
                    </div>
                    <p>زمان باقیمانده برای تایید توسط مدیر</p>
                <?php else: ?>
                    <div class="approval-timer warning">منقضی شده</div>
                <?php endif; ?>

                <p style="margin-top: 20px;">
                    <small>پس از تایید سفارش توسط مدیر، لینک پرداخت برای شما ارسال خواهد شد.</small>
                </p>
            </div>

            <script>
            jQuery(document).ready(function($) {
                var timerElement = $('#approval-timer');
                if (timerElement.length === 0) return;

                var expirationTime = parseInt(timerElement.data('expiration'));
                var currentTime = parseInt(timerElement.data('current'));
                var orderId = <?php echo $order_id; ?>;
                var nonce = '<?php echo wp_create_nonce('check_approval_status_' . $order_id); ?>';

                // محاسبه offset بین سرور و کلاینت
                var serverTimestamp = currentTime;
                var clientTimestamp = Math.floor(Date.now() / 1000);
                var timeOffset = serverTimestamp - clientTimestamp;

                // به‌روزرسانی تایمر
                function updateTimer() {
                    var now = Math.floor(Date.now() / 1000) + timeOffset;
                    var remaining = expirationTime - now;

                    if (remaining <= 0) {
                        timerElement.html('منقضی شده').addClass('warning');
                        clearInterval(timerInterval);
                        clearInterval(statusCheckInterval);
                        setTimeout(function() { location.reload(); }, 2000);
                        return;
                    }

                    var hours = Math.floor(remaining / 3600);
                    var minutes = Math.floor((remaining % 3600) / 60);
                    var seconds = remaining % 60;

                    var timeString = String(hours).padStart(2, '0') + ':' +
                                   String(minutes).padStart(2, '0') + ':' +
                                   String(seconds).padStart(2, '0');

                    timerElement.html(timeString);

                    if (remaining < 300) {
                        timerElement.addClass('warning');
                    }
                }

                // بررسی وضعیت تایید
                function checkStatus() {
                    $.ajax({
                        url: '<?php echo admin_url('admin-ajax.php'); ?>',
                        type: 'POST',
                        data: {
                            action: 'check_approval_status',
                            order_id: orderId,
                            nonce: nonce
                        },
                        success: function(response) {
                            if (response.success && response.data.status === 'pending') {
                                location.reload();
                            }
                        }
                    });
                }

                if (expirationTime > 0) {
                    updateTimer();
                    var timerInterval = setInterval(updateTimer, 1000);
                    var statusCheckInterval = setInterval(checkStatus, 10000);
                }
            });
            </script>

        <?php elseif ($order_status === 'pending'):
            $payment_expiration = get_post_meta($order_id, '_payment_expiration_timestamp', true);
            $current_timestamp = current_time('timestamp');
            $remaining_seconds = $payment_expiration ? ($payment_expiration - $current_timestamp) : 0;
            $payment_url = $order->get_checkout_payment_url();
        ?>
            <div class="approval-status-box approved">
                <h3>✅ سفارش شما تایید شد!</h3>
                <p>سفارش شما توسط مدیر تایید شد و اکنون آماده پرداخت است.</p>

                <?php if ($remaining_seconds > 0): ?>
                    <div class="approval-timer" id="payment-timer"
                         data-expiration="<?php echo esc_attr($payment_expiration); ?>"
                         data-current="<?php echo esc_attr($current_timestamp); ?>">
                        <?php echo $this->format_remaining_time($remaining_seconds); ?>
                    </div>
                    <p>زمان باقیمانده برای پرداخت</p>
                <?php else: ?>
                    <div class="approval-timer warning">زمان پرداخت منقضی شده</div>
                <?php endif; ?>
            </div>

            <?php if ($remaining_seconds > 0): ?>
            <div class="payment-link-box">
                <h4>🔗 لینک پرداخت شما:</h4>
                <input type="text" readonly value="<?php echo esc_url($payment_url); ?>" onclick="this.select();" />
                <br>
                <a href="<?php echo esc_url($payment_url); ?>" class="payment-button">پرداخت سفارش</a>
            </div>
            <?php endif; ?>

            <script>
            jQuery(document).ready(function($) {
                var timerElement = $('#payment-timer');
                if (timerElement.length === 0) return;

                var expirationTime = parseInt(timerElement.data('expiration'));
                var currentTime = parseInt(timerElement.data('current'));

                // محاسبه offset
                var serverTimestamp = currentTime;
                var clientTimestamp = Math.floor(Date.now() / 1000);
                var timeOffset = serverTimestamp - clientTimestamp;

                function updateTimer() {
                    var now = Math.floor(Date.now() / 1000) + timeOffset;
                    var remaining = expirationTime - now;

                    if (remaining <= 0) {
                        timerElement.html('منقضی شده').addClass('warning');
                        clearInterval(timerInterval);
                        $('.payment-link-box').fadeOut();
                        setTimeout(function() { location.reload(); }, 2000);
                        return;
                    }

                    var hours = Math.floor(remaining / 3600);
                    var minutes = Math.floor((remaining % 3600) / 60);
                    var seconds = remaining % 60;

                    var timeString = String(hours).padStart(2, '0') + ':' +
                                   String(minutes).padStart(2, '0') + ':' +
                                   String(seconds).padStart(2, '0');

                    timerElement.html(timeString);

                    if (remaining < 300) {
                        timerElement.addClass('warning');
                    }
                }

                if (expirationTime > 0) {
                    updateTimer();
                    var timerInterval = setInterval(updateTimer, 1000);
                }
            });
            </script>

        <?php elseif ($order_status === 'approval-expired' || $order_status === 'cancelled'): ?>
            <div class="approval-status-box expired">
                <h3>⚠️ سفارش منقضی شده</h3>
                <p>متأسفانه زمان این سفارش به پایان رسیده است.</p>
                <p>در صورت نیاز می‌توانید سفارش جدیدی ثبت کنید.</p>
            </div>
        <?php endif;
    }

    /**
     * فرمت زمان باقیمانده
     */
    private function format_remaining_time($seconds) {
        if ($seconds <= 0) {
            return 'منقضی شده';
        }

        $hours = floor($seconds / 3600);
        $minutes = floor(($seconds % 3600) / 60);
        $secs = $seconds % 60;

        return sprintf('%02d:%02d:%02d', $hours, $minutes, $secs);
    }

    /**
     * افزودن منو پنل مدیریت
     */
    public function add_admin_menu() {
        add_menu_page(
            'مدیریت تایید سفارشات',
            'تایید سفارشات',
            'manage_woocommerce',
            'wc-admin-approval-orders',
            array($this, 'admin_orders_page'),
            'dashicons-yes-alt',
            56
        );
    }

    /**
     * صفحه مدیریت سفارشات
     */
    public function admin_orders_page() {
        $tab = isset($_GET['tab']) ? sanitize_key($_GET['tab']) : 'awaiting';

        ?>
        <div class="wrap">
            <h1>مدیریت تایید سفارشات</h1>

            <h2 class="nav-tab-wrapper">
                <a href="?page=wc-admin-approval-orders&tab=awaiting" class="nav-tab <?php echo $tab === 'awaiting' ? 'nav-tab-active' : ''; ?>">
                    در انتظار تایید
                </a>
                <a href="?page=wc-admin-approval-orders&tab=approved" class="nav-tab <?php echo $tab === 'approved' ? 'nav-tab-active' : ''; ?>">
                    تایید شده
                </a>
                <a href="?page=wc-admin-approval-orders&tab=expired" class="nav-tab <?php echo $tab === 'expired' ? 'nav-tab-active' : ''; ?>">
                    منقضی شده
                </a>
            </h2>

            <?php
            switch ($tab) {
                case 'awaiting':
                    $this->display_awaiting_orders();
                    break;
                case 'approved':
                    $this->display_approved_orders();
                    break;
                case 'expired':
                    $this->display_expired_orders();
                    break;
            }
            ?>
        </div>
        <?php
    }

    /**
     * نمایش سفارشات در انتظار تایید
     */
    private function display_awaiting_orders() {
        $orders = wc_get_orders(array(
            'status' => 'awaiting-approval',
            'limit' => -1,
            'meta_key' => '_requires_admin_approval',
            'meta_value' => 'yes',
            'orderby' => 'date',
            'order' => 'DESC'
        ));

        if (empty($orders)) {
            echo '<p>هیچ سفارشی در انتظار تایید نیست.</p>';
            return;
        }

        ?>
        <table class="wp-list-table widefat fixed striped">
            <thead>
                <tr>
                    <th>شماره سفارش</th>
                    <th>مشتری</th>
                    <th>مبلغ</th>
                    <th>تاریخ ثبت</th>
                    <th>زمان باقیمانده</th>
                    <th>عملیات</th>
                </tr>
            </thead>
            <tbody>
                <?php
                $current_timestamp = current_time('timestamp');
                foreach ($orders as $order):
                    $expiration = get_post_meta($order->get_id(), '_approval_expiration_timestamp', true);
                    $remaining = $expiration ? ($expiration - $current_timestamp) : 0;
                ?>
                <tr>
                    <td><a href="<?php echo esc_url(admin_url('post.php?post=' . $order->get_id() . '&action=edit')); ?>">
                        #<?php echo $order->get_order_number(); ?>
                    </a></td>
                    <td><?php echo esc_html($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()); ?></td>
                    <td><?php echo wc_price($order->get_total()); ?></td>
                    <td><?php echo WC_Persian_Date::mysql_to_jalali($order->get_date_created()->date('Y-m-d H:i:s')); ?></td>
                    <td style="<?php echo $remaining < 3600 ? 'color: red; font-weight: bold;' : ''; ?>">
                        <?php echo $this->format_remaining_time($remaining); ?>
                    </td>
                    <td>
                        <a href="<?php echo wp_nonce_url(admin_url('admin-post.php?action=approve_order_payment&order_id=' . $order->get_id()), 'approve-order'); ?>"
                           class="button button-primary">تایید</a>
                        <a href="<?php echo wp_nonce_url(admin_url('admin-post.php?action=reject_order_payment&order_id=' . $order->get_id()), 'reject-order'); ?>"
                           class="button button-secondary" onclick="return confirm('آیا مطمئن هستید؟');">رد</a>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }

    /**
     * نمایش سفارشات تایید شده
     */
    private function display_approved_orders() {
        $orders = wc_get_orders(array(
            'status' => 'pending',
            'limit' => 50,
            'meta_key' => '_requires_admin_approval',
            'meta_value' => 'yes',
            'orderby' => 'date',
            'order' => 'DESC'
        ));

        if (empty($orders)) {
            echo '<p>هیچ سفارش تایید شده‌ای وجود ندارد.</p>';
            return;
        }

        ?>
        <table class="wp-list-table widefat fixed striped">
            <thead>
                <tr>
                    <th>شماره سفارش</th>
                    <th>مشتری</th>
                    <th>مبلغ</th>
                    <th>تاریخ تایید</th>
                    <th>زمان باقیمانده پرداخت</th>
                    <th>لینک پرداخت</th>
                </tr>
            </thead>
            <tbody>
                <?php
                $current_timestamp = current_time('timestamp');
                foreach ($orders as $order):
                    $payment_expiration = get_post_meta($order->get_id(), '_payment_expiration_timestamp', true);
                    $remaining = $payment_expiration ? ($payment_expiration - $current_timestamp) : 0;
                    $approval_time = get_post_meta($order->get_id(), '_approval_time', true);
                ?>
                <tr>
                    <td><a href="<?php echo esc_url(admin_url('post.php?post=' . $order->get_id() . '&action=edit')); ?>">
                        #<?php echo $order->get_order_number(); ?>
                    </a></td>
                    <td><?php echo esc_html($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()); ?></td>
                    <td><?php echo wc_price($order->get_total()); ?></td>
                    <td><?php echo $approval_time ? WC_Persian_Date::mysql_to_jalali($approval_time) : '-'; ?></td>
                    <td style="<?php echo $remaining < 3600 ? 'color: red; font-weight: bold;' : ''; ?>">
                        <?php echo $this->format_remaining_time($remaining); ?>
                    </td>
                    <td>
                        <input type="text" readonly value="<?php echo esc_url($order->get_checkout_payment_url()); ?>"
                               style="width: 300px;" onclick="this.select();" />
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }

    /**
     * نمایش سفارشات منقضی شده
     */
    private function display_expired_orders() {
        $orders = wc_get_orders(array(
            'status' => 'approval-expired',
            'limit' => 50,
            'meta_key' => '_requires_admin_approval',
            'meta_value' => 'yes',
            'orderby' => 'date',
            'order' => 'DESC'
        ));

        if (empty($orders)) {
            echo '<p>هیچ سفارش منقضی شده‌ای وجود ندارد.</p>';
            return;
        }

        ?>
        <table class="wp-list-table widefat fixed striped">
            <thead>
                <tr>
                    <th>شماره سفارش</th>
                    <th>مشتری</th>
                    <th>مبلغ</th>
                    <th>تاریخ ثبت</th>
                    <th>عملیات</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($orders as $order): ?>
                <tr>
                    <td><a href="<?php echo esc_url(admin_url('post.php?post=' . $order->get_id() . '&action=edit')); ?>">
                        #<?php echo $order->get_order_number(); ?>
                    </a></td>
                    <td><?php echo esc_html($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()); ?></td>
                    <td><?php echo wc_price($order->get_total()); ?></td>
                    <td><?php echo WC_Persian_Date::mysql_to_jalali($order->get_date_created()->date('Y-m-d H:i:s')); ?></td>
                    <td>
                        <a href="<?php echo wp_nonce_url(admin_url('admin-post.php?action=approve_order_payment&order_id=' . $order->get_id()), 'approve-order'); ?>"
                           class="button button-primary">تایید مجدد</a>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }

    /**
     * تایید سفارش
     */
    public function approve_order_payment() {
        if (!isset($_GET['order_id']) || !wp_verify_nonce($_GET['_wpnonce'], 'approve-order')) {
            wp_die('درخواست نامعتبر است.');
        }

        $order_id = intval($_GET['order_id']);
        $this->approve_order($order_id);

        wp_redirect(wp_get_referer() ? wp_get_referer() : admin_url('admin.php?page=wc-admin-approval-orders'));
        exit;
    }

    /**
     * رد سفارش
     */
    public function reject_order_payment() {
        if (!isset($_GET['order_id']) || !wp_verify_nonce($_GET['_wpnonce'], 'reject-order')) {
            wp_die('درخواست نامعتبر است.');
        }

        $order_id = intval($_GET['order_id']);
        $order = wc_get_order($order_id);

        if ($order) {
            $order->update_status('cancelled', 'سفارش توسط مدیر رد شد - ');
            update_post_meta($order_id, '_approval_time', current_time('mysql'));

            // ارسال ایمیل به مشتری
            WC()->mailer()->emails['WC_Email_Cancelled_Order']->trigger($order_id);
        }

        wp_redirect(wp_get_referer() ? wp_get_referer() : admin_url('admin.php?page=wc-admin-approval-orders'));
        exit;
    }

    /**
     * تایید سفارش
     */
    private function approve_order($order_id) {
        $order = wc_get_order($order_id);

        if (!$order) {
            return;
        }

        // تغییر وضعیت به pending
        $order->update_status('pending', 'سفارش توسط مدیر تایید شد - ');

        // ذخیره زمان تایید
        update_post_meta($order_id, '_approval_time', current_time('mysql'));

        // محاسبه زمان انقضای پرداخت
        $gateway = new WC_Admin_Approval_Gateway();
        $payment_timeout = intval($gateway->payment_timeout);
        $current_timestamp = current_time('timestamp');
        $payment_expiration = $current_timestamp + ($payment_timeout * 60);
        update_post_meta($order_id, '_payment_expiration_timestamp', $payment_expiration);
    }

    /**
     * Handle order when approved
     */
    public function handle_order_approved_to_pending($order_id, $order) {
        $requires_approval = get_post_meta($order_id, '_requires_admin_approval', true);

        if ($requires_approval !== 'yes') {
            return;
        }

        // ارسال ایمیل به مشتری
        $gateway = new WC_Admin_Approval_Gateway();
        if ($gateway->customer_email_enabled === 'yes') {
            $this->send_customer_approval_email($order);
        }

        // ارسال پیامک
        if ($gateway->sms_enabled === 'yes') {
            $this->send_customer_approval_sms($order);
        }
    }

    /**
     * ارسال ایمیل تایید به مشتری
     */
    private function send_customer_approval_email($order) {
        $to = $order->get_billing_email();
        $subject = sprintf('سفارش شما تایید شد - #%s', $order->get_order_number());
        $payment_url = $order->get_checkout_payment_url();

        $message = sprintf(
            "سلام %s،\n\n" .
            "سفارش شما با شماره #%s توسط مدیر تایید شد.\n\n" .
            "اکنون می‌توانید سفارش خود را پرداخت کنید:\n%s\n\n" .
            "مبلغ قابل پرداخت: %s\n\n" .
            "با تشکر از شما",
            $order->get_billing_first_name(),
            $order->get_order_number(),
            $payment_url,
            wc_price($order->get_total())
        );

        wp_mail($to, $subject, $message);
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
     * ارسال پیامک تایید به مشتری
     */
    private function send_customer_approval_sms($order) {
        $phone = $order->get_billing_phone();
        $payment_url = $order->get_checkout_payment_url();

        // استخراج اطلاعات رزرو هتل
        $booking = $this->get_booking_details($order);

        // اگر اطلاعات رزرو موجود است، پیام مفصل ارسال کن
        if (!empty($booking['checkin_date']) && !empty($booking['checkout_date'])) {
            $message = sprintf(
                "رزرو شما تایید شد\n%s\nاتاق: %s\nورود: %s\nخروج: %s\nلینک پرداخت:\n%s",
                $booking['hotel_name'],
                $booking['room_name'],
                $booking['checkin_date'],
                $booking['checkout_date'],
                $payment_url
            );
        } else {
            // اگر اطلاعات رزرو موجود نیست، پیام ساده ارسال کن
            $message = sprintf(
                "سفارش شما تایید شد.\nلینک پرداخت:\n%s",
                $payment_url
            );
        }

        do_action('wc_admin_approval_send_sms', $phone, $message, $order);
    }

    /**
     * افزودن endpoint پنل کاربری
     */
    public function add_pending_payments_endpoint() {
        add_rewrite_endpoint('pending-payments', EP_ROOT | EP_PAGES);
    }

    /**
     * افزودن منو به پنل کاربری
     */
    public function add_my_account_menu_item($items) {
        $new_items = array();

        foreach ($items as $key => $value) {
            $new_items[$key] = $value;

            if ($key === 'orders') {
                $new_items['pending-payments'] = 'سفارشات در انتظار پرداخت';
            }
        }

        return $new_items;
    }

    /**
     * محتوای صفحه پنل کاربری
     */
    public function pending_payments_content() {
        $customer_orders = wc_get_orders(array(
            'customer' => get_current_user_id(),
            'status' => array('awaiting-approval', 'pending'),
            'meta_key' => '_requires_admin_approval',
            'meta_value' => 'yes',
            'limit' => -1,
        ));

        if (empty($customer_orders)) {
            echo '<p>شما هیچ سفارش در انتظار پرداختی ندارید.</p>';
            return;
        }

        ?>
        <h2>سفارشات در انتظار پرداخت</h2>
        <table class="woocommerce-orders-table shop_table shop_table_responsive my_account_orders">
            <thead>
                <tr>
                    <th>سفارش</th>
                    <th>تاریخ</th>
                    <th>وضعیت</th>
                    <th>مبلغ</th>
                    <th>عملیات</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($customer_orders as $order): ?>
                <tr>
                    <td><a href="<?php echo esc_url($order->get_view_order_url()); ?>">
                        #<?php echo $order->get_order_number(); ?>
                    </a></td>
                    <td><?php echo WC_Persian_Date::mysql_to_jalali($order->get_date_created()->date('Y-m-d H:i:s')); ?></td>
                    <td><?php echo wc_get_order_status_name($order->get_status()); ?></td>
                    <td><?php echo wc_price($order->get_total()); ?></td>
                    <td>
                        <?php if ($order->get_status() === 'pending'): ?>
                            <a href="<?php echo esc_url($order->get_checkout_payment_url()); ?>" class="button">پرداخت</a>
                        <?php else: ?>
                            <span>در انتظار تایید</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }

    /**
     * افزودن ستون تایید
     */
    public function add_approval_column($columns) {
        $new_columns = array();

        foreach ($columns as $key => $value) {
            $new_columns[$key] = $value;

            if ($key === 'order_status') {
                $new_columns['approval_status'] = 'وضعیت تایید';
            }
        }

        return $new_columns;
    }

    /**
     * محتوای ستون تایید
     */
    public function approval_column_content($column, $post_id) {
        if ($column !== 'approval_status') {
            return;
        }

        $requires_approval = get_post_meta($post_id, '_requires_admin_approval', true);

        if ($requires_approval !== 'yes') {
            echo '-';
            return;
        }

        $order = wc_get_order($post_id);
        $status = $order->get_status();

        $statuses = array(
            'awaiting-approval' => array('label' => 'در انتظار تایید', 'color' => '#ffc107'),
            'pending' => array('label' => 'تایید شده', 'color' => '#28a745'),
            'approval-expired' => array('label' => 'منقضی شده', 'color' => '#6c757d'),
            'cancelled' => array('label' => 'رد شده', 'color' => '#dc3545'),
        );

        if (isset($statuses[$status])) {
            echo '<mark class="order-status" style="background: ' . $statuses[$status]['color'] . '; color: #fff;">' . $statuses[$status]['label'] . '</mark>';
        } else {
            echo '-';
        }
    }

    /**
     * نمایش وضعیت تایید در سفارش
     */
    public function display_approval_status_in_order($order) {
        $requires_approval = get_post_meta($order->get_id(), '_requires_admin_approval', true);

        if ($requires_approval !== 'yes') {
            return;
        }

        $order_status = $order->get_status();
        $request_time = get_post_meta($order->get_id(), '_approval_request_time', true);

        echo '<div class="order_data_column" style="clear:both; float:none; width:100%;">';
        echo '<h3>وضعیت تایید پرداخت</h3>';

        $status_info = array(
            'awaiting-approval' => array('label' => 'منتظر تایید مدیر', 'color' => '#ffc107'),
            'pending' => array('label' => 'تایید شده - در انتظار پرداخت', 'color' => '#28a745'),
            'approval-expired' => array('label' => 'منقضی شده', 'color' => '#6c757d'),
            'cancelled' => array('label' => 'رد شده', 'color' => '#dc3545'),
        );

        if (isset($status_info[$order_status])) {
            echo '<p style="background: ' . $status_info[$order_status]['color'] . '; color: #fff; padding: 10px; border-radius: 5px;">';
            echo '<strong>وضعیت:</strong> ' . $status_info[$order_status]['label'];
            echo '</p>';
        }

        if ($request_time) {
            echo '<p><strong>زمان درخواست:</strong> ' . WC_Persian_Date::mysql_to_jalali($request_time, 'Y/m/d H:i') . '</p>';
        }

        if ($order_status === 'awaiting-approval') {
            $expiration_timestamp = get_post_meta($order->get_id(), '_approval_expiration_timestamp', true);
            if ($expiration_timestamp) {
                echo '<p><strong>زمان انقضا:</strong> ' . WC_Persian_Date::format('Y/m/d H:i', $expiration_timestamp) . '</p>';
                $current_timestamp = current_time('timestamp');
                $remaining_seconds = $expiration_timestamp - $current_timestamp;
                echo '<p><strong>زمان باقیمانده:</strong> ' . $this->format_remaining_time($remaining_seconds) . '</p>';
            }
        } elseif ($order_status === 'pending') {
            $approval_time = get_post_meta($order->get_id(), '_approval_time', true);
            if ($approval_time) {
                echo '<p><strong>زمان تایید:</strong> ' . WC_Persian_Date::mysql_to_jalali($approval_time, 'Y/m/d H:i') . '</p>';
            }

            $payment_expiration_timestamp = get_post_meta($order->get_id(), '_payment_expiration_timestamp', true);
            if ($payment_expiration_timestamp) {
                echo '<p><strong>زمان انقضا پرداخت:</strong> ' . WC_Persian_Date::format('Y/m/d H:i', $payment_expiration_timestamp) . '</p>';
                $current_timestamp = current_time('timestamp');
                $remaining_seconds = $payment_expiration_timestamp - $current_timestamp;
                echo '<p><strong>زمان باقیمانده برای پرداخت:</strong> ' . $this->format_remaining_time($remaining_seconds) . '</p>';
            }

            $payment_url = $order->get_checkout_payment_url();
            echo '<div style="margin-top: 15px; padding: 15px; background: #e8f5e9; border-right: 4px solid #28a745;">';
            echo '<p><strong>🔗 لینک پرداخت:</strong></p>';
            echo '<input type="text" readonly value="' . esc_url($payment_url) . '" style="width: 100%; padding: 8px; font-size: 12px;" onclick="this.select();">';
            echo '</div>';
        }

        echo '</div>';
    }

    /**
     * افزودن اکشن‌های سفارشی
     */
    public function add_custom_order_actions($actions, $order) {
        $requires_approval = get_post_meta($order->get_id(), '_requires_admin_approval', true);

        if ($requires_approval === 'yes') {
            $status = $order->get_status();

            if ($status === 'awaiting-approval' || $status === 'approval-expired') {
                $actions['approve_order'] = array(
                    'url' => wp_nonce_url(admin_url('admin.php?action=approve_order&order_id=' . $order->get_id()), 'approve-order'),
                    'name' => 'تایید سفارش',
                    'action' => 'approve_order',
                );

                $actions['reject_order'] = array(
                    'url' => wp_nonce_url(admin_url('admin.php?action=reject_order&order_id=' . $order->get_id()), 'reject-order'),
                    'name' => 'رد سفارش',
                    'action' => 'reject_order',
                );
            }
        }

        return $actions;
    }

    /**
     * پردازش تایید سفارش از اکشن
     */
    public function process_approve_order_action() {
        if (!isset($_GET['order_id']) || !wp_verify_nonce($_GET['_wpnonce'], 'approve-order')) {
            wp_die('درخواست نامعتبر است.');
        }

        $order_id = intval($_GET['order_id']);
        $this->approve_order($order_id);

        wp_redirect(wp_get_referer());
        exit;
    }

    /**
     * پردازش رد سفارش از اکشن
     */
    public function process_reject_order_action() {
        if (!isset($_GET['order_id']) || !wp_verify_nonce($_GET['_wpnonce'], 'reject-order')) {
            wp_die('درخواست نامعتبر است.');
        }

        $order_id = intval($_GET['order_id']);
        $order = wc_get_order($order_id);

        if ($order) {
            $order->update_status('cancelled', 'سفارش توسط مدیر رد شد - ');
            update_post_meta($order_id, '_approval_time', current_time('mysql'));
        }

        wp_redirect(wp_get_referer());
        exit;
    }

    /**
     * AJAX - بررسی وضعیت تایید
     */
    public function ajax_check_approval_status() {
        $order_id = isset($_POST['order_id']) ? intval($_POST['order_id']) : 0;
        $nonce = isset($_POST['nonce']) ? $_POST['nonce'] : '';

        if (!$order_id || !wp_verify_nonce($nonce, 'check_approval_status_' . $order_id)) {
            wp_send_json_error(array('message' => 'درخواست نامعتبر است'));
            return;
        }

        $order = wc_get_order($order_id);
        if (!$order) {
            wp_send_json_error(array('message' => 'سفارش یافت نشد'));
            return;
        }

        $requires_approval = get_post_meta($order_id, '_requires_admin_approval', true);
        if ($requires_approval !== 'yes') {
            wp_send_json_error(array('message' => 'این سفارش نیاز به تایید ندارد'));
            return;
        }

        $order_status = $order->get_status();
        $payment_url = $order->get_checkout_payment_url();

        wp_send_json_success(array(
            'status' => $order_status,
            'payment_url' => esc_url($payment_url),
            'status_name' => wc_get_order_status_name($order_status)
        ));
    }

    /**
     * رنگ‌بندی وضعیت‌ها
     */
    public function add_custom_status_colors() {
        ?>
        <style>
            .order-status.status-awaiting-approval {
                background: #ffc107;
                color: #000;
            }
            .order-status.status-approval-expired {
                background: #6c757d;
                color: #fff;
            }
            mark.order-status {
                background: none;
                font-weight: bold;
                padding: 4px 8px;
                border-radius: 3px;
            }
        </style>
        <?php
    }

    /**
     * استایل فرانت‌اند
     */
    public function add_frontend_styles() {
        if (!is_wc_endpoint_url('pending-payments') && !is_wc_endpoint_url('view-order')) {
            return;
        }
        ?>
        <style>
            .woocommerce-orders-table .order-status mark {
                padding: 5px 10px;
                border-radius: 3px;
                font-weight: bold;
            }
        </style>
        <?php
    }

    /**
     * بررسی انقضای سفارشات - اجرا توسط cron
     */
    public function check_order_expirations() {
        $current_timestamp = current_time('timestamp');

        // بررسی سفارشات در انتظار تایید
        $awaiting_orders = wc_get_orders(array(
            'status' => 'awaiting-approval',
            'meta_key' => '_requires_admin_approval',
            'meta_value' => 'yes',
            'limit' => -1,
        ));

        foreach ($awaiting_orders as $order) {
            $expiration = get_post_meta($order->get_id(), '_approval_expiration_timestamp', true);

            if ($expiration && $current_timestamp > $expiration) {
                $gateway = new WC_Admin_Approval_Gateway();

                if ($gateway->auto_reject_expired === 'yes') {
                    $order->update_status('cancelled', 'سفارش به دلیل انقضای زمان تایید لغو شد - ');
                } else {
                    $order->update_status('approval-expired', 'زمان تایید سفارش منقضی شد - ');
                }
            }
        }

        // بررسی سفارشات در انتظار پرداخت
        $pending_orders = wc_get_orders(array(
            'status' => 'pending',
            'meta_key' => '_requires_admin_approval',
            'meta_value' => 'yes',
            'limit' => -1,
        ));

        foreach ($pending_orders as $order) {
            $payment_expiration = get_post_meta($order->get_id(), '_payment_expiration_timestamp', true);

            if ($payment_expiration && $current_timestamp > $payment_expiration) {
                $order->update_status('cancelled', 'سفارش به دلیل انقضای زمان پرداخت لغو شد - ');
            }
        }
    }

    /**
     * پیامک - تنظیم سفارش global
     */
    public function set_sms_global_order($order_id, $old_status, $new_status, $order) {
        if ($new_status === 'pending') {
            $requires_approval = get_post_meta($order_id, '_requires_admin_approval', true);
            if ($requires_approval === 'yes') {
                $GLOBALS['wc_approval_current_order'] = $order;
                $GLOBALS['wc_approval_current_order_id'] = $order_id;
            }
        }
    }

    /**
     * پیامک - جایگزینی متغیرها
     */
    public function replace_sms_placeholders($text, $order = null) {
        $order_to_use = null;

        if ($order && is_a($order, 'WC_Order')) {
            $order_to_use = $order;
        } elseif ($order && is_numeric($order)) {
            $order_to_use = wc_get_order($order);
        } elseif (isset($GLOBALS['wc_approval_current_order'])) {
            $order_to_use = $GLOBALS['wc_approval_current_order'];
        } elseif (isset($GLOBALS['wc_approval_current_order_id'])) {
            $order_to_use = wc_get_order($GLOBALS['wc_approval_current_order_id']);
        }

        if (!$order_to_use) {
            return $text;
        }

        $order_id = $order_to_use->get_id();
        $requires_approval = get_post_meta($order_id, '_requires_admin_approval', true);

        if ($requires_approval === 'yes' && $order_to_use->get_status() === 'pending') {
            $payment_url = $order_to_use->get_checkout_payment_url();

            $placeholders = array(
                '{payment_link}',
                '{order_pay_url}',
                '{pay_link}',
                '{pay_url}',
                '[payment_link]',
                '[order_pay_url]',
            );

            foreach ($placeholders as $placeholder) {
                $text = str_replace($placeholder, $payment_url, $text);
            }
        }

        return $text;
    }
}
