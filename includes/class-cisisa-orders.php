<?php
if (!defined('ABSPATH')) exit;

/**
 * Labels from the order: "CISISA Envíos" box on the order screen (quote, create, label, cancel),
 * automatic creation when paid, and tracking in emails and "My account".
 */
class Cisisa_Orders {

    const META = '_cisisa_shipment';

    public static function init() {
        add_action('add_meta_boxes', [__CLASS__, 'add_box'], 30, 2);
        add_action('admin_enqueue_scripts', [__CLASS__, 'assets']);
        add_action('wp_ajax_cisisa_quote', [__CLASS__, 'ajax_quote']);
        add_action('wp_ajax_cisisa_create', [__CLASS__, 'ajax_create']);
        add_action('wp_ajax_cisisa_cancel', [__CLASS__, 'ajax_cancel']);
        add_action('wp_ajax_cisisa_label', [__CLASS__, 'ajax_label']);
        add_action('woocommerce_order_status_processing', [__CLASS__, 'maybe_auto_create'], 20, 1);
        add_action('cisisa_envios_auto_create', [__CLASS__, 'auto_create'], 10, 1);
        add_action('woocommerce_email_order_meta', [__CLASS__, 'email_tracking'], 20, 3);
        add_action('woocommerce_order_details_after_order_table', [__CLASS__, 'account_tracking'], 20, 1);
        add_filter('woocommerce_order_item_display_meta_key', [__CLASS__, 'meta_label'], 10, 1);
        add_filter('woocommerce_order_item_display_meta_value', [__CLASS__, 'meta_value'], 10, 2);
        add_filter('woocommerce_hidden_order_itemmeta', [__CLASS__, 'hidden_meta']);
    }

    // ── Data ─────────────────────────────────────────────────────────────────────────────────────

    public static function shipment(WC_Order $order): array {
        $s = $order->get_meta(self::META);
        return is_array($s) ? $s : [];
    }

    /** Carrier the shopper chose at checkout (when it was a CISISA rate). */
    public static function chosen(WC_Order $order): array {
        foreach ($order->get_shipping_methods() as $item) {
            if ($item->get_method_id() !== 'cisisa') continue;
            return ['carrier' => (string)$item->get_meta('cisisa_carrier'), 'service' => (string)$item->get_meta('cisisa_service'), 'label' => $item->get_name()];
        }
        return [];
    }

    private static function service_name(array $s): string {
        return trim(Cisisa_Api::carrier_name((string)($s['carrier'] ?? '')) . ' ' . ($s['service'] ?? ''));
    }

    /** Quote body with the order's full address. */
    private static function quote_body(WC_Order $order) {
        $country = strtoupper((string)($order->get_shipping_country() ?: $order->get_billing_country()) ?: 'MX');
        if (!Cisisa_Api::supported_country($country)) return new WP_Error('country', __('CISISA Envíos creates labels within Mexico or within the USA.', 'cisisa-envios'));
        $get = function ($f) use ($order) {
            $sv = $order->{'get_shipping_' . $f}();
            return $sv !== '' ? $sv : (method_exists($order, 'get_billing_' . $f) ? $order->{'get_billing_' . $f}() : '');
        };
        $name = trim($get('first_name') . ' ' . $get('last_name'));
        $phone = method_exists($order, 'get_shipping_phone') && $order->get_shipping_phone() ? $order->get_shipping_phone() : $order->get_billing_phone();
        $lines = [];
        $value = 0.0;
        foreach ($order->get_items() as $item) {
            $lines[] = ['product' => $item->get_product(), 'qty' => (int)$item->get_quantity()];
            $value += (float)$item->get_total() + (float)$item->get_total_tax();
        }
        $body = [
            'destination' => [
                'name'      => $name ?: 'Cliente',
                'company'   => $get('company'),
                'phone'     => (string)$phone,
                'email'     => $order->get_billing_email(),
                'street'    => $get('address_1'),
                'reference' => $get('address_2'),
                'city'      => $get('city'),
                'state'     => Cisisa_Api::state_for($country, $get('state')),
                'zip'       => Cisisa_Api::clean_zip($get('postcode'), $country) ?: preg_replace('/\D/', '', $get('postcode')),
                'country'   => $country,
            ],
            'packages'  => [Cisisa_Api::build_package($lines)],
            'content'   => Cisisa_Api::get('content') ?: 'Mercancía',
            'reference' => 'Pedido #' . $order->get_order_number(),
        ];
        $origin = Cisisa_Api::get('origin_address_id');
        if ($origin !== '') $body['origin'] = ['address_id' => $origin];
        if (Cisisa_Api::get('insure') === 'yes' && $value > 0 && $country === 'MX') { $body['insurance'] = true; $body['declared_value'] = round($value, 2); }
        return $body;
    }

