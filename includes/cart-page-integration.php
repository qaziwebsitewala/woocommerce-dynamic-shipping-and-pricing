<?php
/**
 * Dynamic Product Pricing - Cart Page Integration
 * 
 * Recalculates the per-item price whenever cart quantities change,
 * using the dynamic category config system.
 */

if (!defined('ABSPATH')) exit;

add_action('woocommerce_before_calculate_totals', 'dpp_recalculate_cart_prices', 20, 1);

function dpp_recalculate_cart_prices($cart) {
    if (is_admin() && !defined('DOING_AJAX')) return;

    static $running = false;
    if ($running) return;
    $running = true;

    $global = dpp_get_global_settings();
    $pfand_per_unit = (float) $global['pfand_per_unit'];

    foreach ($cart->get_cart() as $cart_item_key => $cart_item) {
        // Only process DPP items
        if (!isset($cart_item['includes_shipping']) || !$cart_item['includes_shipping']) {
            continue;
        }

        $product_id = $cart_item['product_id'];
        $quantity = $cart_item['quantity'];

        $product = wc_get_product($product_id);
        if (!$product) continue;

        $config = dpp_get_product_config($product_id);
        if (!$config) continue;

        $base_price = (float) $product->get_price();

        if ($config['shipping_mode'] === 'flat') {
            // Flat mode: base price is for start_qty units
            $start_qty = (int) $config['start_qty'];
            $multiplier = $quantity / $start_qty;
            if ($multiplier < 1) $multiplier = 1;

            $product_total = $base_price * $multiplier;
            $pfand_total = $pfand_per_unit * $quantity;
            $shipping_cost = (float) $config['flat_shipping'];
        } else {
            // Tiered mode: price per unit * qty
            $product_total = $base_price * $quantity;
            $pfand_total = $pfand_per_unit * $quantity;
            $shipping_cost = dpp_calculate_shipping($config, $quantity);
        }

        // Calculate new per-item price: (product + pfand + shipping) / qty
        $total_with_shipping = $product_total + $pfand_total + $shipping_cost;
        $new_per_item_price = $total_with_shipping / $quantity;

        $cart_item['data']->set_price($new_per_item_price);

        WC()->cart->cart_contents[$cart_item_key]['shipping_cost'] = $shipping_cost;
        WC()->cart->cart_contents[$cart_item_key]['custom_per_item_price'] = $new_per_item_price;
        WC()->cart->cart_contents[$cart_item_key]['product_only_price'] = $product_total;
    }

    $running = false;
}
