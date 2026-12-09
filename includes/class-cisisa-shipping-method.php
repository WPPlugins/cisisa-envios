<?php
if (!defined('ABSPATH')) exit;

/**
 * "CISISA" shipping method: live quotes with the CISISA account, shown in the cart and the checkout.
 * Added to a shipping zone (WooCommerce › Settings › Shipping). Only quotes shipments within Mexico.
 */
class Cisisa_Shipping_Method extends WC_Shipping_Method {

    public function __construct($instance_id = 0) {
        $this->id                 = 'cisisa';
        $this->instance_id        = absint($instance_id);
        $this->method_title       = __('CISISA Envíos', 'cisisa-envios');
        $this->method_description = __('Live carrier rates with your CISISA account. Prices and carriers are set in WooCommerce › CISISA Envíos.', 'cisisa-envios');
        $this->supports           = ['shipping-zones', 'instance-settings', 'instance-settings-modal'];
        $this->init();
    }

    public function init() {
        $this->instance_form_fields = [
            'title' => [
                'title'       => __('Name at checkout', 'cisisa-envios'),
                'type'        => 'text',
                'default'     => __('Shipping', 'cisisa-envios'),
                'description' => __('Shown before the carrier, for example "Shipping: Estafeta Terrestre".', 'cisisa-envios'),
            ],
        ];
        $this->title = $this->get_option('title', __('Shipping', 'cisisa-envios'));
        add_action('woocommerce_update_options_shipping_' . $this->id, [$this, 'process_admin_options']);
    }

    public function calculate_shipping($package = []) {
        $dest = $package['destination'] ?? [];
        $country = strtoupper((string)($dest['country'] ?? 'MX'));
        if (!Cisisa_Api::supported_country($country)) return;
        $zip = Cisisa_Api::clean_zip((string)($dest['postcode'] ?? ''), $country);
        if ($zip === '') return;
        if (Cisisa_Api::get('api_key') === '') return;

        $lines = [];
        $subtotal = 0.0;
        foreach ((array)($package['contents'] ?? []) as $item) {
            $lines[] = ['product' => $item['data'] ?? null, 'qty' => (int)($item['quantity'] ?? 1)];
            $subtotal += (float)($item['line_total'] ?? 0) + (float)($item['line_tax'] ?? 0);
        }
        if (!$lines) return;
        $pkg = Cisisa_Api::build_package($lines);

        $rates = $this->quote($zip, $pkg, $subtotal, $dest, $country);
        if (!$rates) return;

        $rates = Cisisa_Api::filter_carriers($rates);
        usort($rates, function ($a, $b) { return $a['price'] <=> $b['price']; });
        $rates = array_slice($rates, 0, max(1, (int)Cisisa_Api::get('max_options')));

        $freeMin = (float)Cisisa_Api::get('free_shipping_min');
        $free = $freeMin > 0 && $subtotal >= $freeMin;
        foreach ($rates as $i => $r) {
            $days = (int)($r['days'] ?? 0);
            $label = trim($this->title . ': ' . Cisisa_Api::carrier_name($r['carrier']) . ' ' . $r['service']);
            /* translators: %d: estimated delivery days */
            if ($days > 0) $label .= ' (' . sprintf(_n('%d day', '%d days', $days, 'cisisa-envios'), $days) . ')';
            $isFree = $free && $i === 0;
            if ($isFree) $label .= ' · ' . __('free', 'cisisa-envios');
            $this->add_rate([
                'id'        => $this->get_rate_id(Cisisa_Api::rate_key($r['carrier'], $r['service'])),
                'label'     => $label,
                'cost'      => $isFree ? 0 : Cisisa_Api::shopper_price((float)$r['price']),
                'taxes'     => false,
                'package'   => $package,
                'meta_data' => [
                    'cisisa_carrier' => (string)$r['carrier'],
                    'cisisa_service' => (string)$r['service'],
                    'cisisa_days'    => $days,
                    '_cisisa_cost'   => (float)($r['cost_mxn'] ?? $r['price']),
                ],
            ]);
        }
    }

    /** Estimate (postcode only), cached for 6 hours so it is not repeated on every reload. */
    private function quote(string $zip, array $pkg, float $value, array $dest, string $country): array {
        $insure = Cisisa_Api::get('insure') === 'yes' && $value > 0;
        $body = [
            'estimate'    => true,
            'destination' => array_filter([
                'zip'   => $zip,
                'city'  => (string)($dest['city'] ?? ''),
                'state' => Cisisa_Api::state_for($country, (string)($dest['state'] ?? '')),
                'country' => $country,
            ]),
            'packages'    => [$pkg],
            'content'     => Cisisa_Api::get('content') ?: 'Mercancía',
        ];
        $origin = Cisisa_Api::get('origin_address_id');
        if ($origin !== '') $body['origin'] = ['address_id' => $origin];
        if ($insure && $country === 'MX') { $body['insurance'] = true; $body['declared_value'] = round($value, 2); }
        if (Cisisa_Api::store_currency() !== '') $body['currency'] = Cisisa_Api::store_currency();

        $ck = 'cisisa_q_' . md5(wp_json_encode([$body, Cisisa_Api::get('api_key')]));
        $cached = get_transient($ck);
        if (is_array($cached)) return $cached;

        $r = Cisisa_Api::request('POST', 'rates', $body, [], 25);
        if (!$r['ok']) {
            if (function_exists('wc_get_logger')) wc_get_logger()->warning('Quote: ' . $r['error'], ['source' => 'cisisa-envios']);
            set_transient($ck, [], 5 * MINUTE_IN_SECONDS); // no options: do not retry on every reload
            return [];
        }
        $rates = [];
        foreach ((array)($r['data']['rates'] ?? []) as $x) {
            if (!isset($x['price'], $x['carrier'])) continue;
            $price = Cisisa_Api::rate_price($x);
            if ($price === null) continue; // no exchange rate for the store currency: better no option than a wrong price
            $rates[] = ['carrier' => (string)$x['carrier'], 'service' => (string)($x['service'] ?? ''), 'price' => $price, 'cost_mxn' => (float)$x['price'], 'days' => (int)($x['days'] ?? 0)];
        }
        set_transient($ck, $rates, 6 * HOUR_IN_SECONDS);
        return $rates;
    }
}
