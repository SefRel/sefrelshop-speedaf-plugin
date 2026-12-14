
<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Groups products by vendor and pickup profile and splits shipments
 * into waybills weighing no more than 10 kg.
 */
class SefrelShop_Shipment_Splitter
{
    private const MAX_WAYBILL_WEIGHT_KG = 10.0;
    private const MAX_PARCEL_DIMENSION_CM = 30.0;

    /**
     * Group items by vendor and pickup profile.
     *
     * @throws InvalidArgumentException
     */
    public function groupAndSplit(array $items): array
    {
        if (empty($items)) {
            throw new InvalidArgumentException(
                'At least one shipment item is required.'
            );
        }

        $groups = [];

        foreach ($items as $item) {
            $item = $this->validateItem($item);

            $state = $this->normalizeLocation($item['pickup_state']);
            $city = $this->normalizeLocation($item['pickup_city']);

            $profileKey = isset($item['pickup_profile_key'])
                ? trim((string) $item['pickup_profile_key'])
                : '';

            if ($profileKey === '') {
                $profileKey = hash('sha256', implode('|', [
                    (string) $item['vendor_id'],
                    $state,
                    $city,
                ]));
            }

            $groupKey = (int) $item['vendor_id'] . '|' . $profileKey;

            if (!isset($groups[$groupKey])) {
                $groups[$groupKey] = [
                    'vendor_id' => (int) $item['vendor_id'],
                    'pickup_state' => $state,
                    'pickup_city' => $city,
                    'pickup_zone' => $item['pickup_zone'],
                    'pickup_source' => $item['pickup_source'],
                    'pickup_profile_key' => $profileKey,
                    'sender' => $item['sender'] ?? null,
                    'items' => [],
                ];
            } else {
                // A profile key must represent one consistent pickup
                // location and routing configuration.
                if (
                    $groups[$groupKey]['pickup_state'] !== $state ||
                    $groups[$groupKey]['pickup_city'] !== $city ||
                    $groups[$groupKey]['pickup_zone'] !== $item['pickup_zone']
                ) {
                    throw new InvalidArgumentException(
                        'Conflicting pickup details were found for the same pickup profile.'
                    );
                }

                if (
                    $groups[$groupKey]['pickup_source'] !== $item['pickup_source']
                ) {
                    $groups[$groupKey]['pickup_source'] = 'mixed';
                }
            }

            $groups[$groupKey]['items'][] = $item;
        }

        $result = [];

        foreach ($groups as $group) {
            $result[] = [
                'vendor_id' => $group['vendor_id'],
                'pickup_state' => $group['pickup_state'],
                'pickup_city' => $group['pickup_city'],
                'pickup_zone' => $group['pickup_zone'],
                'pickup_source' => $group['pickup_source'],
                'pickup_profile_key' => $group['pickup_profile_key'],
                'sender' => $group['sender'],
                'waybills' => $this->splitGroupItems($group['items']),
            ];
        }

        return $result;
    }

