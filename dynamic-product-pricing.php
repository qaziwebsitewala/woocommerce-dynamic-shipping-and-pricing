<?php
/**
 * Plugin Name: Dynamic Product Pricing
 * Plugin URI: https://www.linkedin.com/in/hasan-qazi/
 * Description: Display a custom product quantity widget with dynamic pricing using shortcode [dynamic_product_pricing product_id="123"]
 * Version: 3.0
 * Author: Hasan Alam Qazi
 * Author URI: https://www.linkedin.com/in/hasan-qazi/ */

if (!defined('ABSPATH')) exit;

require_once plugin_dir_path( __FILE__ ) . '/includes/shipping-settings.php';
require_once plugin_dir_path( __FILE__ ) . '/includes/cart-page-integration.php';

// Enqueue JS and CSS
function dpp_enqueue_scripts() {
    wp_enqueue_style('dpp-style', plugin_dir_url(__FILE__) . 'dpp-style.css');
    
    wp_enqueue_script('dpp-script', plugin_dir_url(__FILE__) . 'dpp-script.js', ['jquery'], '2.0', true);
    
    wp_localize_script('dpp-script', 'my_plugin_vars', array(
        'svg_icon' => plugin_dir_url(__FILE__) . 'assets/arrow-right-white.svg',
    ));

    wp_localize_script('dpp-script', 'dpp_vars', [
        'ajax_url' => admin_url('admin-ajax.php'),
        'cart_url' => wc_get_cart_url(),
    ]);
	
    if ( function_exists('is_woocommerce') ) {
        wp_enqueue_script('wc-cart-fragments');
    }
}
add_action('wp_enqueue_scripts', 'dpp_enqueue_scripts', 999);


// Shortcode handler
function dpp_shortcode($atts) {
    $atts = shortcode_atts([
        'product_id' => 0
    ], $atts, 'dynamic_product_pricing');
    $product_id = intval($atts['product_id']);
    if (!$product_id) return '<p><strong>No product ID provided.</strong></p>';
    $product = wc_get_product($product_id);
    if (!$product) return '<p><strong>Invalid product ID.</strong></p>';
    $price = (float) wc_get_price_to_display($product, [
        'price' => $product->get_price()
    ]);

    // Get settings
    $global = dpp_get_global_settings();
    $config = dpp_get_product_config($product_id);

    if (!$config) {
        return '<p><strong>No pricing configuration found for this product category.</strong></p>';
    }

    $pfand_per_unit = (float) $global['pfand_per_unit'];
    $qty_step = (int) $config['qty_step'];
    $start_qty = (int) $config['start_qty'];
    $shipping_mode = $config['shipping_mode'];

    // Build shipping tiers JSON for JavaScript
    if ($shipping_mode === 'tiered') {
        $shipping_tiers = json_encode(dpp_get_config_shipping_tiers($config));
        $shipping_max = (float) $config['shipping_max'];
        $flat_shipping = 0;
    } else {
        $shipping_tiers = json_encode(new stdClass()); // empty object
        $shipping_max = (float) $config['flat_shipping'];
        $flat_shipping = (float) $config['flat_shipping'];
    }

    $currency = get_woocommerce_currency_symbol();

    // Calculate initial values
    $initial_qty = $start_qty;

    if ($shipping_mode === 'flat') {
        $initial_product_total = $price;
        $initial_pfand = $pfand_per_unit * $initial_qty;
        $initial_shipping = $flat_shipping;
        $price_per_unit = $price / $start_qty;
    } else {
        $initial_product_total = $price * $start_qty;
        $initial_pfand = $pfand_per_unit * $initial_qty;
        $initial_shipping = dpp_calculate_shipping($config, $start_qty);
        $price_per_unit = $price;
        // For tiered with start_qty = 1, product total is just the price
        if ($start_qty === 1) {
            $initial_product_total = $price;
        }
    }

    $initial_total = $initial_product_total + $initial_pfand + $initial_shipping;

    // Product total displayed includes Pfand
    $display_product_total = $initial_product_total + $initial_pfand;
    $formatted_product = number_format($display_product_total, 2, ',', '.');
    $formatted_shipping = number_format($initial_shipping, 2, ',', '.');
    $formatted_total = number_format($initial_total, 2, ',', '.');

    ob_start(); ?>
<div class="dpp-widget"
     data-product-id="<?php echo esc_attr($product_id); ?>"
     data-product-price="<?php echo esc_attr($price); ?>"
     data-price-per-unit="<?php echo esc_attr($price_per_unit); ?>"
     data-shipping-tiers='<?php echo $shipping_tiers; ?>'
     data-shipping-mode="<?php echo esc_attr($shipping_mode); ?>"
     data-shipping-max="<?php echo esc_attr($shipping_max); ?>"
     data-qty-step="<?php echo esc_attr($qty_step); ?>"
     data-start-qty="<?php echo esc_attr($start_qty); ?>"
     data-pfand-per-unit="<?php echo esc_attr($pfand_per_unit); ?>"
     data-flat-shipping="<?php echo esc_attr($flat_shipping); ?>">
    <div class="dpp-price">
        <span class="dpp-qty-display"><?php echo $initial_qty; ?></span> Karton
        <span class="dpp-product-total"><?php echo $currency . $formatted_product; ?></span>
        zzgl <span class="dpp-shipping"><?php echo $currency . $formatted_shipping; ?></span> Versand
    </div>
    <div class="dpp-total-price">
        Gesamt: <span class="dpp-total"><?php echo $currency . $formatted_total; ?></span>
    </div>
    <div class="button-wrap">
        <div class="dpp-qty-wrap">
            <button class="dpp-minus">-</button>
            <input type="number" class="dpp-qty" value="<?php echo $initial_qty; ?>" min="<?php echo $start_qty; ?>" step="<?php echo $qty_step; ?>" />
            <button class="dpp-plus">+</button>
        </div>
        <button class="dpp-add-to-cart">
            In den Warenkorb
            <span class="dpp-icon"></span>
        </button>
    </div>
    <div class="dpp-message" style="margin-top:10px;"></div>
</div>
    <?php
    return ob_get_clean();
}
add_shortcode('dynamic_product_pricing', 'dpp_shortcode');