    /** Quotes with the full address. @return array|WP_Error rates with rate_id */
    public static function quote(WC_Order $order) {
        $body = self::quote_body($order);
        if (is_wp_error($body)) return $body;
        $r = Cisisa_Api::request('POST', 'rates', $body, [], 40);
        if (!$r['ok']) return new WP_Error('quote', $r['error']);
        $rates = Cisisa_Api::filter_carriers((array)($r['data']['rates'] ?? []));
        if (!$rates) $rates = (array)($r['data']['rates'] ?? []); // if the filter leaves nothing, offer all
        usort($rates, function ($a, $b) { return $a['price'] <=> $b['price']; });
        return $rates;
    }

    /** Creates the label with the chosen option (rate_id). @return array|WP_Error */
    public static function create(WC_Order $order, string $rateId) {
        if (self::shipment($order)) return new WP_Error('exists', __('This order already has a label.', 'cisisa-envios'));
        $r = Cisisa_Api::request('POST', 'shipments', ['rate_id' => $rateId], [
            // Retries with the same option do not create (or charge) another label.
            'Idempotency-Key' => 'wc-' . substr(md5(home_url()), 0, 10) . '-' . $order->get_id() . '-' . substr($rateId, 0, 60),
        ], 90);
        if (!$r['ok']) return new WP_Error('create', $r['error']);
        $s = $r['data'];
        $s['created'] = time();
        $order->update_meta_data(self::META, $s);
        $order->update_meta_data('_cisisa_tracking_number', (string)($s['tracking_number'] ?? ''));
        $order->save();

        $tn = (string)($s['tracking_number'] ?? '');
        $carrier = self::service_name($s);
        $order->add_order_note(sprintf(
            /* translators: 1: tracking number, 2: carrier and service, 3: price */
            __('CISISA: label %1$s created with %2$s for $%3$s.', 'cisisa-envios'),
            $tn, $carrier, number_format((float)($s['price'] ?? 0), 2)
        ) . (!empty($s['test']) ? ' ' . __('(test key: not a real label)', 'cisisa-envios') : ''));
        if (Cisisa_Api::get('notify_customer') === 'yes' && $tn !== '' && empty($s['test'])) {
            /* translators: 1: carrier and service, 2: tracking number */
            $msg = sprintf(__('Your order is on its way with %1$s. Tracking number: %2$s.', 'cisisa-envios'), $carrier, $tn);
            /* translators: %s: tracking link */
            if (!empty($s['tracking_url'])) $msg .= ' ' . sprintf(__('Track it here: %s', 'cisisa-envios'), $s['tracking_url']);
            $order->add_order_note($msg, 1);
        }
        if (Cisisa_Api::get('complete_on_create') === 'yes' && !$order->has_status('completed')) {
            $order->update_status('completed', __('CISISA: label created.', 'cisisa-envios'));
        }
        return $s;
    }

    // ── Automatic when paid ──────────────────────────────────────────────────────────────────────

    public static function maybe_auto_create($orderId) {
        if (Cisisa_Api::get('auto_create') !== 'yes') return;
        $order = wc_get_order($orderId);
        if (!$order || self::shipment($order) || !self::chosen($order)) return;
        // In the background so the shopper does not wait on the payment page.
        if (function_exists('as_enqueue_async_action')) {
            as_enqueue_async_action('cisisa_envios_auto_create', [(int)$orderId], 'cisisa-envios');
        } else {
            self::auto_create((int)$orderId);
        }
    }

