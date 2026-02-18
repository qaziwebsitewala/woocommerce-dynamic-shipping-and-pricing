document.addEventListener("DOMContentLoaded", function () {
    document.querySelectorAll('.dpp-widget').forEach(function (widget) {
        const productPrice = parseFloat(widget.dataset.productPrice);
        const pricePerUnit = parseFloat(widget.dataset.pricePerUnit);
        const productId = widget.dataset.productId;
        const shippingTiers = JSON.parse(widget.dataset.shippingTiers);
        const shippingMode = widget.dataset.shippingMode;       // 'tiered' or 'flat'
        const shippingMax = parseFloat(widget.dataset.shippingMax);
        const qtyStep = parseInt(widget.dataset.qtyStep);
        const startQty = parseInt(widget.dataset.startQty);
        const pfandPerUnit = parseFloat(widget.dataset.pfandPerUnit);
        const flatShipping = parseFloat(widget.dataset.flatShipping);

        const qtyInput = widget.querySelector('.dpp-qty');
        const qtyDisplay = widget.querySelector('.dpp-qty-display');
        const productTotalDisplay = widget.querySelector('.dpp-product-total');
        const shippingDisplay = widget.querySelector('.dpp-shipping');
        const totalDisplay = widget.querySelector('.dpp-total');
        const messageBox = widget.querySelector('.dpp-message');
        const addBtn = widget.querySelector('.dpp-add-to-cart');

        function getShippingCost(qty) {
            if (shippingMode === 'flat') {
                return flatShipping;
            }
            // Tiered mode
            qty = parseInt(qty);
            if (shippingTiers[qty] !== undefined) {
                return shippingTiers[qty];
            }
            return shippingMax;
        }

        function formatPrice(price) {
            return '€' + new Intl.NumberFormat('de-DE', {
                minimumFractionDigits: 2,
                maximumFractionDigits: 2
            }).format(price);
        }

        function updatePrice() {
            let qty = parseInt(qtyInput.value) || startQty;

            if (qty < startQty) {
                qty = startQty;
                qtyInput.value = qty;
            }

            // Snap to step multiples if step > 1
            if (qtyStep > 1) {
                qty = Math.round(qty / qtyStep) * qtyStep;
                if (qty < startQty) qty = startQty;
                qtyInput.value = qty;
            }

            let productTotal;
            if (shippingMode === 'flat') {
                // Flat mode: base price is for startQty units, multiply by sets
                var multiplier = qty / startQty;
                productTotal = productPrice * multiplier;
            } else {
                // Tiered mode: price per unit * qty
                productTotal = pricePerUnit * qty;
            }

            var pfandTotal = pfandPerUnit * qty;
            var shipping = getShippingCost(qty);
            var displayProductTotal = productTotal + pfandTotal;
            var total = productTotal + pfandTotal + shipping;

            qtyDisplay.innerText = qty;
            productTotalDisplay.innerText = formatPrice(displayProductTotal);
            shippingDisplay.innerText = formatPrice(shipping);
            totalDisplay.innerText = formatPrice(total);
        }

        widget.querySelector('.dpp-plus').addEventListener('click', function () {
            var current = parseInt(qtyInput.value) || startQty;
            qtyInput.value = current + qtyStep;
            updatePrice();
        });

        widget.querySelector('.dpp-minus').addEventListener('click', function () {
            var current = parseInt(qtyInput.value) || startQty;
            var newVal = current - qtyStep;
            if (newVal >= startQty) {
                qtyInput.value = newVal;
                updatePrice();
            }
        });

        qtyInput.addEventListener('input', updatePrice);

        addBtn.addEventListener('click', function () {
            var quantity = parseInt(qtyInput.value) || startQty;

            if (qtyStep > 1) {
                quantity = Math.round(quantity / qtyStep) * qtyStep;
                if (quantity < startQty) quantity = startQty;
            }

            var productTotal;
            if (shippingMode === 'flat') {
                var multiplier = quantity / startQty;
                productTotal = productPrice * multiplier;
            } else {
                productTotal = pricePerUnit * quantity;
            }

            var pfandTotal = pfandPerUnit * quantity;
            var shipping = getShippingCost(quantity);
            var finalTotal = productTotal + pfandTotal + shipping;

            addBtn.disabled = true;
            messageBox.innerText = '';

            fetch(dpp_vars.ajax_url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
                },
                body: new URLSearchParams({
                    action: 'dpp_add_to_cart',
                    product_id: productId,
                    quantity: quantity,
                    custom_price: finalTotal,
                    product_price: productPrice,
                    pfand_total: pfandTotal,
                    shipping_cost: shipping
                })
            })
            .then(function (res) {
                if (!res.ok) throw new Error('Network error');
                return res.json();
            })
            .then(function (data) {
                console.log('Server response:', data);

                if (data.success) {
                    messageBox.innerText = data.data.message;
                    messageBox.style.color = 'green';

                    if (data.data.fragments) {
                        jQuery.each(data.data.fragments, function (key, value) {
                            jQuery(key).replaceWith(value);
                        });
                    }

                    jQuery(document.body).trigger('wc_fragments_refreshed');
                    jQuery(document.body).trigger('added_to_cart', [
                        data.data.fragments,
                        data.data.cart_hash,
                        jQuery(addBtn)
                    ]);
                } else {
                    messageBox.innerText = data.data.message || 'Fehler beim Hinzufügen.';
                    messageBox.style.color = 'red';
                }
            })
            .catch(function (err) {
                console.error('DPP Add to cart error:', err);
                messageBox.innerText = 'Fehler: ' + err.message;
                messageBox.style.color = 'red';
            })
            .finally(function () {
                addBtn.disabled = false;
            });
        });

        updatePrice();
    });
});
