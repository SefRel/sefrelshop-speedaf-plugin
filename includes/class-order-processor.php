
<?php

class OrderProcessor
{
    private OrderBuilder $builder;

    private ShippingRouter $router;

    private const SHIPMENTS_META = '_speedaf_shipments';
    private const LOCK_META = '_speedaf_processing_lock';

    public function __construct(
        OrderBuilder $builder,
        ShippingRouter $router
    ) {
        $this->builder = $builder;
        $this->router = $router;
    }

    /**
     * Process all shipments belonging to one WooCommerce order.
     */
    public function process(array $data): array
    {
        /*
         * 1. Build shipment collection.
         */
        try {
            if (!method_exists($this->builder, 'buildShipments')) {
                throw new RuntimeException(
                    'OrderBuilder does not support multi-shipment processing.'
                );
            }

            $shipments = $this->builder->buildShipments($data);
        } catch (Throwable $e) {
            return $this->handleFailure(
                $data,
                'shipment_build_failed',
                $e->getMessage()
            );
        }

        if (empty($shipments)) {
            return $this->handleFailure(
                $data,
                'empty_shipment_collection',
                'No shipments were generated for this order.'
            );
        }

        $orderId = absint($shipments[0]['order_id'] ?? 0);

        if (!$orderId) {
            return [
                'success' => false,
                'message' => 'WooCommerce order ID is missing.',
            ];
        }

        $order = wc_get_order($orderId);

        if (!$order) {
            return [
                'success' => false,
                'message' => 'WooCommerce order could not be loaded.',
            ];
        }

        /*
         * 2. Protect against concurrent processing.
         *
         * add_post_meta with unique=true provides an atomic lock
         * for this order.
         */
        $lockToken = function_exists('wp_generate_uuid4')
            ? wp_generate_uuid4()
            : uniqid('speedaf_', true);

        $lockValue = [
            'token' => $lockToken,
            'created_at' => time(),
        ];

        $existingLock = $order->get_meta(self::LOCK_META, true);

        if (!empty($existingLock)) {
            $lockAge = time() - (int) (
                $existingLock['created_at'] ?? time()
            );

            if ($lockAge < 900) {
                return [
                    'success' => false,
                    'status' => 'processing',
                    'message' => 'This order is already being processed.',
                ];
            }

            // Recover an expired lock.
            $order->delete_meta_data(self::LOCK_META);
            $order->save();
        }

        $lockAcquired = add_post_meta(
            $orderId,
            self::LOCK_META,
            $lockValue,
            true
        );

        if (!$lockAcquired) {
            return [
                'success' => false,
                'status' => 'processing',
                'message' => 'Another process is handling this order.',
            ];
        }

        try {
            return $this->processShipments($order, $shipments);
        } finally {
            /*
             * Remove only the lock owned by this process.
             */
            $currentLock = get_post_meta(
                $orderId,
                self::LOCK_META,
                true
            );

            if (
                is_array($currentLock) &&
                ($currentLock['token'] ?? '') === $lockToken
            ) {
                delete_post_meta($orderId, self::LOCK_META);
            }
        }
    }