// Handle AJAX Add to Cart
function dpp_ajax_add_to_cart() {
    if ( ! defined('DOING_AJAX') || ! DOING_AJAX ) {
        wp_die();
    }
    
    $product_id = isset($_POST['product_id']) ? intval($_POST['product_id']) : 0;
    $quantity   = isset($_POST['quantity']) ? intval($_POST['quantity']) : 1;
    $custom_price = isset($_POST['custom_price']) ? floatval($_POST['custom_price']) : 0;
    $product_price = isset($_POST['product_price']) ? floatval($_POST['product_price']) : 0;
    $shipping_cost = isset($_POST['shipping_cost']) ? floatval($_POST['shipping_cost']) : 0;
    
    if ( $product_id <= 0 || $quantity <= 0 ) {
        wp_send_json_error([
            'message' => 'Ungültige Produktdaten.'
        ]);
    }
    
    $per_item_price = $custom_price / $quantity;
    
    $cart_item_data = array(
        'custom_per_item_price' => $per_item_price,
        'includes_shipping' => true,
        'shipping_cost' => $shipping_cost,
        'product_only_price' => $product_price * $quantity,
        'unique_key' => md5(microtime() . rand())
    );
    
    $added = WC()->cart->add_to_cart($product_id, $quantity, 0, array(), $cart_item_data);
    
    if ( $added ) {
        WC()->cart->calculate_totals();
        
        ob_start();
        woocommerce_mini_cart();
        $mini_cart = ob_get_clean();
        
        $fragments = array(
            'div.widget_shopping_cart_content' => '<div class="widget_shopping_cart_content">' . $mini_cart . '</div>',
        );
        
        $fragments = apply_filters('woocommerce_add_to_cart_fragments', $fragments);
        
        wp_send_json_success([
            'message'   => 'Zum Warenkorb hinzugefügt.',
            'fragments' => $fragments,
            'cart_hash' => WC()->cart->get_cart_hash()
        ]);
    } else {
        wp_send_json_error([
            'message' => 'Produkt konnte nicht hinzugefügt werden.'
        ]);
    }
    
    wp_die();
}
add_action('wp_ajax_dpp_add_to_cart', 'dpp_ajax_add_to_cart');
add_action('wp_ajax_nopriv_dpp_add_to_cart', 'dpp_ajax_add_to_cart');

