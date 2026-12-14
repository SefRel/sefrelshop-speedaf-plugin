<?php

class SpeedafProvider implements ShippingProvider
{
    private SpeedafApi $api;

    private SpeedafConfig $config;

    public function __construct(
        SpeedafApi $api,
        SpeedafConfig $config
    ) {
        $this->api = $api;
        $this->config = $config;
    }

    /**
     * Provider name.
     */
    public function getName(): string
    {
        return 'Speedaf';
    }

    /**
 * Determine whether Speedaf
 * supports this shipment.
 */
public function supports(array $shipment): bool
{
    /**
     * Categories not supported
     * by Speedaf.
     *
     * We will move this to the
     * database/settings later.
     */
    $blockedCategories = [

        'food-beverages',
        'food',
        'beverages',
        'fresh-food',
        'perishable',
        'frozen-food'

    ];

    if (empty($shipment['categories'])) {
        return true;
    }

    foreach ($shipment['categories'] as $category) {

        if (
            in_array(
                strtolower($category),
                $blockedCategories,
                true
            )
        ) {
            return false;
        }

    }

    return true;
}



    /**
     * Create an order with Speedaf.
    */
    public function createOrder(array $order)
    {
    return $this->createShipment($order);
    }

    /**
     * Create a shipment in Speedaf.
     */
    public function createShipment(array $shipment): array
    {
        $payload = $this->buildPayload($shipment);

        return $this->api->post(
            "/open-api/express/order/createOrder",
            $payload
        );
    }

    /**

* Subscribe a Speedaf shipment to tracking updates.
*
* Speedaf will send future tracking events
* to our callback URL.
  */
  public function subscribeTracking(string $mailNo): array
  {
  if (empty($mailNo)) {
  return [
  'success' => false,
  'status' => 'missing_mail_no',
  'error' => 'Speedaf mail number is required for tracking subscription.'
  ];
  }

  $mailNo = function_exists('sanitize_text_field')
      ? sanitize_text_field($mailNo)
      : trim(preg_replace('/[\r\n\t]+/', ' ', strip_tags($mailNo)));

  $notifyUrl = function_exists('rest_url')
      ? rest_url('sefrelshop/v1/speedaf/tracking')
      : '';

  return $this->api->post(
  '/open-api/express/track/subscribe',
  [
  'mailNo' => $mailNo,
  'customerCode' => $this->config->get('customerCode'),
  'notifyUrl' => filter_var($notifyUrl, FILTER_VALIDATE_URL) ? $notifyUrl : ''
  ]
  );
  }


    /**
     * Track shipment.
     */
    public function track(array $trackingData): array
    {
        return $this->api->post(
            "/open-api/express/track/customer/order/query",
            $trackingData
        );
    }

    /**
     * Calculate shipping rate.
     */
    public function calculateRate(array $package): array
    {
        return $this->api->post(
            "/open-api/express/pricing/calculatePrice",
            $package
        );
    }

    /**
     * Cancel shipment.
     */
    public function cancel(string $shipmentId): array
    {
        return $this->api->post(
            "/open-api/express/order/cancelOrder",
            [
                'shipmentId' => $shipmentId
            ]
        );
    }

    /**
     * Convert our standard shipment
     * into Speedaf format.
     */
    private function buildPayload(array $shipment): array
    {
        return [

            'customerCode' => $this->config->get('customerCode'),

            'customOrderNo' => $shipment['customer_order_no'],

            'acceptName' => $shipment['customer_name'],

            'acceptPhone' => $shipment['customer_phone'],

            'acceptMobile' => $shipment['customer_phone'],

            'acceptEmail' => $shipment['customer_email'],

            'acceptCountryCode' => $shipment['shipping_country'],

            'acceptCountryName' => 'Nigeria',

            'acceptProvinceName' => $shipment['shipping_state'],

            'acceptCityName' => $shipment['shipping_city'],

            'acceptStreetName' => $shipment['shipping_address'],

            'acceptAddress' => $shipment['shipping_address'],

            // Sender details are resolved from the vendor's Dokan profile.
            // OrderBuilder rejects incomplete sender data before API submission.
            'sendName' => $shipment['sender']['name'],
            'sendCompanyName' => $shipment['sender']['company_name'],
            'sendPhone' => $shipment['sender']['phone'],
            'sendMobile' => $shipment['sender']['phone'],
            'sendMail' => $shipment['sender']['email'],
            'sendCountryCode' => $shipment['sender']['country'],
            'sendCountryName' => 'Nigeria',
            'sendProvinceName' => $shipment['sender']['state'],
            'sendCityName' => $shipment['sender']['city'],
            'sendAddress' => $shipment['sender']['address'],

            'deliveryType' => 'DE01',

            'shipType' => 'ST01',

            'transportType' => 'TT02',

            'payMethod' => 'PA01',

            'parcelType' => 'PT01',

            'currencyType' => get_woocommerce_currency(),

            'parcelCurrencyType' => get_woocommerce_currency(),

            'goodsWeight' => $shipment['total_weight'],

            'parcelWeight' => $shipment['total_weight'],

            'goodsQTY' => array_sum(
                array_map(
                    static function ($item) {
                        return (int) ($item['goodsQTY'] ?? 0);
                    },
                    $shipment['items']
                )
            ),

            'piece' => 1,

            'parcelValue' => $shipment['total_value'],

            'shippingFee' => 0,

            'codFee' => 0,

            'insurePrice' => 0,

            'pickupType' => 0,

            'pickUpAging' => 0,

            'warehouseCode' => 'GZ01',

            'platformSource' => $this->config->get('platformSource'),

            'remark' => 'WooCommerce Order',

            'itemList' => $shipment['items']

        ];
    }
}