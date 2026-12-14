
<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Builds shipment items from WooCommerce cart contents.
 *
 * Pickup information is resolved exclusively through
 * SefrelShop_Pickup_Location_Resolver.
 */
class SefrelShop_Shipment_Item_Builder
{
    private SefrelShop_Pickup_Location_Resolver $pickupResolver;

    public function __construct(
        ?SefrelShop_Pickup_Location_Resolver $pickupResolver = null
    ) {
        $this->pickupResolver = $pickupResolver
            ?? new SefrelShop_Pickup_Location_Resolver();
    }

    /**
     * Convert WooCommerce cart contents into shipment splitter inputs.
     *
     * Each item carries:
     * - Vendor identity
     * - Complete sender profile
     * - Pickup profile identity
     * - Pickup location and tariff zone
     * - Product weight, quantity and dimensions
     *
     * @return array|WP_Error
     */
    public function build(array $cartContents)
    {
        $items = [];

        foreach ($cartContents as $cartItem) {

            /*
             * ------------------------------------------------------
             * 1. Resolve product
             * ------------------------------------------------------
             */

            $productId = absint(
                $cartItem['product_id'] ?? 0
            );

            if (!$productId) {
                return new WP_Error(
                    'invalid_shipment_product',
                    'A cart item has no valid product ID.'
                );
            }

            /*
             * ------------------------------------------------------
             * 2. Identify vendor
             * ------------------------------------------------------
             */

            if (function_exists('dokan_get_vendor_by_product')) {

                $vendor = dokan_get_vendor_by_product(
                    $productId
                );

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
                return new WP_Error(
                    'shipment_vendor_missing',
                    sprintf(
                        'Could not identify the vendor for product %d.',
                        $productId
                    )
                );
            }

            /*
             * ------------------------------------------------------
             * 3. Resolve complete pickup profile
             * ------------------------------------------------------
             *
             * The resolver handles:
             * - Dokan Store Profile
             * - Product-specific overrides
             * - Sender validation
             * - Speedaf tariff zone
             */

            $location = $this->pickupResolver->resolve(
                $productId,
                $vendorId
            );

            if (is_wp_error($location)) {
                return $location;
            }

            if (
                empty($location['sender']) ||
                empty($location['pickup_profile_key'])
            ) {
                return new WP_Error(
                    'shipment_sender_profile_missing',
                    sprintf(
                        'The complete pickup profile could not be resolved for product %d.',
                        $productId
                    )
                );
            }

            $sender = $location['sender'];

            /*
             * ------------------------------------------------------
             * 4. Resolve WooCommerce product object
             * ------------------------------------------------------
             */

            $product = $cartItem['data'] ?? null;

            if (
                !is_object($product) ||
                !method_exists($product, 'get_weight')
            ) {
                return new WP_Error(
                    'shipment_product_weight_missing',
                    sprintf(
                        'Could not read the weight for product %d.',
                        $productId
                    )
                );
            }

            /*
             * ------------------------------------------------------
             * 5. Resolve weight and quantity
             * ------------------------------------------------------
             */

            $weight = (float) wc_get_weight(
                $product->get_weight(),
                'kg'
            );

            $quantity = absint(
                $cartItem['quantity'] ?? 0
            );

            if ($weight <= 0 || $quantity <= 0) {
                return new WP_Error(
                    'shipment_item_invalid',
                    sprintf(
                        'Product %d needs a positive weight and quantity.',
                        $productId
                    )
                );
            }

            /*
             * ------------------------------------------------------
             * 6. Resolve dimensions
             * ------------------------------------------------------
             */

            $length = (float) wc_get_dimension(
                $product->get_length(),
                'cm'
            );

            $width = (float) wc_get_dimension(
                $product->get_width(),
                'cm'
            );

            $height = (float) wc_get_dimension(
                $product->get_height(),
                'cm'
            );

            /*
             * ------------------------------------------------------
             * 7. Build shipment item
             * ------------------------------------------------------
             */

            $items[] = [

                'vendor_id' => $vendorId,

                'product_id' => $productId,

                /*
                 * Complete sender information.
                 */
                'sender' => $sender,

                /*
                 * Stable identity used by the shipment splitter.
                 */
                'pickup_profile_key' =>
                    $location['pickup_profile_key'],

                /*
                 * Pickup location and tariff zone.
                 */
                'pickup_city' => $location['city'],

                'pickup_state' => $location['state'],

                'pickup_zone' => $location['zone'],

                'pickup_source' => $location['source'],

                /*
                 * Product shipping information.
                 */
                'unit_weight_kg' => $weight,

                'quantity' => $quantity,

                'length_cm' => $length,

                'width_cm' => $width,

                'height_cm' => $height,

                /*
                 * Cart items are not yet attached to a completed
                 * WooCommerce order.
                 */
                'parent_order_id' => 0,

                'sub_order_id' => 0,

            ];
        }

        return $items;
    }
}