// Override the "Preis" column on cart page
add_filter('woocommerce_cart_item_price', 'dpp_display_cart_item_price', 10, 3);
function dpp_display_cart_item_price($price_html, $cart_item, $cart_item_key) {
    if (!isset($cart_item['includes_shipping']) || !$cart_item['includes_shipping']) {
        return $price_html;
    }

    $product_id = $cart_item['product_id'];
    $product = wc_get_product($product_id);
    if (!$product) return $price_html;

    $global = dpp_get_global_settings();
    $config = dpp_get_product_config($product_id);
    if (!$config) return $price_html;

    $pfand_per_unit = (float) $global['pfand_per_unit'];
    $base_price = (float) $product->get_price();
    $quantity = $cart_item['quantity'];

    if ($config['shipping_mode'] === 'flat') {
        $start_qty = (int) $config['start_qty'];
        $multiplier = $quantity / $start_qty;
        if ($multiplier < 1) $multiplier = 1;
        $product_total = $base_price * $multiplier;
    } else {
        $product_total = $base_price * $quantity;
    }

    $display_price = $product_total + ($pfand_per_unit * $quantity);

    return wc_price($display_price);
}

// Display shipping cost under item in cart
add_filter('woocommerce_cart_item_name', 'dpp_display_shipping_breakdown', 10, 3);
function dpp_display_shipping_breakdown($product_name, $cart_item, $cart_item_key) {
    if (isset($cart_item['shipping_cost']) && $cart_item['shipping_cost'] > 0) {
        $shipping = wc_price($cart_item['shipping_cost']);
        $product_name .= '<br><small style="color: #666;">Versandkosten: ' . $shipping . '</small>';
    }
    return $product_name;
}

// Save shipping info to order meta
add_action('woocommerce_checkout_create_order_line_item', 'dpp_save_shipping_info_to_order', 10, 4);
function dpp_save_shipping_info_to_order($item, $cart_item_key, $values, $order) {
    if (isset($values['shipping_cost'])) {
        $item->add_meta_data('Versandkosten', wc_price($values['shipping_cost']), true);
    }
    if (isset($values['product_only_price'])) {
        $item->add_meta_data('_product_only_price', $values['product_only_price'], true);
    }
}

// Display shipping in order items (Thank you page, emails, admin)
add_filter('woocommerce_order_item_name', 'dpp_display_order_shipping_note', 10, 2);
function dpp_display_order_shipping_note($product_name, $item) {
    $shipping = $item->get_meta('Versandkosten');
    if ($shipping) {
        $product_name .= '<br><small style="color: #666;">Versandkosten: ' . $shipping . '</small>';
    }
    return $product_name;
}

function dpp_add_admin_menu() {
    add_menu_page(
        'Dynamic Pricing Settings',
        'Dynamic Pricing',
        'manage_options',
        'dynamic-pricing-settings',
        'dpp_render_admin_page',
        'dashicons-cart',
        56
    );

    add_submenu_page(
        'dynamic-pricing-settings',
        'All Active Products',
        'All Products',
        'manage_options',
        'dpp-all-products',
        'dpp_render_all_products_page'
    );

    add_submenu_page(
        'dynamic-pricing-settings',
        'Shipping & Pricing Settings',
        'Shipping Settings',
        'manage_options',
        'dpp-shipping-settings',
        'dpp_render_shipping_settings_page'
    );
}
add_action('admin_menu', 'dpp_add_admin_menu');