    /**
     * Validate and normalize one shipment item.
     */
    private function validateItem(array $item): array
    {
        $required = [
            'vendor_id',
            'product_id',
            'pickup_state',
            'pickup_city',
            'unit_weight_kg',
            'quantity',
        ];

        foreach ($required as $field) {
            if (!array_key_exists($field, $item)) {
                throw new InvalidArgumentException(
                    "Missing shipment item field: {$field}"
                );
            }
        }

        if (
            !is_numeric($item['vendor_id']) ||
            (int) $item['vendor_id'] <= 0 ||
            !is_numeric($item['product_id']) ||
            (int) $item['product_id'] <= 0
        ) {
            throw new InvalidArgumentException(
                'Vendor ID and product ID must be positive integers.'
            );
        }

        $state = trim((string) $item['pickup_state']);
        $city = trim((string) $item['pickup_city']);

        if ($state === '' || $city === '') {
            throw new InvalidArgumentException(
                'Pickup state and city are required.'
            );
        }

        if (
            !is_numeric($item['unit_weight_kg']) ||
            !is_finite((float) $item['unit_weight_kg']) ||
            (float) $item['unit_weight_kg'] <= 0
        ) {
            throw new InvalidArgumentException(
                'Each product must have a valid positive unit weight in kg.'
            );
        }

        if (
            filter_var($item['quantity'], FILTER_VALIDATE_INT) === false ||
            (int) $item['quantity'] < 1
        ) {
            throw new InvalidArgumentException(
                'Product quantity must be a positive integer.'
            );
        }

        $item['vendor_id'] = (int) $item['vendor_id'];
        $item['product_id'] = (int) $item['product_id'];
        $item['unit_weight_kg'] = (float) $item['unit_weight_kg'];
        $item['quantity'] = (int) $item['quantity'];

        // Preserve routing metadata.
        $item['pickup_zone'] = isset($item['pickup_zone'])
            ? trim((string) $item['pickup_zone'])
            : '';

        $item['pickup_source'] = isset($item['pickup_source'])
            ? trim((string) $item['pickup_source'])
            : '';

        // Optional original WooCommerce order line ID.
        if (isset($item['order_item_id'])) {
            if (
                !is_numeric($item['order_item_id']) ||
                (int) $item['order_item_id'] <= 0
            ) {
                throw new InvalidArgumentException(
                    'Invalid order_item_id.'
                );
            }

            $item['order_item_id'] = (int) $item['order_item_id'];
        }

        foreach (['parent_order_id', 'sub_order_id'] as $orderField) {
            if (
                isset($item[$orderField]) &&
                (
                    !is_numeric($item[$orderField]) ||
                    (int) $item[$orderField] < 0
                )
            ) {
                throw new InvalidArgumentException(
                    "Invalid {$orderField}."
                );
            }

            if (isset($item[$orderField])) {
                $item[$orderField] = (int) $item[$orderField];
            }
        }

        if ($item['unit_weight_kg'] > self::MAX_WAYBILL_WEIGHT_KG) {
            throw new InvalidArgumentException(
                'A single product unit exceeds the 10 kg waybill limit.'
            );
        }

        foreach (['length_cm', 'width_cm', 'height_cm'] as $dimension) {
            if (!array_key_exists($dimension, $item)) {
                $item[$dimension] = null;
            }

            $value = $item[$dimension];

            if (
                $value === null ||
                $value === '' ||
                $value === 0 ||
                $value === 0.0
            ) {
                $item[$dimension] = null;
                continue;
            }

            if (
                !is_numeric($value) ||
                !is_finite((float) $value) ||
                (float) $value <= 0 ||
                (float) $value > self::MAX_PARCEL_DIMENSION_CM
            ) {
                throw new InvalidArgumentException(
                    "Invalid or oversized product dimension: {$dimension}."
                );
            }

            $item[$dimension] = (float) $value;
        }

        return $item;
    }

    /**
     * Split a pickup-profile group into sequential waybills.
     */
    private function splitGroupItems(array $items): array
    {
        $waybills = [];
        $current = $this->newWaybill(1);

        foreach ($items as $item) {
            $remainingQuantity = $item['quantity'];

            while ($remainingQuantity > 0) {
                $remainingCapacity = round(
                    self::MAX_WAYBILL_WEIGHT_KG - $current['weight_kg'],
                    6
                );

                if ($remainingCapacity <= 0) {
                    $waybills[] = $current;
                    $current = $this->newWaybill(count($waybills) + 1);
                    continue;
                }

                $unitsThatFit = (int) floor(
                    ($remainingCapacity + 1e-9) / $item['unit_weight_kg']
                );

                if ($unitsThatFit < 1) {
                    $waybills[] = $current;
                    $current = $this->newWaybill(count($waybills) + 1);
                    continue;
                }

                $allocatedQuantity = min(
                    $remainingQuantity,
                    $unitsThatFit
                );

                $allocatedWeight = round(
                    $allocatedQuantity * $item['unit_weight_kg'],
                    6
                );

                $allocatedItem = [
                    'vendor_id' => $item['vendor_id'],
                    'product_id' => $item['product_id'],
                    'parent_order_id' => $item['parent_order_id'] ?? null,
                    'sub_order_id' => $item['sub_order_id'] ?? null,
                    'quantity' => $allocatedQuantity,
                    'unit_weight_kg' => $item['unit_weight_kg'],
                    'weight_kg' => $allocatedWeight,
                    'dimensions_cm' => [
                        'length' => $item['length_cm'],
                        'width' => $item['width_cm'],
                        'height' => $item['height_cm'],
                    ],
                ];

                if (isset($item['order_item_id'])) {
                    $allocatedItem['order_item_id'] = $item['order_item_id'];
                }

                $current['items'][] = $allocatedItem;

                $current['weight_kg'] = round(
                    $current['weight_kg'] + $allocatedWeight,
                    6
                );

                $remainingQuantity -= $allocatedQuantity;
            }
        }

        if (!empty($current['items'])) {
            $waybills[] = $current;
        }

        return $waybills;
    }

    private function newWaybill(int $sequence): array
    {
        return [
            'sequence' => $sequence,
            'weight_kg' => 0.0,
            'items' => [],
        ];
    }

    private function normalizeLocation(string $location): string
    {
        $location = strtolower(trim($location));
        $location = preg_replace('/\s+/', ' ', $location);

        return $location;
    }
}
