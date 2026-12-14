<?php

/**
 * Builds standardized shipment data from WooCommerce orders.
 *
 * Supports multiple vendors, pickup profiles and 10 kg waybill splitting.
 */
class OrderBuilder
{
    private SefrelShop_Pickup_Location_Resolver $pickupResolver;

    private SefrelShop_Shipment_Splitter $splitter;

    public function __construct(
        ?SefrelShop_Pickup_Location_Resolver $pickupResolver = null,
        ?SefrelShop_Shipment_Splitter $splitter = null
    ) {
        $this->pickupResolver = $pickupResolver
            ?? new SefrelShop_Pickup_Location_Resolver();

        $this->splitter = $splitter
            ?? new SefrelShop_Shipment_Splitter();
    }

    /**
     * Backward-compatible single-shipment builder.
     *
     * Existing callers may continue using build(), but it will
     * reject orders that require more than one waybill.
     *
     * @throws InvalidArgumentException
     */
    public function build(array $data): array
    {
        $shipments = $this->buildShipments($data);

        if (count($shipments) !== 1) {
            throw new InvalidArgumentException(
                'This order requires multiple vendor or weight-based shipments. Use buildShipments() instead.'
            );
        }

        return $shipments[0];
    }

    /**
     * Build all shipments required for a WooCommerce order.
     *
     * Each returned entry represents one Speedaf waybill.
     *
     * @return array
     * @throws InvalidArgumentException
     */
    public function buildShipments(array $data): array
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

        /*
         * 1. Customer information.
         */
        $customerName = trim(
            $order->get_shipping_first_name() . ' ' .
            $order->get_shipping_last_name()
        );

        if ($customerName === '') {
            $customerName = trim(
                $order->get_billing_first_name() . ' ' .
                $order->get_billing_last_name()
            );
        }

        $customerPhone = trim($order->get_billing_phone());
        $customerEmail = trim($order->get_billing_email());

        /*
         * 2. Customer shipping address.
         */
        $shippingAddress = trim($order->get_shipping_address_1());
        $shippingAddress2 = trim($order->get_shipping_address_2());

        if ($shippingAddress === '') {
            $shippingAddress = trim($order->get_billing_address_1());
            $shippingAddress2 = trim($order->get_billing_address_2());
        }

        if ($shippingAddress2 !== '') {
            $shippingAddress .= ' ' . $shippingAddress2;
        }

        $shippingCity = trim($order->get_shipping_city());
        if ($shippingCity === '') {
            $shippingCity = trim($order->get_billing_city());
        }

        $shippingState = trim($order->get_shipping_state());
        if ($shippingState === '') {
            $shippingState = trim($order->get_billing_state());
        }

        $shippingCountry = strtoupper(
            trim($order->get_shipping_country())
        );

        if ($shippingCountry === '') {
            $shippingCountry = strtoupper(
                trim($order->get_billing_country())
            );
        }

        $requiredCustomerFields = [
            'customer name' => $customerName,
            'customer phone' => $customerPhone,
            'shipping address' => $shippingAddress,
            'shipping city' => $shippingCity,
            'shipping state' => $shippingState,
            'shipping country' => $shippingCountry,
        ];

        foreach ($requiredCustomerFields as $field => $value) {
            if ($value === '') {
                throw new InvalidArgumentException(
                    ucfirst($field) .
                    ' is required before creating a shipment.'
                );
            }
        }

        /*
         * 3. Build splitter input and retain original order-line data.
         */
        $splitterItems = [];
        $orderLineData = [];
        $currency = function_exists('get_woocommerce_currency')
            ? get_woocommerce_currency()
            : 'NGN';