    public static function auto_create($orderId) {
        $order = wc_get_order($orderId);
        if (!$order || self::shipment($order)) return;
        $chosen = self::chosen($order);
        if (!$chosen) return;
        $fail = __('CISISA: the automatic label could not be created.', 'cisisa-envios');
        $rates = self::quote($order);
        if (is_wp_error($rates)) { $order->add_order_note($fail . ' ' . $rates->get_error_message()); return; }
        $want = Cisisa_Api::rate_key($chosen['carrier'], $chosen['service']);
        $pick = null;
        foreach ($rates as $r) if (Cisisa_Api::rate_key((string)$r['carrier'], (string)$r['service']) === $want) { $pick = $r; break; }
        if (!$pick) {
            /* translators: %s: carrier and service */
            $order->add_order_note(sprintf(__('CISISA: %s is no longer available for this address. Create the label from the order with another option.', 'cisisa-envios'), self::service_name($chosen)));
            return;
        }
        $res = self::create($order, (string)$pick['rate_id']);
        if (is_wp_error($res)) $order->add_order_note($fail . ' ' . $res->get_error_message());
    }

    // ── Order screen ─────────────────────────────────────────────────────────────────────────────

    public static function add_box($postType, $post = null) {
        $screen = function_exists('wc_get_page_screen_id') ? wc_get_page_screen_id('shop-order') : 'shop_order';
        add_meta_box('cisisa-envios', __('CISISA Envíos', 'cisisa-envios'), [__CLASS__, 'render_box'], $screen, 'side', 'high');
        if ($screen !== 'shop_order') add_meta_box('cisisa-envios', __('CISISA Envíos', 'cisisa-envios'), [__CLASS__, 'render_box'], 'shop_order', 'side', 'high');
    }

    public static function assets($hook) {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        $id = $screen ? $screen->id : '';
        $orderScreen = function_exists('wc_get_page_screen_id') ? wc_get_page_screen_id('shop-order') : 'shop_order';
        if ($id !== $orderScreen && $id !== 'shop_order') return;
        wp_enqueue_style('cisisa-envios-admin', CISISA_ENVIOS_URL . 'assets/admin.css', [], CISISA_ENVIOS_VERSION);
        wp_enqueue_script('cisisa-envios-admin', CISISA_ENVIOS_URL . 'assets/admin.js', ['jquery'], CISISA_ENVIOS_VERSION, true);
        wp_localize_script('cisisa-envios-admin', 'CisisaEnvios', [
            'ajax'  => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('cisisa_envios'),
            'i18n'  => [
                'quoting'      => __('Quoting…', 'cisisa-envios'),
                'quote'        => __('Get rates', 'cisisa-envios'),
                'requote'      => __('Get rates again', 'cisisa-envios'),
                'creating'     => __('Creating…', 'cisisa-envios'),
                'create'       => __('Create label', 'cisisa-envios'),
                'chosen'       => __('Chosen by the shopper', 'cisisa-envios'),
                'day'          => __('day', 'cisisa-envios'),
                'days'         => __('days', 'cisisa-envios'),
                'pick'         => __('Choose an option.', 'cisisa-envios'),
                'created'      => __('Label created:', 'cisisa-envios'),
                'noResponse'   => __('No response. Try again.', 'cisisa-envios'),
                'confirmCancel'=> __('Request the cancellation of this label? CISISA reviews it and, if it applies, refunds your balance.', 'cisisa-envios'),
            ],
        ]);
    }

