
<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * SefrelShop Pickup Location Resolver
 *
 * Resolves the complete Speedaf sender profile for a product.
 *
 * Resolution priority:
 *
 * 1. Product-specific pickup details, where configured.
 * 2. Vendor's Dokan Store Profile for fields without overrides.
 *
 * Responsibilities:
 * - Resolve sender/store identity.
 * - Resolve sender phone and email.
 * - Resolve complete pickup address.
 * - Resolve pickup city, state and country.
 * - Validate required sender information.
 * - Resolve the Speedaf tariff zone.
 *
 * This class is the central source of truth for pickup information.
 */
class SefrelShop_Pickup_Location_Resolver
{
    /**
     * Existing product pickup metadata.
     */
    private const PRODUCT_META = [
        'name'    => '_sefrelshop_speedaf_pickup_name',
        'phone'   => '_sefrelshop_speedaf_pickup_phone',
        'email'   => '_sefrelshop_speedaf_pickup_email',
        'address' => '_sefrelshop_speedaf_pickup_address',
        'city'    => '_sefrelshop_speedaf_pickup_city',
        'state'   => '_sefrelshop_speedaf_pickup_state',
        'country' => '_sefrelshop_speedaf_pickup_country',
    ];

    /**
     * Resolve the complete pickup profile for a product.
     *
     * Product-level metadata overrides the corresponding
     * vendor Store Profile field.
     *
     * @param int $product_id WooCommerce product ID.
     * @param int $vendor_id  Dokan vendor user ID.
     *
     * @return array|WP_Error
     */
    public function resolve(int $product_id, int $vendor_id)
    {
        if ($product_id <= 0 || $vendor_id <= 0) {
            return new WP_Error(
                'invalid_pickup_reference',
                'A valid product ID and vendor ID are required.'
            );
        }

        /*
         * ----------------------------------------------------------
         * 1. Load vendor Dokan Store Profile
         * ----------------------------------------------------------
         */

        $settings = get_user_meta(
            $vendor_id,
            'dokan_profile_settings',
            true
        );

        if (!is_array($settings)) {
            $settings = [];
        }

        $address = (
            isset($settings['address']) &&
            is_array($settings['address'])
        )
            ? $settings['address']
            : [];

        $user = get_userdata($vendor_id);

        if (!$user) {
            return new WP_Error(
                'pickup_vendor_not_found',
                sprintf(
                    'Vendor account #%d could not be found.',
                    $vendor_id
                )
            );
        }

        /*
         * ----------------------------------------------------------
         * 2. Resolve vendor identity
         * ----------------------------------------------------------
         */

        $store_name = trim(
            (string) ($settings['store_name'] ?? '')
        );

        if (
            $store_name === '' &&
            function_exists('dokan_get_store_info')
        ) {
            $store_info = dokan_get_store_info($vendor_id);

            if (is_array($store_info)) {
                $store_name = trim(
                    (string) ($store_info['store_name'] ?? '')
                );
            }
        }

        if ($store_name === '') {
            $store_name = trim(
                (string) $user->display_name
            );
        }

        /*
         * ----------------------------------------------------------
         * 3. Build the default sender profile from Dokan
         * ----------------------------------------------------------
         */

        $street_1 = trim(
            (string) ($address['street_1'] ?? '')
        );

        $street_2 = trim(
            (string) ($address['street_2'] ?? '')
        );

        $full_address = trim(
            $street_1 . ' ' . $street_2
        );

        $profile = [
            'vendor_id' => $vendor_id,

            'name' => $store_name,

            'company_name' => trim(
                (string) ($settings['store_name'] ?? '')
            ) ?: $store_name,

            'phone' => trim(
                (string) ($settings['phone'] ?? '')
            ),

            'email' => trim(
                (string) $user->user_email
            ),

            'address' => $full_address,

            'city' => trim(
                (string) ($address['city'] ?? '')
            ),

            'state' => trim(
                (string) ($address['state'] ?? '')
            ),

            'country' => strtoupper(
                trim((string) ($address['country'] ?? 'NG'))
            ),
        ];

        /*
         * ----------------------------------------------------------
         * 4. Apply product-specific pickup overrides
         * ----------------------------------------------------------
         *
         * Each field is independently overridden.
         *
         * For example:
         * - Product pickup phone overrides vendor phone.
         * - Product pickup address overrides vendor address.
         * - Product pickup city/state override vendor location.
         *
         * Fields without overrides retain their vendor values.
         */

        $overridden_fields = [];

        foreach (self::PRODUCT_META as $field => $meta_key) {

            $override = trim(
                (string) get_post_meta(
                    $product_id,
                    $meta_key,
                    true
                )
            );

            if ($override === '') {
                continue;
            }

            if ($field === 'country') {
                $override = strtoupper($override);
            }

            $profile[$field] = $override;

            $overridden_fields[] = $field;
        }

        /*
         * ----------------------------------------------------------
         * 5. Validate required sender information
         * ----------------------------------------------------------
         */

        $required_fields = [
            'name',
            'phone',
            'email',
            'address',
            'city',
            'state',
            'country',
        ];

        foreach ($required_fields as $field) {

            if (
                !isset($profile[$field]) ||
                trim((string) $profile[$field]) === ''
            ) {
                return new WP_Error(
                    'pickup_profile_incomplete',
                    sprintf(
                        'Vendor #%d is missing sender %s. Complete the Dokan Store Profile or configure the product pickup override.',
                        $vendor_id,
                        $field
                    ),
                    [
                        'vendor_id' => $vendor_id,
                        'product_id' => $product_id,
                        'missing_field' => $field,
                    ]
                );
            }
        }

        /*
         * ----------------------------------------------------------
         * 6. Validate email address
         * ----------------------------------------------------------
         */

        if (!is_email($profile['email'])) {
            return new WP_Error(
                'pickup_email_invalid',
                sprintf(
                    'The pickup email address for vendor #%d is invalid.',
                    $vendor_id
                )
            );
        }

        /*
         * ----------------------------------------------------------
         * 7. Validate sender phone
         * ----------------------------------------------------------
         */

        $phone_digits = preg_replace(
            '/\D+/',
            '',
            $profile['phone']
        );

        if (strlen($phone_digits) < 7) {
            return new WP_Error(
                'pickup_phone_invalid',
                sprintf(
                    'The pickup phone number for vendor #%d is invalid.',
                    $vendor_id
                )
            );
        }

        /*
         * ----------------------------------------------------------
         * 8. Resolve Speedaf tariff zone
         * ----------------------------------------------------------
         */

        $zone = $this->resolveZone(
            $profile['city'],
            $profile['state']
        );

        if (is_wp_error($zone)) {
            return $zone;
        }

        /*
         * ----------------------------------------------------------
         * 9. Return normalized pickup profile
         * ----------------------------------------------------------
         */

        $source = empty($overridden_fields)
            ? 'vendor'
            : 'product';

        return [

            /*
             * Backward-compatible location fields.
             */
            'city' => $profile['city'],

            'state' => $profile['state'],

            'zone' => $zone,

            'source' => $source,

            'product_id' => $product_id,

            /*
             * Vendor identity.
             */
            'vendor_id' => $vendor_id,

            /*
             * Complete sender profile.
             *
             * This can be passed directly to the
             * Speedaf shipment sender payload.
             */
            'sender' => [

                'name' => $profile['name'],

                'company_name' => $profile['company_name'],

                'phone' => $profile['phone'],

                'email' => $profile['email'],

                'address' => $profile['address'],

                'city' => $profile['city'],

                'state' => $profile['state'],

                'country' => $profile['country'],

            ],

            /*
             * Fields overridden at product level.
             */
            'overridden_fields' => $overridden_fields,

            /*
             * Stable pickup identity.
             *
             * Used by the shipment splitter to prevent
             * different pickup profiles being combined.
             */
            'pickup_profile_key' => hash(
                'sha256',
                wp_json_encode([
                    $vendor_id,
                    $profile['name'],
                    $profile['company_name'],
                    $profile['phone'],
                    $profile['email'],
                    $profile['address'],
                    $profile['city'],
                    $profile['state'],
                    $profile['country'],
                ])
            ),

        ];
    }

    /**
     * Resolve pickup location against the existing
     * Speedaf zone resolver.
     *
     * @return mixed|WP_Error
     */
    private function resolveZone(
        string $city,
        string $state
    ) {
        if (!class_exists('SpeedafZoneResolver')) {
            return new WP_Error(
                'zone_resolver_unavailable',
                'The Speedaf zone resolver is unavailable.'
            );
        }

        $zones = new SpeedafZoneResolver();

        $zone = $zones->resolveLocation(
            $city,
            $state
        );

        if ($zone === null || $zone === false || $zone === '') {
            return new WP_Error(
                'unresolved_pickup_location',
                sprintf(
                    'Pickup location "%s, %s" could not be mapped to a Speedaf tariff zone.',
                    $city,
                    $state
                )
            );
        }

        return $zone;
    }
}