        foreach ($order->get_items() as $itemId => $item) {
            $quantity = (int) $item->get_quantity();

            if ($quantity <= 0) {
                continue;
            }

            $product = $item->get_product();

            if (!$product) {
                throw new InvalidArgumentException(
                    sprintf(
                        'Could not load the product for order item #%d.',
                        $item->get_id()
                    )
                );
            }

            $productId = (int) $product->get_id();

            /*
             * Identify vendor.
             */
            if (function_exists('dokan_get_vendor_by_product')) {
                $vendor = dokan_get_vendor_by_product($productId);

                $vendorId = (
                    is_object($vendor) &&
                    method_exists($vendor, 'get_id')
                )
                    ? (int) $vendor->get_id()
                    : 0;
            } else {
                $vendorId = (int) get_post_field(
                    'post_author',
                    $productId
                );
            }

            if ($vendorId <= 0) {
                throw new InvalidArgumentException(
                    sprintf(
                        'Could not identify the vendor for product #%d.',
                        $productId
                    )
                );
            }

            /*
             * Resolve the complete pickup profile.
             */
            $location = $this->pickupResolver->resolve(
                $productId,
                $vendorId
            );

            if (is_wp_error($location)) {
                throw new InvalidArgumentException(
                    $location->get_error_message()
                );
            }

            if (
                empty($location['sender']) ||
                empty($location['pickup_profile_key'])
            ) {
                throw new InvalidArgumentException(
                    sprintf(
                        'Complete pickup information is missing for product #%d.',
                        $productId
                    )
                );
            }

            /*
             * Product weight.
             * Preserve the existing 0.5 kg fallback.
             *
             * Convert WooCommerce store units into kg because
             * the splitter's weight limit is expressed in kg.
             */
            $rawWeight = (float) $product->get_weight();

            if ($rawWeight <= 0) {
                $weight = 0.5;
            } elseif (function_exists('wc_get_weight')) {
                $weight = (float) wc_get_weight($rawWeight, 'kg');
            } else {
                $weight = $rawWeight;
            }

            if ($weight <= 0) {
                throw new InvalidArgumentException(
                    sprintf(
                        'Invalid shipment weight for product #%d.',
                        $productId
                    )
                );
            }

            /*
             * Product dimensions in centimetres.
             */
            $rawLength = (float) $product->get_length();
            $rawWidth = (float) $product->get_width();
            $rawHeight = (float) $product->get_height();

            $length = $rawLength > 0 && function_exists('wc_get_dimension')
                ? (float) wc_get_dimension($rawLength, 'cm')
                : ($rawLength > 0 ? $rawLength : null);

            $width = $rawWidth > 0 && function_exists('wc_get_dimension')
                ? (float) wc_get_dimension($rawWidth, 'cm')
                : ($rawWidth > 0 ? $rawWidth : null);

            $height = $rawHeight > 0 && function_exists('wc_get_dimension')
                ? (float) wc_get_dimension($rawHeight, 'cm')
                : ($rawHeight > 0 ? $rawHeight : null);

            /*
             * Categories.
             */
            $categories = [];

            $terms = get_the_terms($productId, 'product_cat');

            if (!empty($terms) && !is_wp_error($terms)) {
                foreach ($terms as $term) {
                    $categories[] = strtolower($term->slug);
                }
            }

            /*
             * Store original order-line information.
             *
             * The line total is divided by quantity later so
             * split parcels receive only their allocated value.
             */
            $orderItemId = (int) $item->get_id();
            $lineTotal = (float) $item->get_total();

            $orderLineData[$orderItemId] = [
                'product_id' => $productId,
                'sku' => (string) $product->get_sku(),
                'goodsName' => (string) $product->get_name(),
                'goodsType' => 'IT01',
                'unit_value' => $lineTotal / $quantity,
                'currencyType' => $currency,
                'categories' => array_values(array_unique($categories)),
            ];

            /*
             * Input for shipment splitter.
             */
            $splitterItems[] = [
                'vendor_id' => $vendorId,
                'product_id' => $productId,
                'order_item_id' => $orderItemId,
                'parent_order_id' => (int) $order->get_id(),
                'sub_order_id' => 0,
                'pickup_state' => $location['state'],
                'pickup_city' => $location['city'],
                'pickup_zone' => $location['zone'],
                'pickup_source' => $location['source'],
                'pickup_profile_key' => $location['pickup_profile_key'],
                'sender' => $location['sender'],
                'unit_weight_kg' => $weight,
                'quantity' => $quantity,
                'length_cm' => $length,
                'width_cm' => $width,
                'height_cm' => $height,
            ];
        }

        if (empty($splitterItems)) {
            throw new InvalidArgumentException(
                'The order contains no valid shippable products.'
            );
        }

