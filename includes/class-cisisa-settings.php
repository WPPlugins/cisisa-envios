<?php
if (!defined('ABSPATH')) exit;

/** WooCommerce › CISISA Envíos screen: connection, origin, package, prices, labels, inventory and orders. */
class Cisisa_Settings {

    public static function init() {
        add_action('admin_menu', [__CLASS__, 'menu'], 60);
        add_action('admin_post_cisisa_envios_save', [__CLASS__, 'save']);
    }

    public static function menu() {
        add_submenu_page('woocommerce', __('CISISA Envíos', 'cisisa-envios'), __('CISISA Envíos', 'cisisa-envios'), 'manage_woocommerce', 'cisisa-envios', [__CLASS__, 'render']);
    }

    public static function save() {
        if (!current_user_can('manage_woocommerce')) wp_die(esc_html__('You are not allowed to do this.', 'cisisa-envios'));
        check_admin_referer('cisisa_envios_save');
        $old = Cisisa_Api::settings();
        $in = isset($_POST['cisisa']) && is_array($_POST['cisisa']) ? map_deep(wp_unslash($_POST['cisisa']), 'sanitize_text_field') : [];
        $num = function ($k, $min = 0) use ($in, $old) {
            $v = str_replace(',', '.', (string)($in[$k] ?? $old[$k]));
            return is_numeric($v) ? (string)max($min, (float)$v) : (string)$old[$k];
        };
        $signed = function ($k) use ($in) {
            $v = str_replace(',', '.', (string)($in[$k] ?? '0'));
            return (string)(is_numeric($v) ? (float)$v : 0);
        };
        $key = trim((string)($in['api_key'] ?? ''));
        $new = [
            // The key is never shown again: an empty field keeps the saved one.
            'api_key'           => $key !== '' ? $key : $old['api_key'],
            'origin_address_id' => (string)($in['origin_address_id'] ?? ''),
            'default_weight'    => $num('default_weight', 0.1),
            'default_length'    => $num('default_length', 1),
            'default_width'     => $num('default_width', 1),
            'default_height'    => $num('default_height', 1),
            'packaging_weight'  => $num('packaging_weight', 0),
            'content'           => (string)($in['content'] ?? '') ?: 'Mercancía',
            'insure'            => !empty($in['insure']) ? 'yes' : 'no',
            'markup_percent'    => $signed('markup_percent'),
            'markup_fixed'      => $signed('markup_fixed'),
            'round_up'          => !empty($in['round_up']) ? 'yes' : 'no',
            'max_options'       => (string)min(20, max(1, (int)($in['max_options'] ?? 4))),
            'free_shipping_min' => $num('free_shipping_min', 0),
            'carriers'          => implode(',', array_values(array_intersect(array_map('strval', (array)($in['carriers'] ?? [])), array_keys(Cisisa_Api::known_carriers())))),
            'auto_create'       => !empty($in['auto_create']) ? 'yes' : 'no',
            'complete_on_create'=> !empty($in['complete_on_create']) ? 'yes' : 'no',
            'notify_customer'   => !empty($in['notify_customer']) ? 'yes' : 'no',
        ];
        if (!empty($in['forget_key'])) $new['api_key'] = '';
        if ($key !== '' && !preg_match('/^cis_(live|test)_[a-f0-9]{40}$/i', $key)) {
            wp_safe_redirect(add_query_arg(['page' => 'cisisa-envios', 'cisisa_msg' => 'badkey'], admin_url('admin.php')));
            exit;
        }
        if ($new['api_key'] !== $old['api_key']) delete_transient('cisisa_addresses');
        update_option(Cisisa_Api::OPTION, $new, false);
        wp_safe_redirect(add_query_arg(['page' => 'cisisa-envios', 'cisisa_msg' => 'saved'], admin_url('admin.php')));
        exit;
    }