    public static function render_box($postOrOrder) {
        $order = $postOrOrder instanceof WC_Order ? $postOrOrder : wc_get_order($postOrOrder->ID ?? 0);
        if (!$order) return;
        $s = self::shipment($order);
        $chosen = self::chosen($order);
        echo '<div class="cisisa-box" data-order="' . esc_attr($order->get_id()) . '">';
        if (Cisisa_Api::get('api_key') === '') {
            printf(
                '<p>%s</p></div>',
                sprintf(
                    /* translators: %s: link to the plugin settings */
                    esc_html__('Connect your account in %s.', 'cisisa-envios'),
                    '<a href="' . esc_url(admin_url('admin.php?page=cisisa-envios')) . '">' . esc_html__('WooCommerce › CISISA Envíos', 'cisisa-envios') . '</a>'
                )
            );
            return;
        }
        if ($s) {
            echo '<p class="cisisa-carrier">' . esc_html(self::service_name($s)) . '</p>';
            echo '<p class="cisisa-tn"><span>' . esc_html__('Tracking', 'cisisa-envios') . '</span> <code>' . esc_html((string)($s['tracking_number'] ?? '')) . '</code></p>';
            if (!empty($s['test'])) echo '<p class="cisisa-test">' . esc_html__('Test label: not real and not charged.', 'cisisa-envios') . '</p>';
            if (!empty($s['cancellation'])) echo '<p class="cisisa-test">' . esc_html__('Cancellation requested.', 'cisisa-envios') . '</p>';
            echo '<div class="cisisa-actions">';
            if (!empty($s['label_url']) && empty($s['test'])) {
                $url = wp_nonce_url(admin_url('admin-ajax.php?action=cisisa_label&order=' . $order->get_id()), 'cisisa_envios');
                echo '<a class="button button-primary" href="' . esc_url($url) . '" target="_blank" rel="noopener">' . esc_html__('Download label', 'cisisa-envios') . '</a>';
            }
            if (!empty($s['tracking_url'])) echo '<a class="button" href="' . esc_url($s['tracking_url']) . '" target="_blank" rel="noopener">' . esc_html__('Track', 'cisisa-envios') . '</a>';
            echo '</div>';
            if (empty($s['test']) && empty($s['cancellation'])) echo '<button type="button" class="button-link cisisa-cancel">' . esc_html__('Request cancellation', 'cisisa-envios') . '</button>';
            if (!empty($s['test'])) echo '<button type="button" class="button-link cisisa-cancel" data-test="1">' . esc_html__('Remove test label', 'cisisa-envios') . '</button>';
        } else {
            if ($chosen) {
                /* translators: %s: carrier and service */
                echo '<p>' . wp_kses(sprintf(__('The shopper chose %s.', 'cisisa-envios'), '<strong>' . esc_html(self::service_name($chosen)) . '</strong>'), ['strong' => []]) . '</p>';
            }
            echo '<button type="button" class="button cisisa-quote">' . esc_html__('Get rates', 'cisisa-envios') . '</button>';
            echo '<div class="cisisa-rates" hidden></div>';
            echo '<button type="button" class="button button-primary cisisa-create" hidden>' . esc_html__('Create label', 'cisisa-envios') . '</button>';
        }
        echo '<p class="cisisa-msg" role="status"></p>';
        if (Cisisa_Api::is_test_key()) echo '<p class="cisisa-test">' . esc_html__('Test key: no real labels are created.', 'cisisa-envios') . '</p>';
        echo '</div>';
    }

    private static function ajax_order(): WC_Order {
        check_ajax_referer('cisisa_envios', 'nonce');
        if (!current_user_can('edit_shop_orders') && !current_user_can('manage_woocommerce')) wp_send_json_error(['message' => __('You are not allowed to do this.', 'cisisa-envios')], 403);
        $order = wc_get_order(isset($_REQUEST['order']) ? absint($_REQUEST['order']) : 0);
        if (!$order) wp_send_json_error(['message' => __('Order not found.', 'cisisa-envios')], 404);
        return $order;
    }

    public static function ajax_quote() {
        $order = self::ajax_order();
        $rates = self::quote($order);
        if (is_wp_error($rates)) wp_send_json_error(['message' => $rates->get_error_message()]);
        $chosen = self::chosen($order);
        $want = $chosen ? Cisisa_Api::rate_key($chosen['carrier'], $chosen['service']) : '';
        $out = [];
        foreach ($rates as $r) {
            $out[] = [
                'rate_id' => (string)$r['rate_id'], 'carrier' => Cisisa_Api::carrier_name((string)$r['carrier']), 'service' => (string)$r['service'],
                'price' => number_format((float)$r['price'], 2), 'days' => (int)($r['days'] ?? 0),
                'chosen' => $want !== '' && Cisisa_Api::rate_key((string)$r['carrier'], (string)$r['service']) === $want,
            ];
        }
        wp_send_json_success(['rates' => $out]);
    }

