<?php
/**
 * Dynamic Product Pricing - Shipping & Category Settings
 * 
 * Supports unlimited categories, each with its own shipping mode:
 * - "tiered": quantity-based shipping tiers (up to 6 tiers + max)
 * - "flat": fixed shipping cost with configurable start qty and step
 * 
 * All stored in wp_options as serialized arrays.
 */

if (!defined('ABSPATH')) exit;

// ============================================================
// HELPERS
// ============================================================

/**
 * Get global settings (Pfand)
 */
function dpp_get_global_settings() {
    $defaults = [
        'pfand_per_unit' => 6.00,
    ];
    $saved = get_option('dpp_global_settings', []);
    return wp_parse_args($saved, $defaults);
}

/**
 * Get all category configs as array
 * Each entry: [
 *   'category_slug' => 'slug',
 *   'shipping_mode' => 'tiered' | 'flat',
 *   'start_qty'     => 1,
 *   'qty_step'      => 1,
 *   'shipping_tiers' => [1 => 9.95, 2 => 14.95, ...],  // for tiered
 *   'shipping_max'   => 29.95,                           // for tiered (7+)
 *   'flat_shipping'  => 29.95,                           // for flat
 * ]
 */
function dpp_get_category_configs() {
    $configs = get_option('dpp_category_configs', []);
    if (!is_array($configs)) return [];
    return $configs;
}

/**
 * Get config for a specific product by checking its categories
 * Returns the config array or null if no DPP category matches
 */
function dpp_get_product_config($product_id) {
    $configs = dpp_get_category_configs();
    $product_cats = wp_get_post_terms($product_id, 'product_cat', ['fields' => 'slugs']);

    foreach ($configs as $config) {
        if (in_array($config['category_slug'], $product_cats)) {
            return $config;
        }
    }
    return null;
}

/**
 * Get shipping tiers for a specific config
 */
function dpp_get_config_shipping_tiers($config) {
    if ($config['shipping_mode'] !== 'tiered') return [];
    return isset($config['shipping_tiers']) ? $config['shipping_tiers'] : [];
}

/**
 * Calculate shipping cost for a config and quantity
 */
function dpp_calculate_shipping($config, $quantity) {
    if ($config['shipping_mode'] === 'flat') {
        return (float) $config['flat_shipping'];
    }

    // Tiered mode
    $tiers = dpp_get_config_shipping_tiers($config);
    if (isset($tiers[$quantity])) {
        return (float) $tiers[$quantity];
    }
    return (float) $config['shipping_max'];
}

// ============================================================
// REGISTER SETTINGS
// ============================================================

add_action('admin_init', 'dpp_register_shipping_settings');

function dpp_register_shipping_settings() {
    register_setting('dpp_global_settings_group', 'dpp_global_settings', 'dpp_sanitize_global_settings');
}

function dpp_sanitize_global_settings($input) {
    $sanitized = [];
    $sanitized['pfand_per_unit'] = isset($input['pfand_per_unit']) ? floatval(str_replace(',', '.', $input['pfand_per_unit'])) : 6.00;
    return $sanitized;
}

// ============================================================
// HANDLE CATEGORY CONFIG SAVE/DELETE (custom POST handler)
// ============================================================

add_action('admin_init', 'dpp_handle_category_actions');

function dpp_handle_category_actions() {
    // Save category config
    if (isset($_POST['dpp_save_category']) && check_admin_referer('dpp_category_nonce', 'dpp_category_nonce_field')) {
        $configs = dpp_get_category_configs();
        $index = isset($_POST['dpp_config_index']) ? intval($_POST['dpp_config_index']) : -1;

        $new_config = [
            'category_slug' => sanitize_text_field($_POST['category_slug']),
            'shipping_mode' => in_array($_POST['shipping_mode'], ['tiered', 'flat']) ? $_POST['shipping_mode'] : 'tiered',
            'start_qty'     => max(1, intval($_POST['start_qty'])),
            'qty_step'      => max(1, intval($_POST['qty_step'])),
            'flat_shipping'  => floatval(str_replace(',', '.', $_POST['flat_shipping'])),
            'shipping_max'   => floatval(str_replace(',', '.', $_POST['shipping_max'])),
            'shipping_tiers' => [],
        ];

        // Parse shipping tiers
        if (isset($_POST['shipping_tiers']) && is_array($_POST['shipping_tiers'])) {
            foreach ($_POST['shipping_tiers'] as $qty => $cost) {
                $new_config['shipping_tiers'][intval($qty)] = floatval(str_replace(',', '.', $cost));
            }
        }

        if ($index >= 0 && isset($configs[$index])) {
            $configs[$index] = $new_config; // Update existing
        } else {
            $configs[] = $new_config; // Add new
        }

        update_option('dpp_category_configs', $configs);

        wp_redirect(admin_url('admin.php?page=dpp-shipping-settings&dpp-saved=1'));
        exit;
    }

    // Delete category config
    if (isset($_GET['dpp_delete_config']) && check_admin_referer('dpp_delete_nonce')) {
        $index = intval($_GET['dpp_delete_config']);
        $configs = dpp_get_category_configs();

        if (isset($configs[$index])) {
            array_splice($configs, $index, 1);
            update_option('dpp_category_configs', $configs);
        }

        wp_redirect(admin_url('admin.php?page=dpp-shipping-settings&dpp-deleted=1'));
        exit;
    }
}