    /**
     * Process each generated shipment independently.
     */
    private function processShipments(
        WC_Order $order,
        array $shipments
    ): array {
        /*
         * Backward compatibility:
         * An existing legacy waybill must never be recreated.
         */
        $legacyBillCode = $order->get_meta(
            '_speedaf_bill_code',
            true
        );

        $records = $order->get_meta(
            self::SHIPMENTS_META,
            true
        );

        if (!is_array($records)) {
            $records = [];
        }

        if (!empty($legacyBillCode) && empty($records)) {
            return [
                'success' => true,
                'duplicate' => true,
                'billCode' => $legacyBillCode,
                'message' => 'An existing legacy Speedaf shipment was found. No new booking was created.',
            ];
        }

        $results = [];
        $newBillCodes = [];
        $hasFailure = false;
        $hasUncertain = false;

        foreach ($shipments as $shipment) {
            $shipmentKey = $this->getShipmentKey($shipment);

            if (isset($records[$shipmentKey])) {
                $record = $records[$shipmentKey];

                /*
                 * Already successfully booked.
                 * Do not create another waybill.
                 */
                if (!empty($record['bill_code'])) {
                    $tracking = $this->ensureTracking(
                        $order,
                        $record,
                        $shipmentKey
                    );

                    $records[$shipmentKey] = $record;

                    $results[] = [
                        'success' => true,
                        'duplicate' => true,
                        'billCode' => $record['bill_code'],
                        'tracking' => $tracking,
                        'shipment_key' => $shipmentKey,
                    ];

                    continue;
                }

                /*
                 * A booking may have reached Speedaf but the
                 * response may have been lost.
                 *
                 * Never automatically retry an uncertain booking.
                 */
                if (
                    in_array(
                        $record['status'] ?? '',
                        ['booking', 'reconciliation_required'],
                        true
                    )
                ) {
                    $hasUncertain = true;

                    $results[] = [
                        'success' => false,
                        'status' => 'reconciliation_required',
                        'shipment_key' => $shipmentKey,
                        'message' => 'Previous booking outcome is uncertain. Manual reconciliation is required.',
                    ];

                    continue;
                }
            }

            /*
             * Route this individual shipment.
             */
            try {
                $provider = $this->router->route($shipment);
            } catch (Throwable $e) {
                $hasFailure = true;

                $records[$shipmentKey] = [
                    'status' => 'failed',
                    'error' => $e->getMessage(),
                    'updated_at' => current_time('mysql'),
                ];

                $this->saveShipmentRecords($order, $records);

                $results[] = [
                    'success' => false,
                    'status' => 'provider_routing_failed',
                    'shipment_key' => $shipmentKey,
                    'message' => $e->getMessage(),
                ];

                continue;
            }

            if (!$provider) {
                $hasFailure = true;

                $records[$shipmentKey] = [
                    'status' => 'failed',
                    'error' => 'No supported shipping provider.',
                    'updated_at' => current_time('mysql'),
                ];

                $this->saveShipmentRecords($order, $records);

                $results[] = [
                    'success' => false,
                    'status' => 'no_shipping_provider',
                    'shipment_key' => $shipmentKey,
                    'message' => 'No shipping provider is available for this shipment.',
                ];

                continue;
            }

            if (!method_exists($provider, 'createOrder')) {
                $hasFailure = true;

                $records[$shipmentKey] = [
                    'status' => 'failed',
                    'error' => 'Provider cannot create orders.',
                    'updated_at' => current_time('mysql'),
                ];

                $this->saveShipmentRecords($order, $records);

                $results[] = [
                    'success' => false,
                    'status' => 'provider_cannot_create_order',
                    'shipment_key' => $shipmentKey,
                    'message' => 'Selected provider cannot create orders.',
                ];

                continue;
            }

            /*
             * Generate a unique and stable reference for this
             * specific waybill. Speedaf documents a 50-character
             * maximum for customOrderNo.
             */
            $customOrderNo = $this->generateCustomOrderNo(
                $order,
                $shipmentKey
            );

            $shipment['customer_order_no'] = $customOrderNo;

            /*
             * Persist the booking state BEFORE contacting Speedaf.
             */
            $records[$shipmentKey] = [
                'status' => 'booking',
                'custom_order_no' => $customOrderNo,
                'vendor_id' => (int) ($shipment['vendor_id'] ?? 0),
                'pickup_profile_key' => $shipment['pickup_profile_key'] ?? '',
                'waybill_sequence' => (int) ($shipment['waybill_sequence'] ?? 0),
                'provider' => $provider->getName(),
                'bill_code' => '',
                'tracking_status' => 'not_subscribed',
                'shipment' => $shipment,
                'created_at' => current_time('mysql'),
                'updated_at' => current_time('mysql'),
            ];

            $this->saveShipmentRecords($order, $records);

            /*
             * Submit booking request.
             */
            try {
                $apiResult = $provider->createOrder($shipment);
            } catch (Throwable $e) {
                /*
                 * A thrown exception may represent a timeout after
                 * Speedaf has already created the shipment.
                 */
                $records[$shipmentKey]['status'] =
                    'reconciliation_required';

                $records[$shipmentKey]['error'] = $e->getMessage();

                $records[$shipmentKey]['updated_at'] =
                    current_time('mysql');

                $this->saveShipmentRecords($order, $records);

                $hasUncertain = true;

                $this->addOrderNote(
                    $order,
                    sprintf(
                        'Speedaf booking outcome is uncertain for reference %s. Manual reconciliation is required. Error: %s',
                        $customOrderNo,
                        $e->getMessage()
                    )
                );

                $results[] = [
                    'success' => false,
                    'status' => 'reconciliation_required',
                    'shipment_key' => $shipmentKey,
                    'customOrderNo' => $customOrderNo,
                    'message' => $e->getMessage(),
                ];

                continue;
            }

            /*
             * Explicit API rejection.
             */
            if (
                !is_array($apiResult) ||
                empty($apiResult['success'])
            ) {
                $errorMessage = 'Speedaf rejected the shipment request.';

                if (
                    is_array($apiResult) &&
                    !empty($apiResult['error'])
                ) {
                    $errorMessage .= ' ' .
                        (is_string($apiResult['error'])
                            ? $apiResult['error']
                            : wp_json_encode($apiResult['error']));
                }

                $records[$shipmentKey]['status'] = 'failed';
                $records[$shipmentKey]['error'] = $errorMessage;
                $records[$shipmentKey]['updated_at'] =
                    current_time('mysql');

                $this->saveShipmentRecords($order, $records);

                $hasFailure = true;

                $results[] = [
                    'success' => false,
                    'status' => 'speedaf_api_rejected',
                    'shipment_key' => $shipmentKey,
                    'customOrderNo' => $customOrderNo,
                    'message' => $errorMessage,
                    'result' => $apiResult,
                ];

                continue;
            }

            /*
             * Decode response data.
             */
            $decodedData = $apiResult['decoded']['data'] ?? null;

            if (is_string($decodedData)) {
                $decodedData = json_decode($decodedData, true);
            }

            if (!is_array($decodedData)) {
                $decodedData = [];
            }

            $billCode = sanitize_text_field(
                $decodedData['billCode'] ?? ''
            );

            $returnedOrderNo = sanitize_text_field(
                $decodedData['customerOrderNo'] ?? ''
            );

            /*
             * A successful response without a waybill is ambiguous.
             * Do not submit again automatically.
             */
            if ($billCode === '') {
                $records[$shipmentKey]['status'] =
                    'reconciliation_required';

                $records[$shipmentKey]['error'] =
                    'Speedaf reported success but did not return a bill code.';

                $records[$shipmentKey]['updated_at'] =
                    current_time('mysql');

                $this->saveShipmentRecords($order, $records);

                $hasUncertain = true;

                $results[] = [
                    'success' => false,
                    'status' => 'reconciliation_required',
                    'shipment_key' => $shipmentKey,
                    'customOrderNo' => $customOrderNo,
                    'message' => 'Speedaf reported success without returning a waybill number.',
                ];

                continue;
            }

            /*
             * Save successful booking immediately.
             */
            $records[$shipmentKey]['status'] = 'created';
            $records[$shipmentKey]['bill_code'] = $billCode;
            $records[$shipmentKey]['customer_order_no'] =
                $returnedOrderNo ?: $customOrderNo;

            $records[$shipmentKey]['tracking_status'] =
                'not_subscribed';

            $records[$shipmentKey]['updated_at'] =
                current_time('mysql');

            $this->saveShipmentRecords($order, $records);

            $newBillCodes[] = $billCode;

            $this->addOrderNote(
                $order,
                sprintf(
                    'Speedaf shipment created. Vendor ID: %d. Waybill: %s. Reference: %s.',
                    (int) ($shipment['vendor_id'] ?? 0),
                    $billCode,
                    $customOrderNo
                )
            );

            /*
             * Subscribe this waybill to tracking.
             */
            $tracking = $this->ensureTracking(
                $order,
                $records[$shipmentKey],
                $shipmentKey
            );

            $records = $order->get_meta(self::SHIPMENTS_META, true);

            if (!is_array($records)) {
                $records = [];
            }

            $results[] = [
                'success' => true,
                'duplicate' => false,
                'provider' => $provider->getName(),
                'billCode' => $billCode,
                'customerOrderNo' => $customOrderNo,
                'tracking' => $tracking,
                'shipment_key' => $shipmentKey,
            ];
        }

        /*
         * Save final order-level state.
         */
        $successfulCodes = [];

        foreach ($records as $record) {
            if (!empty($record['bill_code'])) {
                $successfulCodes[] = $record['bill_code'];
            }
        }

        $successfulCodes = array_values(array_unique($successfulCodes));

        if ($hasUncertain) {
            $finalStatus = 'reconciliation_required';
        } elseif ($hasFailure && !empty($successfulCodes)) {
            $finalStatus = 'partial';
        } elseif ($hasFailure) {
            $finalStatus = 'action_required';
        } else {
            $finalStatus = 'created';
        }

        $order->update_meta_data('_speedaf_status', $finalStatus);

        $order->update_meta_data(
            '_speedaf_bill_codes',
            $successfulCodes
        );

        /*
         * Maintain legacy single-waybill metadata when exactly
         * one shipment exists.
         */
        if (count($successfulCodes) === 1) {
            $order->update_meta_data(
                '_speedaf_bill_code',
                $successfulCodes[0]
            );
        }

        $order->update_meta_data(
            '_speedaf_created_at',
            current_time('mysql')
        );

        $order->save();

        /*
         * Preserve the existing customer notification hook.
         *
         * Fire it once per WooCommerce order, not once per waybill,
         * to avoid duplicate customer emails from existing listeners.
         */
        if (
            !empty($newBillCodes) &&
            !$order->get_meta('_speedaf_created_notification_sent', true)
        ) {
            do_action(
                'sefrelshop_speedaf_shipment_created',
                $order,
                $newBillCodes[0]
            );

            $order->update_meta_data(
                '_speedaf_created_notification_sent',
                'yes'
            );

            $order->save();
        }

        /*
         * New aggregate event for integrations that need the
         * complete collection of waybills.
         */
        if (!empty($newBillCodes)) {
            do_action(
                'sefrelshop_speedaf_shipments_created',
                $order,
                $newBillCodes
            );
        }

        $allSuccessful = !$hasFailure && !$hasUncertain;

        return [
            'success' => $allSuccessful,
            'status' => $finalStatus,
            'order_id' => $order->get_id(),
            'total_shipments' => count($shipments),
            'successful_shipments' => count($successfulCodes),
            'billCodes' => $successfulCodes,
            'shipments' => $results,
            'message' => $allSuccessful
                ? 'All Speedaf shipments have been processed.'
                : 'Some shipments require attention or reconciliation.',
        ];
    }