    public static function ajax_create() {
        $order = self::ajax_order();
        $rateId = isset($_POST['rate_id']) ? sanitize_text_field(wp_unslash($_POST['rate_id'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- checked in ajax_order()
        if ($rateId === '') wp_send_json_error(['message' => __('Choose an option.', 'cisisa-envios')]);
        $res = self::create($order, $rateId);
        if (is_wp_error($res)) wp_send_json_error(['message' => $res->get_error_message()]);
        wp_send_json_success(['tracking_number' => $res['tracking_number'] ?? '']);
    }

    public static function ajax_cancel() {
        $order = self::ajax_order();
        $s = self::shipment($order);
        if (!$s) wp_send_json_error(['message' => __('This order has no label.', 'cisisa-envios')]);
        if (!empty($s['test'])) {
            $order->delete_meta_data(self::META);
            $order->delete_meta_data('_cisisa_tracking_number');
            $order->save();
            wp_send_json_success(['message' => __('Test label removed.', 'cisisa-envios')]);
        }
        $r = Cisisa_Api::request('POST', 'shipments/' . rawurlencode((string)$s['id']) . '/cancel', ['reason' => 'Cancelada desde WooCommerce (pedido #' . $order->get_order_number() . ')'], [], 40);
        if (!$r['ok']) wp_send_json_error(['message' => $r['error']]);
        $s['cancellation'] = 'requested';
        $order->update_meta_data(self::META, $s);
        $order->save();
        /* translators: %s: tracking number */
        $order->add_order_note(sprintf(__('CISISA: cancellation of label %s requested.', 'cisisa-envios'), $s['tracking_number'] ?? '') . ' ' . ($r['data']['message'] ?? ''));
        wp_send_json_success(['message' => (string)($r['data']['message'] ?? __('Cancellation requested.', 'cisisa-envios'))]);
    }

    public static function ajax_label() {
        check_admin_referer('cisisa_envios');
        if (!current_user_can('edit_shop_orders') && !current_user_can('manage_woocommerce')) wp_die(esc_html__('You are not allowed to do this.', 'cisisa-envios'));
        $order = wc_get_order(isset($_GET['order']) ? absint($_GET['order']) : 0);
        $s = $order ? self::shipment($order) : [];
        if (!$s || empty($s['id'])) wp_die(esc_html__('This order has no label.', 'cisisa-envios'));
        $r = Cisisa_Api::request('GET', 'shipments/' . rawurlencode((string)$s['id']) . '/label', null, ['Accept' => 'application/pdf'], 60);
        if (!$r['ok'] || $r['raw'] === '' || strpos($r['raw'], '%PDF') !== 0) {
            wp_die(esc_html($r['error'] ?: __('The label is not available yet. Try again in a few minutes.', 'cisisa-envios')));
        }
        nocache_headers();
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="guia-' . preg_replace('/[^A-Za-z0-9_-]/', '', (string)($s['tracking_number'] ?? 'cisisa')) . '.pdf"');
        echo $r['raw']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary PDF
        exit;
    }

    // ── Shopper: tracking in emails and My account ───────────────────────────────────────────────

    private static function tracking_html(WC_Order $order, bool $plain = false): string {
        $s = self::shipment($order);
        if (!$s || !empty($s['test']) || !empty($s['cancellation']) || empty($s['tracking_number'])) return '';
        $carrier = self::service_name($s);
        if ($plain) {
            return "\n" . __('Shipping:', 'cisisa-envios') . ' ' . $carrier . "\n" . __('Tracking number:', 'cisisa-envios') . ' ' . $s['tracking_number']
                . (!empty($s['tracking_url']) ? "\n" . __('Tracking:', 'cisisa-envios') . ' ' . $s['tracking_url'] : '') . "\n";
        }
        $h = '<h2>' . esc_html__('Shipping', 'cisisa-envios') . '</h2><p>' . esc_html($carrier) . '<br>' . esc_html__('Tracking number:', 'cisisa-envios') . ' <strong>' . esc_html($s['tracking_number']) . '</strong>';
        if (!empty($s['tracking_url'])) $h .= '<br><a href="' . esc_url($s['tracking_url']) . '">' . esc_html__('Track my package', 'cisisa-envios') . '</a>';
        return $h . '</p>';
    }

    public static function email_tracking($order, $sentToAdmin = false, $plain = false) {
        if (!$order instanceof WC_Order) return;
        $out = self::tracking_html($order, (bool)$plain);
        if ($plain) {
            echo wp_strip_all_tags($out); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain-text email body
        } else {
            echo wp_kses_post($out);
        }
    }

    public static function account_tracking($order) {
        if ($order instanceof WC_Order) echo wp_kses_post(self::tracking_html($order));
    }

    public static function meta_value($value, $meta = null) {
        return ($meta && isset($meta->key) && $meta->key === 'cisisa_carrier') ? Cisisa_Api::carrier_name((string)$value) : $value;
    }

    public static function hidden_meta($keys) {
        $keys[] = '_cisisa_cost';
        return $keys;
    }

    public static function meta_label($key) {
        $map = ['cisisa_carrier' => __('Carrier', 'cisisa-envios'), 'cisisa_service' => __('Service', 'cisisa-envios'), 'cisisa_days' => __('Estimated days', 'cisisa-envios')];
        return $map[$key] ?? $key;
    }
}
