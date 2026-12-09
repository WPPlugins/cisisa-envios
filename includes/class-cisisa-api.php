<?php
if (!defined('ABSPATH')) exit;

/** CISISA shipping API (v1) client and shared helpers. */
class Cisisa_Api {

    const OPTION = 'cisisa_envios_settings';

    /** Settings with their defaults. */
    public static function settings(): array {
        $s = get_option(self::OPTION, []);
        return wp_parse_args(is_array($s) ? $s : [], [
            'api_key'           => '',
            'origin_address_id' => '',
            'default_weight'    => '1',
            'default_length'    => '30',
            'default_width'     => '20',
            'default_height'    => '15',
            'packaging_weight'  => '0.2',
            'content'           => 'Mercancía',
            'insure'            => 'no',
            'markup_percent'    => '0',
            'markup_fixed'      => '0',
            'round_up'          => 'yes',
            'max_options'       => '4',
            'free_shipping_min' => '0',
            'carriers'          => '',
            'auto_create'       => 'no',
            'complete_on_create'=> 'no',
            'notify_customer'   => 'yes',
        ]);
    }

    public static function get(string $key): string {
        $s = self::settings();
        return (string)($s[$key] ?? '');
    }

    public static function is_test_key(): bool {
        return strpos(self::get('api_key'), 'cis_test_') === 0;
    }

    /**
     * API call. Returns ['ok'=>bool, 'status'=>int, 'data'=>array, 'error'=>string, 'raw'=>string].
     * Error messages come from the CISISA API (in Spanish, the service language).
     */
    public static function request(string $method, string $path, ?array $body = null, array $headers = [], int $timeout = 30): array {
        $key = self::get('api_key');
        if ($key === '') {
            return ['ok' => false, 'status' => 0, 'data' => [], 'error' => __('Add your API key in WooCommerce › CISISA Envíos.', 'cisisa-envios'), 'raw' => ''];
        }
        $args = [
            'method'  => $method,
            'timeout' => $timeout,
            'headers' => array_merge([
                'Authorization' => 'Bearer ' . $key,
                'Accept'        => 'application/json',
                'User-Agent'    => 'CISISA-Envios-WooCommerce/' . CISISA_ENVIOS_VERSION,
            ], $headers),
        ];
        if ($body !== null) {
            $args['headers']['Content-Type'] = 'application/json';
            $args['body'] = wp_json_encode($body);
        }
        $res = wp_remote_request(CISISA_ENVIOS_API . ltrim($path, '/'), $args);
        if (is_wp_error($res)) {
            /* translators: %s: connection error message */
            return ['ok' => false, 'status' => 0, 'data' => [], 'error' => sprintf(__('Could not reach CISISA: %s', 'cisisa-envios'), $res->get_error_message()), 'raw' => ''];
        }
        $status = (int)wp_remote_retrieve_response_code($res);
        $raw = (string)wp_remote_retrieve_body($res);
        $ctype = (string)wp_remote_retrieve_header($res, 'content-type');
        if (stripos($ctype, 'application/pdf') !== false) {
            return ['ok' => $status === 200, 'status' => $status, 'data' => [], 'error' => '', 'raw' => $raw];
        }
        $data = json_decode($raw, true);
        $data = is_array($data) ? $data : [];
        $ok = $status >= 200 && $status < 300;
        /* translators: %d: HTTP status code */
        $err = $ok ? '' : (string)($data['error']['message'] ?? sprintf(__('CISISA returned error %d.', 'cisisa-envios'), $status));
        return ['ok' => $ok, 'status' => $status, 'data' => $data, 'error' => $err, 'raw' => $raw];
    }

    /**
     * Package from products: weights added up (+ packaging); length and width = the largest, height = stacked.
     * Products without dimensions use the default box from the settings.
     *
     * @param array $lines list of ['product' => WC_Product, 'qty' => int]
     */
    public static function build_package(array $lines): array {
        $s = self::settings();
        $defW = max(0.1, (float)$s['default_weight']);
        $box = [max(1, (float)$s['default_length']), max(1, (float)$s['default_width']), max(1, (float)$s['default_height'])];
        $weight = 0.0; $l = 0.0; $w = 0.0; $h = 0.0; $missingDims = false;
        foreach ($lines as $line) {
            $p = $line['product'] ?? null;
            $qty = max(1, (int)($line['qty'] ?? 1));
            if (!$p || !is_a($p, 'WC_Product') || $p->is_virtual()) continue;
            $pw = (float)$p->get_weight();
            $weight += ($pw > 0 ? wc_get_weight($pw, 'kg') : $defW) * $qty;
            $pl = (float)$p->get_length(); $pwd = (float)$p->get_width(); $ph = (float)$p->get_height();
            if ($pl > 0 && $pwd > 0 && $ph > 0) {
                $dims = [wc_get_dimension($pl, 'cm'), wc_get_dimension($pwd, 'cm'), wc_get_dimension($ph, 'cm')];
                rsort($dims);
                $l = max($l, $dims[0]); $w = max($w, $dims[1]); $h += $dims[2] * $qty;
            } else {
                $missingDims = true;
            }
        }
        if ($missingDims || $l <= 0) {
            $l = max($l, $box[0]); $w = max($w, $box[1]); $h = max($h, $box[2]);
        }
        $weight += max(0, (float)$s['packaging_weight']);
        return [
            'weight_kg' => round(max(0.1, $weight), 2),
            'length_cm' => round(min(400, max(1, $l)), 1),
            'width_cm'  => round(min(400, max(1, $w)), 1),
            'height_cm' => round(min(400, max(1, $h)), 1),
        ];
    }