// ============================================================
// RENDER ADMIN PAGE
// ============================================================

function dpp_render_shipping_settings_page() {
    $global = dpp_get_global_settings();
    $configs = dpp_get_category_configs();

    // Get all WooCommerce product categories
    $product_cats = get_terms([
        'taxonomy'   => 'product_cat',
        'hide_empty' => false,
        'orderby'    => 'name',
        'order'      => 'ASC',
    ]);

    // Check if editing an existing config
    $editing_index = isset($_GET['edit_config']) ? intval($_GET['edit_config']) : -1;
    $editing_config = ($editing_index >= 0 && isset($configs[$editing_index])) ? $configs[$editing_index] : null;

    if (isset($_GET['dpp-saved'])) {
        echo '<div class="notice notice-success is-dismissible"><p><strong>Category configuration saved successfully!</strong></p></div>';
    }
    if (isset($_GET['dpp-deleted'])) {
        echo '<div class="notice notice-warning is-dismissible"><p><strong>Category configuration deleted.</strong></p></div>';
    }
    ?>
    <style>
        .dpp-settings-card {
            background: #fff;
            border: 1px solid #c3c4c7;
            border-radius: 8px;
            padding: 25px;
            margin: 20px 0;
            max-width: 850px;
        }
        .dpp-settings-card h2 {
            margin-top: 0;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .dpp-config-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 15px;
        }
        .dpp-config-table th,
        .dpp-config-table td {
            padding: 12px 15px;
            text-align: left;
            border-bottom: 1px solid #e2e4e7;
        }
        .dpp-config-table th {
            background: #f6f7f7;
            font-weight: 600;
        }
        .dpp-config-table tr:last-child td {
            border-bottom: none;
        }
        .dpp-badge {
            display: inline-block;
            padding: 3px 10px;
            border-radius: 12px;
            font-size: 12px;
            font-weight: 600;
        }
        .dpp-badge-tiered { background: #e8f5e9; color: #2e7d32; }
        .dpp-badge-flat { background: #e3f2fd; color: #1565c0; }
        .dpp-tier-inputs { margin-top: 10px; }
        .dpp-tier-inputs .tier-row {
            display: flex;
            align-items: center;
            gap: 10px;
            margin-bottom: 8px;
        }
        .dpp-tier-inputs label { min-width: 100px; }
        .dpp-tier-inputs input { max-width: 120px; }
        .dpp-action-btn {
            display: inline-block;
            padding: 4px 10px;
            border-radius: 4px;
            text-decoration: none;
            font-size: 13px;
            cursor: pointer;
        }
        .dpp-action-edit { background: #2271b1; color: #fff; }
        .dpp-action-edit:hover { background: #135e96; color: #fff; }
        .dpp-action-delete { background: #d63638; color: #fff; }
        .dpp-action-delete:hover { background: #b32d2e; color: #fff; }
    </style>

    <div class="wrap">
        <h1>
            <span class="dashicons dashicons-admin-generic" style="vertical-align: middle;"></span>
            Shipping & Pricing Settings
        </h1>
        <p>Manage Pfand, create unlimited category shipping configurations, and assign shipping rules to any product category.</p>

        <!-- Global: Pfand Settings -->
        <div class="dpp-settings-card">
            <h2>
                <span class="dashicons dashicons-money-alt" style="color: #2271b1;"></span>
                Pfand (Deposit)
            </h2>
            <p style="color: #646970;">This deposit is added per Karton across all categories.</p>
            <form method="post" action="options.php">
                <?php settings_fields('dpp_global_settings_group'); ?>
                <table class="form-table">
                    <tr>
                        <th scope="row"><label for="pfand_per_unit">Pfand pro Karton (€)</label></th>
                        <td>
                            <input type="text" id="pfand_per_unit" name="dpp_global_settings[pfand_per_unit]"
                                   value="<?php echo esc_attr(number_format($global['pfand_per_unit'], 2, ',', '.')); ?>"
                                   style="max-width: 120px;" />
                        </td>
                    </tr>
                </table>
                <?php submit_button('Pfand speichern', 'primary', 'submit', false); ?>
            </form>
        </div>

        <!-- Existing Category Configs -->
        <div class="dpp-settings-card">
            <h2>
                <span class="dashicons dashicons-list-view" style="color: #2271b1;"></span>
                Category Shipping Configurations
            </h2>
            <p style="color: #646970;">Each category can have its own shipping mode, tiers, and quantity rules.</p>

            <?php if (empty($configs)) : ?>
                <div style="padding: 30px; text-align: center; background: #f6f7f7; border-radius: 8px; margin-top: 15px;">
                    <span class="dashicons dashicons-info-outline" style="font-size: 40px; color: #c3c4c7;"></span>
                    <p style="color: #646970; margin-top: 10px;">No category configurations yet. Add your first one below.</p>
                </div>
            <?php else : ?>
                <table class="dpp-config-table">
                    <thead>
                        <tr>
                            <th>Category</th>
                            <th>Shipping Mode</th>
                            <th>Start Qty</th>
                            <th>Step</th>
                            <th>Shipping</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($configs as $i => $config) : ?>
                        <tr>
                            <td><strong><?php echo esc_html($config['category_slug']); ?></strong></td>
                            <td>
                                <?php if ($config['shipping_mode'] === 'tiered') : ?>
                                    <span class="dpp-badge dpp-badge-tiered">Tiered</span>
                                <?php else : ?>
                                    <span class="dpp-badge dpp-badge-flat">Flat</span>
                                <?php endif; ?>
                            </td>
                            <td><?php echo esc_html($config['start_qty']); ?></td>
                            <td><?php echo esc_html($config['qty_step']); ?></td>
                            <td>
                                <?php if ($config['shipping_mode'] === 'flat') : ?>
                                    €<?php echo number_format($config['flat_shipping'], 2, ',', '.'); ?>
                                <?php else : ?>
                                    <?php
                                    $tiers = $config['shipping_tiers'];
                                    $preview = [];
                                    foreach ($tiers as $q => $c) {
                                        $preview[] = $q . '→€' . number_format($c, 2, ',', '.');
                                    }
                                    echo implode(', ', array_slice($preview, 0, 3));
                                    if (count($preview) > 3) echo '...';
                                    echo ' | max: €' . number_format($config['shipping_max'], 2, ',', '.');
                                    ?>
                                <?php endif; ?>
                            </td>
                            <td>
                                <a href="<?php echo admin_url('admin.php?page=dpp-shipping-settings&edit_config=' . $i); ?>" class="dpp-action-btn dpp-action-edit">Edit</a>
                                <a href="<?php echo wp_nonce_url(admin_url('admin.php?page=dpp-shipping-settings&dpp_delete_config=' . $i), 'dpp_delete_nonce'); ?>"
                                   class="dpp-action-btn dpp-action-delete"
                                   onclick="return confirm('Are you sure you want to delete this configuration?');">Delete</a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

        <!-- Add / Edit Category Config -->
        <div class="dpp-settings-card" id="category-form">
            <h2>
                <span class="dashicons dashicons-<?php echo $editing_config ? 'edit' : 'plus-alt'; ?>" style="color: #2271b1;"></span>
                <?php echo $editing_config ? 'Edit Category Configuration' : 'Add New Category Configuration'; ?>
            </h2>

            <form method="post" action="">
                <?php wp_nonce_field('dpp_category_nonce', 'dpp_category_nonce_field'); ?>
                <input type="hidden" name="dpp_config_index" value="<?php echo esc_attr($editing_index); ?>" />

                <table class="form-table">
                    <tr>
                        <th scope="row"><label for="category_slug">Product Category</label></th>
                        <td>
                            <select id="category_slug" name="category_slug" style="min-width: 300px;" required>
                                <option value="">— Select Category —</option>
                                <?php if (!is_wp_error($product_cats)) : ?>
                                    <?php foreach ($product_cats as $cat) : ?>
                                        <option value="<?php echo esc_attr($cat->slug); ?>"
                                            <?php echo ($editing_config && $editing_config['category_slug'] === $cat->slug) ? 'selected' : ''; ?>>
                                            <?php echo esc_html($cat->name); ?> (<?php echo esc_html($cat->slug); ?>)
                                        </option>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="shipping_mode">Shipping Mode</label></th>
                        <td>
                            <select id="shipping_mode" name="shipping_mode" style="min-width: 200px;" onchange="dppToggleShippingMode()">
                                <option value="tiered" <?php echo ($editing_config && $editing_config['shipping_mode'] === 'tiered') ? 'selected' : ''; ?>>
                                    Tiered (quantity-based)
                                </option>
                                <option value="flat" <?php echo ($editing_config && $editing_config['shipping_mode'] === 'flat') ? 'selected' : ''; ?>>
                                    Flat (fixed cost)
                                </option>
                            </select>
                            <p class="description">
                                <strong>Tiered:</strong> Different shipping cost per quantity (1→€9.95, 2→€14.95, etc.)<br>
                                <strong>Flat:</strong> Same shipping cost regardless of quantity
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="start_qty">Start Quantity</label></th>
                        <td>
                            <input type="number" id="start_qty" name="start_qty" min="1"
                                   value="<?php echo esc_attr($editing_config ? $editing_config['start_qty'] : 1); ?>"
                                   style="max-width: 120px;" />
                            <p class="description">Minimum order quantity (e.g. 1 for single, 6 for bulk)</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="qty_step">Quantity Step</label></th>
                        <td>
                            <input type="number" id="qty_step" name="qty_step" min="1"
                                   value="<?php echo esc_attr($editing_config ? $editing_config['qty_step'] : 1); ?>"
                                   style="max-width: 120px;" />
                            <p class="description">Increment step (1 for single cartons, 6 for bulk packs, etc.)</p>
                        </td>
                    </tr>
                </table>

                <!-- Tiered shipping fields -->
                <div id="dpp-tiered-fields" style="margin-top: 20px; padding: 20px; background: #f6f7f7; border-radius: 8px;">
                    <h3 style="margin-top: 0;">Shipping Tiers</h3>
                    <p style="color: #646970;">Set shipping cost for each quantity level.</p>
                    <div class="dpp-tier-inputs">
                        <?php for ($i = 1; $i <= 6; $i++) :
                            $tier_val = ($editing_config && isset($editing_config['shipping_tiers'][$i])) ? $editing_config['shipping_tiers'][$i] : '';
                        ?>
                        <div class="tier-row">
                            <label for="tier_<?php echo $i; ?>"><?php echo $i; ?> Karton (€):</label>
                            <input type="text" id="tier_<?php echo $i; ?>" name="shipping_tiers[<?php echo $i; ?>]"
                                   value="<?php echo $tier_val !== '' ? esc_attr(number_format($tier_val, 2, ',', '.')) : ''; ?>"
                                   placeholder="0,00" style="max-width: 120px;" />
                        </div>
                        <?php endfor; ?>
                        <div class="tier-row" style="margin-top: 10px; padding-top: 10px; border-top: 1px solid #ddd;">
                            <label for="shipping_max">7+ Karton (€):</label>
                            <input type="text" id="shipping_max" name="shipping_max"
                                   value="<?php echo ($editing_config && isset($editing_config['shipping_max'])) ? esc_attr(number_format($editing_config['shipping_max'], 2, ',', '.')) : ''; ?>"
                                   placeholder="0,00" style="max-width: 120px;" />
                        </div>
                    </div>
                </div>

                <!-- Flat shipping field -->
                <div id="dpp-flat-fields" style="margin-top: 20px; padding: 20px; background: #f6f7f7; border-radius: 8px; display: none;">
                    <h3 style="margin-top: 0;">Flat Shipping Cost</h3>
                    <div class="tier-row">
                        <label for="flat_shipping">Shipping (€):</label>
                        <input type="text" id="flat_shipping" name="flat_shipping"
                               value="<?php echo ($editing_config && isset($editing_config['flat_shipping'])) ? esc_attr(number_format($editing_config['flat_shipping'], 2, ',', '.')) : ''; ?>"
                               placeholder="0,00" style="max-width: 120px;" />
                    </div>
                </div>

                <p style="margin-top: 20px;">
                    <input type="submit" name="dpp_save_category" class="button button-primary button-large"
                           value="<?php echo $editing_config ? 'Update Configuration' : 'Add Configuration'; ?>" />
                    <?php if ($editing_config) : ?>
                        <a href="<?php echo admin_url('admin.php?page=dpp-shipping-settings'); ?>" class="button button-secondary" style="margin-left: 10px;">Cancel</a>
                    <?php endif; ?>
                </p>
            </form>
        </div>
    </div>

    <script>
    function dppToggleShippingMode() {
        var mode = document.getElementById('shipping_mode').value;
        document.getElementById('dpp-tiered-fields').style.display = mode === 'tiered' ? 'block' : 'none';
        document.getElementById('dpp-flat-fields').style.display = mode === 'flat' ? 'block' : 'none';
    }
    dppToggleShippingMode(); // Run on page load
    </script>
    <?php
}