    public static function render() {
        if (!current_user_can('manage_woocommerce')) return;
        $s = Cisisa_Api::settings();
        $account = null; $addresses = []; $err = '';
        if ($s['api_key'] !== '') {
            $a = Cisisa_Api::request('GET', 'account', null, [], 15);
            if ($a['ok']) {
                $account = $a['data'];
                $addresses = get_transient('cisisa_addresses');
                if (!is_array($addresses)) {
                    $ad = Cisisa_Api::request('GET', 'addresses', null, [], 15);
                    $addresses = $ad['ok'] ? (array)($ad['data']['data'] ?? []) : [];
                    set_transient('cisisa_addresses', $addresses, 10 * MINUTE_IN_SECONDS);
                }
            } else {
                $err = $a['error'];
            }
        }
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only notices after a redirect
        $msg = isset($_GET['cisisa_msg']) ? sanitize_key(wp_unslash($_GET['cisisa_msg'])) : '';
        $cc = isset($_GET['cisisa_connect']) ? sanitize_key(wp_unslash($_GET['cisisa_connect'])) : '';
        $ccMsg = isset($_GET['cisisa_connect_msg']) ? sanitize_text_field(wp_unslash($_GET['cisisa_connect_msg'])) : '';
        // phpcs:enable
        $chk = function ($k) use ($s) { return checked($s[$k], 'yes', false); };
        $val = function ($k) use ($s) { return esc_attr($s[$k]); };
        $panel = CISISA_ENVIOS_SHIP;
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('CISISA Envíos', 'cisisa-envios'); ?></h1>
            <?php if ($msg === 'saved'): ?><div class="notice notice-success is-dismissible"><p><?php esc_html_e('Settings saved.', 'cisisa-envios'); ?></p></div><?php endif; ?>
            <?php if ($cc === 'ok'): ?>
                <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Your store is connected with CISISA.', 'cisisa-envios'); ?></p></div>
            <?php elseif ($cc !== ''): ?>
                <div class="notice notice-error is-dismissible"><p><?php echo esc_html($ccMsg ?: __('The store could not be connected. Try again.', 'cisisa-envios')); ?></p></div>
            <?php endif; ?>
            <?php if ($msg === 'badkey'): ?><div class="notice notice-error"><p><?php esc_html_e('That key does not have the right format. Copy the whole key from CISISA › Integraciones › API y MCP (it starts with cis_live_ or cis_test_).', 'cisisa-envios'); ?></p></div><?php endif; ?>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="cisisa_envios_save">
                <?php wp_nonce_field('cisisa_envios_save'); ?>

                <h2><?php esc_html_e('Connection', 'cisisa-envios'); ?></h2>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="cisisa_key"><?php esc_html_e('API key', 'cisisa-envios'); ?></label></th>
                        <td>
                            <input type="password" id="cisisa_key" name="cisisa[api_key]" class="regular-text" autocomplete="off"
                                   placeholder="<?php echo $s['api_key'] ? esc_attr(substr($s['api_key'], 0, 12) . '… ' . __('(saved)', 'cisisa-envios')) : 'cis_live_…'; ?>">
                            <p class="description">
                                <?php
                                printf(
                                    /* translators: %s: link to the API keys page in CISISA */
                                    esc_html__('Create it in %s. With a cis_test_ key you can try everything without real labels or charges.', 'cisisa-envios'),
                                    '<a href="' . esc_url($panel . '/api_keys.php') . '" target="_blank" rel="noopener">CISISA › Integraciones › API y MCP</a>'
                                );
                                ?>
                            </p>
                            <?php if ($account): ?>
                                <p style="color:#0a7d33"><strong><?php esc_html_e('Connected:', 'cisisa-envios'); ?></strong>
                                    <?php echo esc_html($account['name'] ?? ''); ?>
                                    · <?php
                                    /* translators: %s: account balance */
                                    echo esc_html(sprintf(__('balance $%s', 'cisisa-envios'), number_format((float)($account['balance'] ?? 0), 2)));
                                    ?>
                                    · <?php echo Cisisa_Api::is_test_key() ? '<strong>' . esc_html__('test mode', 'cisisa-envios') . '</strong>' : esc_html__('live mode', 'cisisa-envios'); ?></p>
                            <?php elseif ($err): ?>
                                <p style="color:#b32d2e"><strong><?php esc_html_e('Could not connect:', 'cisisa-envios'); ?></strong> <?php echo esc_html($err); ?></p>
                            <?php endif; ?>
                            <?php if ($s['api_key']): ?><label><input type="checkbox" name="cisisa[forget_key]" value="1"> <?php esc_html_e('Remove the saved key', 'cisisa-envios'); ?></label><?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="cisisa_origin"><?php esc_html_e('Origin address', 'cisisa-envios'); ?></label></th>
                        <td>
                            <select id="cisisa_origin" name="cisisa[origin_address_id]">
                                <option value=""><?php esc_html_e('My account default', 'cisisa-envios'); ?></option>
                                <?php foreach ($addresses as $ad): ?>
                                    <option value="<?php echo esc_attr($ad['id'] ?? ''); ?>" <?php selected($s['origin_address_id'], $ad['id'] ?? ''); ?>>
                                        <?php echo esc_html(trim((string)($ad['name'] ?? '')) . ' — ' . ($ad['street'] ?? '') . ', ' . (($ad['country'] ?? 'MX') === 'US' ? 'ZIP ' . ($ad['zip'] ?? '') . ', USA' : 'CP ' . ($ad['zip'] ?? ''))); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <p class="description"><?php esc_html_e('Where your parcels ship from. Addresses are managed in your CISISA account.', 'cisisa-envios'); ?></p>
                        </td>
                    </tr>
                </table>

                <h2><?php esc_html_e('Package', 'cisisa-envios'); ?></h2>
                <p><?php esc_html_e('The weight and dimensions of each product are used. Products without them use this box.', 'cisisa-envios'); ?></p>
                <table class="form-table" role="presentation">
                    <tr><th scope="row"><?php esc_html_e('Default box (cm)', 'cisisa-envios'); ?></th><td>
                        <input type="text" name="cisisa[default_length]" value="<?php echo $val('default_length'); // phpcs:ignore -- escaped ?>" size="5" aria-label="<?php esc_attr_e('Length', 'cisisa-envios'); ?>"> ×
                        <input type="text" name="cisisa[default_width]" value="<?php echo $val('default_width'); // phpcs:ignore ?>" size="5" aria-label="<?php esc_attr_e('Width', 'cisisa-envios'); ?>"> ×
                        <input type="text" name="cisisa[default_height]" value="<?php echo $val('default_height'); // phpcs:ignore ?>" size="5" aria-label="<?php esc_attr_e('Height', 'cisisa-envios'); ?>">
                        <p class="description"><?php esc_html_e('Length × width × height.', 'cisisa-envios'); ?></p></td></tr>
                    <tr><th scope="row"><label for="cisisa_dw"><?php esc_html_e('Default weight (kg)', 'cisisa-envios'); ?></label></th><td><input type="text" id="cisisa_dw" name="cisisa[default_weight]" value="<?php echo $val('default_weight'); // phpcs:ignore ?>" size="5"> <span class="description"><?php esc_html_e('Per product without weight.', 'cisisa-envios'); ?></span></td></tr>
                    <tr><th scope="row"><label for="cisisa_pw"><?php esc_html_e('Packaging weight (kg)', 'cisisa-envios'); ?></label></th><td><input type="text" id="cisisa_pw" name="cisisa[packaging_weight]" value="<?php echo $val('packaging_weight'); // phpcs:ignore ?>" size="5"> <span class="description"><?php esc_html_e('Added to every shipment.', 'cisisa-envios'); ?></span></td></tr>
                    <tr><th scope="row"><label for="cisisa_ct"><?php esc_html_e('Contents', 'cisisa-envios'); ?></label></th><td><input type="text" id="cisisa_ct" name="cisisa[content]" value="<?php echo $val('content'); // phpcs:ignore ?>" class="regular-text" maxlength="60"> <span class="description"><?php esc_html_e('For example: Clothing, Cosmetics.', 'cisisa-envios'); ?></span></td></tr>
                    <tr><th scope="row"><?php esc_html_e('Insurance', 'cisisa-envios'); ?></th><td><label><input type="checkbox" name="cisisa[insure]" value="1" <?php echo $chk('insure'); // phpcs:ignore ?>> <?php esc_html_e('Insure every shipment for the order value', 'cisisa-envios'); ?></label></td></tr>
                </table>

                <h2><?php esc_html_e('Prices at checkout', 'cisisa-envios'); ?></h2>
                <table class="form-table" role="presentation">
                    <tr><th scope="row"><?php esc_html_e('Cost adjustment', 'cisisa-envios'); ?></th><td>
                        + <input type="text" name="cisisa[markup_percent]" value="<?php echo $val('markup_percent'); // phpcs:ignore ?>" size="5" aria-label="<?php esc_attr_e('Percentage', 'cisisa-envios'); ?>"> %
                        + $<input type="text" name="cisisa[markup_fixed]" value="<?php echo $val('markup_fixed'); // phpcs:ignore ?>" size="6" aria-label="<?php esc_attr_e('Fixed amount', 'cisisa-envios'); ?>">
                        <p class="description"><?php esc_html_e('On top of what CISISA charges you. Use negative numbers to absorb part of the shipping.', 'cisisa-envios'); ?></p></td></tr>
                    <tr><th scope="row"><?php esc_html_e('Rounding', 'cisisa-envios'); ?></th><td><label><input type="checkbox" name="cisisa[round_up]" value="1" <?php echo $chk('round_up'); // phpcs:ignore ?>> <?php esc_html_e('Round up to the next whole unit ($189.30 → $190)', 'cisisa-envios'); ?></label></td></tr>
                    <tr><th scope="row"><label for="cisisa_mo"><?php esc_html_e('Options to show', 'cisisa-envios'); ?></label></th><td><input type="number" id="cisisa_mo" name="cisisa[max_options]" value="<?php echo $val('max_options'); // phpcs:ignore ?>" min="1" max="20" style="width:70px"> <span class="description"><?php esc_html_e('Cheapest first.', 'cisisa-envios'); ?></span></td></tr>
                    <tr><th scope="row"><label for="cisisa_cr"><?php esc_html_e('Carriers', 'cisisa-envios'); ?></label></th><td><fieldset id="cisisa_cr">
                        <?php $on = array_filter(array_map('trim', explode(',', strtolower(Cisisa_Api::get('carriers'))))); ?>
                        <?php foreach (Cisisa_Api::known_carriers() as $ck => $cn): ?>
                            <label style="display:inline-block;min-width:130px;margin:0 8px 6px 0"><input type="checkbox" name="cisisa[carriers][]" value="<?php echo esc_attr($ck); ?>" <?php checked(in_array($ck, $on, true)); ?>> <?php echo esc_html($cn); ?></label>
                        <?php endforeach; ?>
                        </fieldset>
                        <p class="description"><?php esc_html_e('Mark the carriers your shoppers can choose. With none marked, all carriers with coverage are shown.', 'cisisa-envios'); ?></p></td></tr>
                    <tr><th scope="row"><label for="cisisa_fs"><?php esc_html_e('Free shipping from', 'cisisa-envios'); ?></label></th><td>$<input type="text" id="cisisa_fs" name="cisisa[free_shipping_min]" value="<?php echo $val('free_shipping_min'); // phpcs:ignore ?>" size="8">
                        <p class="description"><?php esc_html_e('From this order amount, the cheapest option is free (you pay the label). 0 turns it off.', 'cisisa-envios'); ?></p></td></tr>
                </table>

                <h2><?php esc_html_e('Labels', 'cisisa-envios'); ?></h2>
                <table class="form-table" role="presentation">
                    <tr><th scope="row"><?php esc_html_e('Create automatically', 'cisisa-envios'); ?></th><td><label><input type="checkbox" name="cisisa[auto_create]" value="1" <?php echo $chk('auto_create'); // phpcs:ignore ?>> <?php esc_html_e('Create the label when the order becomes "Processing" (paid)', 'cisisa-envios'); ?></label>
                        <p class="description"><?php esc_html_e('Uses the carrier the shopper chose and is charged to your CISISA balance. When off, create it from each order.', 'cisisa-envios'); ?></p></td></tr>
                    <tr><th scope="row"><?php esc_html_e('When the label is created', 'cisisa-envios'); ?></th><td>
                        <label><input type="checkbox" name="cisisa[notify_customer]" value="1" <?php echo $chk('notify_customer'); // phpcs:ignore ?>> <?php esc_html_e('Send the shopper a note with the tracking number and link', 'cisisa-envios'); ?></label><br>
                        <label><input type="checkbox" name="cisisa[complete_on_create]" value="1" <?php echo $chk('complete_on_create'); // phpcs:ignore ?>> <?php esc_html_e('Mark the order as "Completed"', 'cisisa-envios'); ?></label></td></tr>
                </table>

                <?php submit_button(__('Save settings', 'cisisa-envios')); ?>
            </form>

            <h2><?php esc_html_e('Inventory and orders', 'cisisa-envios'); ?></h2>
            <?php if ($account):
                $link = Cisisa_Api::store_link();
                $connectUrl = add_query_arg([
                    'action' => 'start',
                    'store'  => rawurlencode(home_url()),
                    'back'   => rawurlencode(admin_url('admin.php?page=cisisa-envios')),
                ], $panel . '/woo_connect.php');
            ?>
                <?php if ($link && !empty($link['active'])): ?>
                    <p style="color:#0a7d33"><strong><?php esc_html_e('Store connected with CISISA.', 'cisisa-envios'); ?></strong> <?php esc_html_e('Your orders arrive in CISISA › Pedidos de tienda.', 'cisisa-envios'); ?></p>
                    <p><?php echo !empty($link['inventory_sync'])
                            ? esc_html__('Inventory: synced (CISISA is the main inventory; products are matched by SKU).', 'cisisa-envios')
                            : esc_html__('Inventory: not synced.', 'cisisa-envios'); ?>
                        <a href="<?php echo esc_url($panel . '/integraciones.php'); ?>" target="_blank" rel="noopener"><?php echo !empty($link['inventory_sync']) ? esc_html__('Manage', 'cisisa-envios') : esc_html__('Turn it on in CISISA', 'cisisa-envios'); ?></a></p>
                    <?php if (!empty($link['auto_label']) && $s['auto_create'] === 'yes'): ?>
                        <div class="notice notice-warning inline"><p><?php esc_html_e('Automatic labels are on here and also in CISISA › Integraciones. Turn one of them off so each order does not get two labels.', 'cisisa-envios'); ?></p></div>
                    <?php endif; ?>
                <?php else: ?>
                    <p><?php esc_html_e('Connect the store to bring your orders into CISISA and sync inventory by SKU (what you sell here is deducted in CISISA, and what you adjust in CISISA is updated here).', 'cisisa-envios'); ?></p>
                    <p><a class="button button-primary" href="<?php echo esc_url($connectUrl); ?>"><?php esc_html_e('Connect inventory and orders', 'cisisa-envios'); ?></a></p>
                    <p class="description"><?php esc_html_e('You will sign in to CISISA and then WooCommerce asks you to approve the connection. You come back to this screen when done. Your store must use https.', 'cisisa-envios'); ?></p>
                <?php endif; ?>
            <?php else: ?>
                <p class="description"><?php esc_html_e('Save your API key to connect inventory and orders.', 'cisisa-envios'); ?></p>
            <?php endif; ?>

            <h2><?php esc_html_e('Next step', 'cisisa-envios'); ?></h2>
            <p>
                <?php
                printf(
                    /* translators: %s: link to WooCommerce shipping settings */
                    esc_html__('Add the CISISA Envíos method to your Mexico shipping zone in %s. Shoppers will see carriers with their price when they enter their postcode.', 'cisisa-envios'),
                    '<a href="' . esc_url(admin_url('admin.php?page=wc-settings&tab=shipping')) . '">' . esc_html__('WooCommerce › Settings › Shipping', 'cisisa-envios') . '</a>'
                );
                ?>
            </p>
        </div>
        <?php
    }
}
