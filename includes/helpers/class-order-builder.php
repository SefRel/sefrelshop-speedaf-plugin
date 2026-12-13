<?php

class OrderBuilder
{
    /**
     * Convert a WooCommerce order
     * into our internal shipment format.
     */
    public function build(array $data): array
    {
        if (
            empty($data['wc_order']) ||
            !($data['wc_order'] instanceof WC_Order)
        ) {
            throw new InvalidArgumentException(
                'A valid WooCommerce order is required.'
            );
        }

        /** @var WC_Order $order */
        $order = $data['wc_order'];

        $items = [];
        $categories = [];
        $totalWeight = 0.0;
        $totalValue = 0.0;
        $vendorIds = [];
        $pickupProfiles = [];

        /*
         * --------------------------------------------------------------
         * Customer information
         * --------------------------------------------------------------
         */

        $customerName = trim(
            $order->get_shipping_first_name() . ' ' .
            $order->get_shipping_last_name()
        );

        if (empty($customerName)) {
            $customerName = trim(
                $order->get_billing_first_name() . ' ' .
                $order->get_billing_last_name()
            );
        }

        $customerPhone = trim(
            $order->get_billing_phone()
        );

        $customerEmail = trim(
            $order->get_billing_email()
        );

        /*
         * --------------------------------------------------------------
         * Shipping address
         * --------------------------------------------------------------
         */

        $shippingAddress = trim(
            $order->get_shipping_address_1()
        );

        if (empty($shippingAddress)) {
            $shippingAddress = trim(
                $order->get_billing_address_1()
            );
        }

        $shippingAddress2 = trim(
            $order->get_shipping_address_2()
        );

        if (!empty($shippingAddress2)) {
            $shippingAddress .= ' ' . $shippingAddress2;
        }

        if (empty($shippingAddress)) {
            $shippingAddress = trim(
                $order->get_billing_address_1()
            );

            $billingAddress2 = trim(
                $order->get_billing_address_2()
            );

            if (!empty($billingAddress2)) {
                $shippingAddress .= ' ' . $billingAddress2;
            }
        }

        /*
         * --------------------------------------------------------------
         * Location
         * --------------------------------------------------------------
         */

        $shippingCity = trim(
            $order->get_shipping_city()
        );

        if (empty($shippingCity)) {
            $shippingCity = trim(
                $order->get_billing_city()
            );
        }

        $shippingState = trim(
            $order->get_shipping_state()
        );

        /*
         * Speedaf requires a state.
         *
         * If the shipping state is empty,
         * attempt to use the billing state.
         */
        if (empty($shippingState)) {
            $shippingState = trim(
                $order->get_billing_state()
            );
        }

        $shippingCountry = strtoupper(
            trim($order->get_shipping_country())
        );

        if (empty($shippingCountry)) {
            $shippingCountry = strtoupper(
                trim($order->get_billing_country())
            );
        }

        /*
         * --------------------------------------------------------------
         * Validate required shipment information
         * --------------------------------------------------------------
         */

        if (empty($customerName)) {
            throw new InvalidArgumentException(
                'Customer name is required before creating a shipment.'
            );
        }

        if (empty($customerPhone)) {
            throw new InvalidArgumentException(
                'Customer phone number is required before creating a shipment.'
            );
        }

        if (empty($shippingAddress)) {
            throw new InvalidArgumentException(
                'Shipping address is required before creating a shipment.'
            );
        }

        if (empty($shippingCity)) {
            throw new InvalidArgumentException(
                'Shipping city is required before creating a shipment.'
            );
        }

        if (empty($shippingState)) {
            throw new InvalidArgumentException(
                'Shipping state is required before creating a shipment.'
            );
        }

        if (empty($shippingCountry)) {
            throw new InvalidArgumentException(
                'Shipping country is required before creating a shipment.'
            );
        }

        /*
         * --------------------------------------------------------------
         * Build order items
         * --------------------------------------------------------------
         */

        foreach ($order->get_items() as $item) {

            $product = $item->get_product();

            if (!$product) {
                continue;
            }

            $quantity = (int) $item->get_quantity();

            $productId = $product->get_id();
            $vendorId = function_exists('dokan_get_vendor_by_product')
                ? (function () use ($productId) {
                    $vendor = dokan_get_vendor_by_product($productId);
                    return is_object($vendor) && method_exists($vendor, 'get_id')
                        ? (int) $vendor->get_id()
                        : 0;
                })()
                : (int) get_post_field('post_author', $productId);

            if ($vendorId <= 0) {
                throw new InvalidArgumentException(
                    'Could not identify the vendor for product ' . $productId . '.'
                );
            }

            $vendorIds[$vendorId] = true;
            $profile = $this->resolveVendorPickupProfile($vendorId, $productId);
            $profileKey = $vendorId . '|' . $profile['address'] . '|' . $profile['city'] . '|' . $profile['state'];
            $pickupProfiles[$profileKey] = $profile;

            if ($quantity <= 0) {
                continue;
            }

            /*
             * Product weight.
             *
             * WooCommerce stores product weight
             * according to the store's configured unit.
             */
            $weight = (float) $product->get_weight();

            /*
             * Temporary fallback.
             *
             * We will later replace this with
             * proper product/shipping validation.
             */
            if ($weight <= 0) {
                $weight = 0.5;
            }

            $length = (float) $product->get_length();
            $width  = (float) $product->get_width();
            $height = (float) $product->get_height();

            $price = (float) $item->get_total();

            /*
             * ----------------------------------------------------------
             * Product categories
             * ----------------------------------------------------------
             */

            $terms = get_the_terms(
                $product->get_id(),
                'product_cat'
            );

            if (
                !empty($terms) &&
                !is_wp_error($terms)
            ) {

                foreach ($terms as $term) {

                    $categories[] = strtolower(
                        $term->slug
                    );

                }
            }

            /*
             * ----------------------------------------------------------
             * Shipment item
             * ----------------------------------------------------------
             */

            $items[] = [

                'product_id' => $product->get_id(),

                'sku' => $product->get_sku(),

                'goodsName' => $product->get_name(),

                'goodsType' => 'IT01',

                'goodsQTY' => $quantity,

                'goodsWeight' => $weight,

                'goodsLength' => $length,

                'goodsWidth' => $width,

                'goodsHigh' => $height,

                'goodsValue' => $price,

                'currencyType' => function_exists(
                    'get_woocommerce_currency'
                )
                    ? get_woocommerce_currency()
                    : 'NGN',

                'unit' => 'pcs',

                'battery' => 0,

                'blInsure' => 0

            ];

            $totalWeight += (
                $weight * $quantity
            );

            $totalValue += $price;
        }

        /*
         * --------------------------------------------------------------
         * Validate items
         * --------------------------------------------------------------
         */

        if (empty($items)) {
            throw new InvalidArgumentException(
                'The order contains no valid shippable products.'
            );
        }

        if ($totalWeight <= 0) {
            throw new InvalidArgumentException(
                'Shipment weight must be greater than zero.'
            );
        }

        /*
         * --------------------------------------------------------------
         * Return standardized shipment
         * --------------------------------------------------------------
         */

        if (count($vendorIds) !== 1 || count($pickupProfiles) !== 1) {
            throw new InvalidArgumentException(
                'This order contains multiple vendors or pickup locations. Separate vendor/pickup shipments must be enabled before booking this order with Speedaf.'
            );
        }

        $sender = reset($pickupProfiles);

        return [

            'sender' => $sender,

            'order_id' => $order->get_id(),

            'customer_order_no' => $order->get_order_number(),

            'customer_name' => $customerName,

            'customer_phone' => $customerPhone,

            'customer_email' => $customerEmail,

            'shipping_address' => $shippingAddress,

            'shipping_city' => $shippingCity,

            'shipping_state' => $shippingState,

            'shipping_country' => $shippingCountry,

            'items' => $items,

            'total_weight' => $totalWeight,

            'total_value' => $totalValue,

            'categories' => array_values(
                array_unique($categories)
            )

        ];
    }