// Main plugin settings page
function dpp_render_admin_page() {
    $configs = dpp_get_category_configs();
    ?>
<div class="dpp-admin-wrap">
        <div class="dpp-header">
            <h1><span class="dashicons dashicons-cart"></span> Dynamic Product Pricing</h1>
            <p>Create beautiful, interactive pricing widgets with quantity controls and tiered shipping costs</p>
        </div>

        <div class="dpp-grid">
            <div class="dpp-card">
				<div class="wrap-box101" style="display: flex; align-items: center;gap: 10px;">		
                <div class="dpp-card-icon">
                    <span class="dashicons dashicons-admin-plugins"></span>
                </div>
                <h2>Quick Start</h2> </div>
                <p>Add the dynamic pricing widget to any page, post, or product using this shortcode:</p>
				 <code id="shortcode-example">[dynamic_product_pricing product_id="123"]</code>
                <p style="font-size: 13px; color: #9ca3af;">Replace <strong>123</strong> with your actual product ID</p>
            </div>

            <div class="dpp-card">
				<div class="wrap-box101" style="display: flex; align-items: center;gap: 10px;">
                <div class="dpp-card-icon">
                    <span class="dashicons dashicons-star-filled"></span>
                </div>
                <h2>Features</h2>
				</div>
                <ul class="dpp-feature-list">
                    <li>Unlimited category configurations</li>
                    <li>Tiered or flat shipping per category</li>
                    <li>Configurable Pfand (deposit)</li>
                    <li>Dynamic cart recalculation</li>
                    <li>Mobile responsive design</li>
                    <li>WooCommerce integration</li>
                </ul>
            </div>

            <div class="dpp-card">
				<div class="wrap-box101" style="display: flex; align-items: center;gap: 10px;">
                <div class="dpp-card-icon">
                    <span class="dashicons dashicons-admin-generic"></span>
                </div>
                <h2>Quick Links</h2>
				</div>
                <p>Manage your pricing configurations and view products.</p>
                <a href="admin.php?page=dpp-shipping-settings" class="dpp-button" style="margin-bottom: 10px; display: inline-block;">
                    <span class="dashicons dashicons-admin-generic" style="vertical-align: middle; margin-right: 5px;"></span>
                    Shipping Settings
                </a><br>
                <a href="admin.php?page=dpp-all-products" class="dpp-button" style="display: inline-block;">
                    <span class="dashicons dashicons-list-view" style="vertical-align: middle; margin-right: 5px;"></span>
                    View All Products
                </a>
            </div>
        </div>

        <!-- Active Configs Summary -->
        <div class="dpp-card">
            <h2 style="margin-bottom: 20px;">
                <span class="dashicons dashicons-list-view" style="color: #2271b1; vertical-align: middle;"></span>
                Active Category Configurations (<?php echo count($configs); ?>)
            </h2>
            <?php if (empty($configs)) : ?>
                <p style="color: #646970;">No configurations yet. <a href="admin.php?page=dpp-shipping-settings">Add your first category configuration</a>.</p>
            <?php else : ?>
                <?php foreach ($configs as $config) : ?>
                <div style="padding: 12px 15px; background: #f6f7f7; border-radius: 6px; margin-bottom: 8px; display: flex; justify-content: space-between; align-items: center;">
                    <div>
                        <strong><?php echo esc_html($config['category_slug']); ?></strong>
                        <span style="display: inline-block; padding: 2px 8px; border-radius: 10px; font-size: 11px; margin-left: 8px; background: <?php echo $config['shipping_mode'] === 'tiered' ? '#e8f5e9' : '#e3f2fd'; ?>; color: <?php echo $config['shipping_mode'] === 'tiered' ? '#2e7d32' : '#1565c0'; ?>;">
                            <?php echo ucfirst($config['shipping_mode']); ?>
                        </span>
                    </div>
                    <div style="color: #646970; font-size: 13px;">
                        Start: <?php echo $config['start_qty']; ?> | Step: <?php echo $config['qty_step']; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
    <?php
}

// Submenu page: Display all active products
function dpp_render_all_products_page() {
    if (!class_exists('WooCommerce')) {
        echo '<div class="notice notice-error"><p>WooCommerce is not active. Please install and activate WooCommerce.</p></div>';
        return;
    }

    $args = array(
        'post_type'      => 'product',
        'post_status'    => 'publish',
        'posts_per_page' => -1,
        'orderby'        => 'title',
        'order'          => 'ASC',
    );

    $products = get_posts($args);
    ?>
    <div class="wrap">
        <h1><span class="dashicons dashicons-products" style="vertical-align: middle;"></span> All Active Products</h1>
        <p>Here is a list of all published WooCommerce products with their corresponding IDs and DPP status:</p>
        <table class="widefat striped">
            <thead>
                <tr>
                    <th>Product ID</th>
                    <th>Product Name</th>
                    <th>DPP Config</th>
                </tr>
            </thead>
            <tbody>
                <?php
                if ($products) {
                    foreach ($products as $prod) {
                        $config = dpp_get_product_config($prod->ID);
                        echo '<tr>';
                        echo '<td>' . esc_html($prod->ID) . '</td>';
                        echo '<td>' . esc_html($prod->post_title) . '</td>';
                        if ($config) {
                            echo '<td><span style="color: #2e7d32;">✓</span> ' . esc_html($config['category_slug']) . ' (' . ucfirst($config['shipping_mode']) . ')</td>';
                        } else {
                            echo '<td style="color: #999;">— No config —</td>';
                        }
                        echo '</tr>';
                    }
                } else {
                    echo '<tr><td colspan="3">No active products found.</td></tr>';
                }
                ?>
            </tbody>
        </table>
    </div>
    <?php
}