    /**
     * Generate a deterministic key for one shipment.
     */
    private function getShipmentKey(array $shipment): string
    {
        $itemIdentity = [];

        foreach ($shipment['items'] ?? [] as $item) {
            $itemIdentity[] = [
                'order_item_id' => (int) ($item['order_item_id'] ?? 0),
                'product_id' => (int) ($item['product_id'] ?? 0),
                'quantity' => (int) ($item['goodsQTY'] ?? 0),
            ];
        }

        $identity = [
            'order_id' => (int) ($shipment['order_id'] ?? 0),
            'vendor_id' => (int) ($shipment['vendor_id'] ?? 0),
            'pickup_profile_key' => (string) (
                $shipment['pickup_profile_key'] ?? ''
            ),
            'sequence' => (int) ($shipment['waybill_sequence'] ?? 0),
            'items' => $itemIdentity,
        ];

        return hash('sha256', wp_json_encode($identity));
    }

    /**
     * Generate a Speedaf customOrderNo within the documented
     * 50-character limit.
     */
    private function generateCustomOrderNo(
        WC_Order $order,
        string $shipmentKey
    ): string {
        $orderId = (string) $order->get_id();
        $hash = strtoupper(substr($shipmentKey, 0, 16));

        $reference = 'SF' . $orderId . '-' . $hash;

        return substr($reference, 0, 50);
    }