    /** Price shown to the shopper: CISISA cost + the store's adjustment. */
    public static function shopper_price(float $cost): float {
        $s = self::settings();
        $p = $cost * (1 + (float)$s['markup_percent'] / 100) + (float)$s['markup_fixed'];
        if ($s['round_up'] === 'yes') $p = ceil($p);
        return max(0, round($p, 2));
    }

    /** Carriers that can be turned on or off in the settings (key = text searched in the carrier name). */
    public static function known_carriers(): array {
        return [
            'dhl' => 'DHL', 'estafeta' => 'Estafeta', 'fedex' => 'FedEx', 'paquetexpress' => 'Paquetexpress', 'ups' => 'UPS',
            'redpack' => 'Redpack', 'j&t' => 'J&T', '99' => '99 Minutos', 'ampm' => 'AMPM', 'usps' => 'USPS',
        ];
    }

    /** Countries the plugin ships within (same country as the origin address). */
    public static function supported_country(string $country): bool {
        return in_array(strtoupper($country), ['MX', 'US'], true);
    }

    /** Postcode as CISISA expects it: 5 digits (US ZIP+4 is cut to 5). Empty if it is not valid. */
    public static function clean_zip(string $zip, string $country): string {
        $z = preg_replace('/\D/', '', $zip);
        if (strtoupper($country) === 'US' && strlen($z) === 9) $z = substr($z, 0, 5);
        return strlen($z) === 5 ? $z : '';
    }

    /** State as CISISA expects it: the name in Mexico (CMX → Ciudad de México), the 2-letter code in the USA. */
    public static function state_for(string $country, string $code): string {
        return strtoupper($country) === 'US' ? strtoupper($code) : self::state_name('MX', $code);
    }

    /** Store currency when it is not pesos (the API then returns store_price in that currency). */
    public static function store_currency(): string {
        $c = function_exists('get_woocommerce_currency') ? strtoupper((string)get_woocommerce_currency()) : 'MXN';
        return $c === 'MXN' ? '' : $c;
    }

    /** Price of a rate in the store currency, or null when it cannot be converted. */
    public static function rate_price(array $r): ?float {
        $cur = self::store_currency();
        if ($cur === '') return isset($r['price']) ? (float)$r['price'] : null;
        if (isset($r['store_price']) && strtoupper((string)($r['store_currency'] ?? '')) === $cur) return (float)$r['store_price'];
        return null;
    }

    /** Keeps only the carriers chosen in the settings (empty = all). */
    public static function filter_carriers(array $rates): array {
        $want = array_filter(array_map('trim', explode(',', strtolower(self::get('carriers')))));
        if (!$want) return $rates;
        return array_values(array_filter($rates, function ($r) use ($want) {
            $c = strtolower((string)($r['carrier'] ?? ''));
            foreach ($want as $x) if ($x !== '' && strpos($c, $x) !== false) return true;
            return false;
        }));
    }

    /** Readable carrier name ("dhl" → "DHL", "paquetexpress" → "Paquetexpress"). */
    public static function carrier_name(string $c): string {
        $map = ['dhl' => 'DHL', 'fedex' => 'FedEx', 'ups' => 'UPS', 'jt' => 'J&T', 'j&t' => 'J&T', '99minutos' => '99 Minutos', 'redpack' => 'Redpack', 'ampm' => 'AMPM'];
        $k = strtolower(trim($c));
        if (isset($map[$k])) return $map[$k];
        $c = trim(str_replace('_', ' ', $c));
        return $c === strtolower($c) ? ucwords($c) : $c;
    }

    /** Key to match the option the shopper chose with the final quote. */
    public static function rate_key(string $carrier, string $service): string {
        return sanitize_title($carrier . '-' . $service);
    }

    /** This store's connection in CISISA (inventory and orders), or null when not connected. */
    public static function store_link(): ?array {
        $r = self::request('GET', 'stores', null, [], 15);
        if (!$r['ok']) return null;
        $host = strtolower((string)wp_parse_url(home_url(), PHP_URL_HOST));
        foreach ((array)($r['data']['data'] ?? []) as $s) {
            if (($s['platform'] ?? '') !== 'woocommerce') continue;
            if (strtolower((string)wp_parse_url((string)($s['store_url'] ?? ''), PHP_URL_HOST)) === $host) return $s;
        }
        return null;
    }

    /** Mexican state name from the WooCommerce code (CMX → Ciudad de México). */
    public static function state_name(string $country, string $code): string {
        if ($code === '') return '';
        $states = WC()->countries ? WC()->countries->get_states($country) : [];
        return is_array($states) && isset($states[$code]) ? html_entity_decode((string)$states[$code], ENT_QUOTES, 'UTF-8') : $code;
    }
}