        /*
         * 4. Group and split into waybills.
         */
        $groups = $this->splitter->groupAndSplit($splitterItems);

        if (empty($groups)) {
            throw new InvalidArgumentException(
                'No shipment groups could be generated for this order.'
            );
        }

        /*
         * 5. Build one standardized shipment per waybill.
         */
        $shipments = [];

        foreach ($groups as $group) {
            if (
                empty($group['sender']) ||
                empty($group['pickup_profile_key']) ||
                empty($group['waybills'])
            ) {
                throw new InvalidArgumentException(
                    'A shipment group is missing its sender, pickup profile or waybill data.'
                );
            }

            foreach ($group['waybills'] as $waybill) {
                $shipmentItems = [];
                $categories = [];
                $totalWeight = 0.0;
                $totalValue = 0.0;

                foreach ($waybill['items'] as $allocatedItem) {
                    $orderItemId = (int) (
                        $allocatedItem['order_item_id'] ?? 0
                    );

                    if (
                        $orderItemId <= 0 ||
                        !isset($orderLineData[$orderItemId])
                    ) {
                        throw new InvalidArgumentException(
                            'A split shipment item could not be matched to its original WooCommerce order line.'
                        );
                    }

                    $line = $orderLineData[$orderItemId];
                    $allocatedQuantity = (int) $allocatedItem['quantity'];

                    if ($allocatedQuantity <= 0) {
                        throw new InvalidArgumentException(
                            'A split shipment contains an invalid item quantity.'
                        );
                    }

                    $dimensions = $allocatedItem['dimensions_cm'];

                    $allocatedValue = round(
                        $line['unit_value'] * $allocatedQuantity,
                        wc_get_price_decimals()
                    );

                    $shipmentItems[] = [
                        'vendor_id' => (int) $group['vendor_id'],
                        'order_item_id' => $orderItemId,
                        'product_id' => $line['product_id'],
                        'pickup_profile_key' => $group['pickup_profile_key'],
                        'sku' => $line['sku'],
                        'goodsName' => $line['goodsName'],
                        'goodsType' => $line['goodsType'],
                        'goodsQTY' => $allocatedQuantity,
                        'goodsWeight' => $allocatedItem['unit_weight_kg'],
                        'goodsLength' => $dimensions['length'],
                        'goodsWidth' => $dimensions['width'],
                        'goodsHigh' => $dimensions['height'],
                        'goodsValue' => round(
                            $line['unit_value'],
                            wc_get_price_decimals()
                        ),
                        'currencyType' => $line['currencyType'],
                        'unit' => 'pcs',
                        'battery' => 0,
                        'blInsure' => 0,
                    ];

                    $totalWeight += (float) $allocatedItem['weight_kg'];
                    $totalValue += $allocatedValue;

                    foreach ($line['categories'] as $category) {
                        $categories[] = $category;
                    }
                }

                if (empty($shipmentItems)) {
                    continue;
                }

                $shipments[] = [
                    'sender' => $group['sender'],
                    'vendor_id' => (int) $group['vendor_id'],
                    'pickup_profile_key' => $group['pickup_profile_key'],
                    'pickup_city' => $group['pickup_city'],
                    'pickup_state' => $group['pickup_state'],
                    'pickup_zone' => $group['pickup_zone'],
                    'pickup_source' => $group['pickup_source'],
                    'waybill_sequence' => (int) $waybill['sequence'],

                    'order_id' => (int) $order->get_id(),
                    'customer_order_no' => $order->get_order_number(),

                    'customer_name' => $customerName,
                    'customer_phone' => $customerPhone,
                    'customer_email' => $customerEmail,

                    'shipping_address' => $shippingAddress,
                    'shipping_city' => $shippingCity,
                    'shipping_state' => $shippingState,
                    'shipping_country' => $shippingCountry,

                    'items' => $shipmentItems,
                    'total_weight' => round($totalWeight, 6),
                    'total_value' => round(
                        $totalValue,
                        wc_get_price_decimals()
                    ),
                    'categories' => array_values(
                        array_unique($categories)
                    ),
                ];
            }
        }

        if (empty($shipments)) {
            throw new InvalidArgumentException(
                'No valid waybills could be generated for this order.'
            );
        }

        return $shipments;
    }
}