    /**
     * Save shipment records.
     */
    private function saveShipmentRecords(
        WC_Order $order,
        array $records
    ): void {
        $order->update_meta_data(self::SHIPMENTS_META, $records);
        $order->save();
    }

    /**
     * Subscribe one waybill to tracking.
     */
    private function ensureTracking(
        WC_Order $order,
        array $record,
        string $shipmentKey
    ): array {
        $billCode = $record['bill_code'] ?? '';

        if ($billCode === '') {
            return [
                'success' => false,
                'status' => 'missing_bill_code',
            ];
        }

        $records = $order->get_meta(self::SHIPMENTS_META, true);

        if (!is_array($records)) {
            $records = [];
        }

        $current = $records[$shipmentKey] ?? $record;

        if (($current['tracking_status'] ?? '') === 'subscribed') {
            return [
                'success' => true,
                'status' => 'subscribed',
                'billCode' => $billCode,
            ];
        }

        try {
            $provider = $this->router->route($current['shipment'] ?? []);

            if (
                !$provider ||
                !method_exists($provider, 'subscribeTracking')
            ) {
                throw new RuntimeException(
                    'Tracking subscription is not supported by the provider.'
                );
            }

            $result = $provider->subscribeTracking($billCode);
        } catch (Throwable $e) {
            $current['tracking_status'] = 'failed';
            $current['tracking_error'] = $e->getMessage();

            $records[$shipmentKey] = $current;
            $this->saveShipmentRecords($order, $records);

            $order->add_order_note(
                sprintf(
                    'Speedaf tracking subscription requires attention. Waybill: %s. Error: %s',
                    $billCode,
                    $e->getMessage()
                )
            );

            return [
                'success' => false,
                'status' => 'failed',
                'message' => $e->getMessage(),
            ];
        }

        if (!is_array($result) || empty($result['success'])) {
            $errorMessage = 'Speedaf tracking subscription failed.';

            if (!empty($result['error'])) {
                $errorMessage .= ' ' .
                    (is_string($result['error'])
                        ? $result['error']
                        : wp_json_encode($result['error']));
            }

            $current['tracking_status'] = 'failed';
            $current['tracking_error'] = $errorMessage;

            $records[$shipmentKey] = $current;
            $this->saveShipmentRecords($order, $records);

            $order->add_order_note(
                sprintf(
                    'Speedaf tracking subscription failed. Waybill: %s. %s',
                    $billCode,
                    $errorMessage
                )
            );

            return [
                'success' => false,
                'status' => 'failed',
                'message' => $errorMessage,
                'result' => $result,
            ];
        }

        $current['tracking_status'] = 'subscribed';
        $current['tracking_subscribed_at'] = current_time('mysql');
        unset($current['tracking_error']);

        $records[$shipmentKey] = $current;
        $this->saveShipmentRecords($order, $records);

        $order->add_order_note(
            sprintf(
                'Speedaf tracking subscription successful. Waybill: %s.',
                $billCode
            )
        );

        return [
            'success' => true,
            'status' => 'subscribed',
            'billCode' => $billCode,
            'result' => $result,
        ];
    }