    /**
     * Resolve complete sender details from Dokan Store Profile.
     * Product-level pickup metadata overrides profile fields when present.
     */
    private function resolveVendorPickupProfile(int $vendorId, int $productId): array
    {
        $settings = get_user_meta($vendorId, 'dokan_profile_settings', true);
        $settings = is_array($settings) ? $settings : [];
        $address = isset($settings['address']) && is_array($settings['address'])
            ? $settings['address']
            : [];
        $user = get_userdata($vendorId);

        $storeName = trim((string) ($settings['store_name'] ?? ''));
        if ($storeName === '' && function_exists('dokan_get_store_info')) {
            $storeInfo = dokan_get_store_info($vendorId);
            $storeName = trim((string) ($storeInfo['store_name'] ?? ''));
        }

        $profile = [
            'name' => $storeName !== '' ? $storeName : trim((string) ($user ? $user->display_name : '')),
            'company_name' => $storeName,
            'phone' => trim((string) ($settings['phone'] ?? '')),
            'email' => trim((string) ($user ? $user->user_email : '')),
            'country' => strtoupper(trim((string) ($address['country'] ?? 'NG'))),
            'state' => trim((string) ($address['state'] ?? '')),
            'city' => trim((string) ($address['city'] ?? '')),
            'address' => trim(
                (string) ($address['street_1'] ?? '') . ' ' .
                (string) ($address['street_2'] ?? '')
            ),
        ];

        $overrides = [
            'name' => '_sefrelshop_speedaf_pickup_name',
            'phone' => '_sefrelshop_speedaf_pickup_phone',
            'email' => '_sefrelshop_speedaf_pickup_email',
            'address' => '_sefrelshop_speedaf_pickup_address',
            'city' => '_sefrelshop_speedaf_pickup_city',
            'state' => '_sefrelshop_speedaf_pickup_state',
            'country' => '_sefrelshop_speedaf_pickup_country',
        ];

        foreach ($overrides as $field => $metaKey) {
            $value = trim((string) get_post_meta($productId, $metaKey, true));
            if ($value !== '') {
                $profile[$field] = $field === 'country' ? strtoupper($value) : $value;
            }
        }

        if ($profile['company_name'] === '') {
            $profile['company_name'] = $profile['name'];
        }

        foreach (['name', 'phone', 'email', 'country', 'state', 'city', 'address'] as $field) {
            if ($profile[$field] === '') {
                throw new InvalidArgumentException(
                    sprintf(
                        'Vendor #%d is missing sender %s in Dokan Store Profile or product pickup settings.',
                        $vendorId,
                        $field
                    )
                );
            }
        }

        return $profile + ['vendor_id' => $vendorId];
    }

}