    /**
     * Add an order note safely.
     */
    private function addOrderNote(
        WC_Order $order,
        string $message
    ): void {
        $order->add_order_note($message);
    }

    /**
     * Handle order-level failure.
     */
    private function handleFailure(
        array $data,
        string $errorCode,
        string $errorMessage,
        ?WC_Order $order = null,
        $result = null
    ): array {
        if (!$order && !empty($data['wc_order'])) {
            if ($data['wc_order'] instanceof WC_Order) {
                $order = $data['wc_order'];
            }
        }

        if ($order) {
            $order->update_meta_data(
                '_speedaf_status',
                'action_required'
            );

            $order->update_meta_data(
                '_speedaf_error_code',
                sanitize_text_field($errorCode)
            );

            $order->update_meta_data(
                '_speedaf_error_message',
                sanitize_textarea_field($errorMessage)
            );

            $order->update_meta_data(
                '_speedaf_last_attempt',
                current_time('mysql')
            );

            $order->save();

            $order->add_order_note(
                sprintf(
                    'Speedaf shipment requires attention. [%s] %s',
                    $errorCode,
                    $errorMessage
                )
            );

            $this->sendFailureNotification(
                $order,
                $errorCode,
                $errorMessage
            );
        }

        return [
            'success' => false,
            'status' => 'action_required',
            'error_code' => $errorCode,
            'message' => $errorMessage,
            'result' => $result,
        ];
    }

    /**
     * Notify store administrator about a logistics failure.
     */
    private function sendFailureNotification(
        WC_Order $order,
        string $errorCode,
        string $errorMessage
    ): void {
        $adminEmail = get_option('admin_email');

        if (empty($adminEmail)) {
            return;
        }

        $orderId = $order->get_id();

        $customerName = $order->get_formatted_billing_full_name();

        $subject = sprintf(
            '[SefrelShop] Shipping Action Required — Order #%s',
            $orderId
        );

        $message = sprintf(
            "A SefrelShop order requires logistics attention.\n\n" .
            "Order: #%s\n" .
            "Customer: %s\n" .
            "Error Code: %s\n" .
            "Reason: %s\n\n" .
            "Please review the order and resolve the issue before shipment creation.",
            $orderId,
            $customerName ?: 'N/A',
            $errorCode,
            $errorMessage
        );

        wp_mail(
            $adminEmail,
            $subject,
            $message
        );
    }
}
