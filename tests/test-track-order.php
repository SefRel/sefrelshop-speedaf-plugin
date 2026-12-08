
<?php

/**
 * Speedaf signature-only UAT tracking test.
 * This is a read-only request; it does not create a shipment.
 */

error_reporting(E_ALL);
ini_set('display_errors', '0');

header('Content-Type: text/plain; charset=utf-8');

require_once __DIR__ . '/../includes/class-speedaf-config.php';
require_once __DIR__ . '/../includes/class-speedaf-encryption.php';
require_once __DIR__ . '/../includes/class-speedaf-api.php';

try {
    $config = new SpeedafConfig();

    // Safety checks: never run this test against production.
    if ($config->getEnvironment() !== 'sandbox') {
        throw new RuntimeException(
            'Test stopped: environment is not sandbox.'
        );
    }

    if ($config->get('request_mode') !== 'signature') {
        throw new RuntimeException(
            'Test stopped: request_mode is not signature.'
        );
    }

    $encryption = new SpeedafEncryption(
        $config->get('secretKey')
    );

    $api = new SpeedafApi($config, $encryption);

    // Existing test waybill used for a read-only tracking query.
    // This request does not create or modify a shipment.
    $trackingData = [
     'mailNoList' => [
        'NG020003022930'
     ]
    ];

    echo "Speedaf UAT Tracking Test\n";
    echo "Environment: SANDBOX\n";
    echo "Request mode: SIGNATURE\n";
    echo "Endpoint: /open-api/express/track/v2/query\n\n";

    $result = $api->post(
        '/open-api/express/track/v2/query',
        $trackingData
    );

    echo "HTTP Status: " . ($result['status'] ?? 'N/A') . "\n";
    echo "cURL Error: " . ($result['error'] ?? 'None') . "\n";
    echo "cURL Error Number: " . ($result['curl_errno'] ?? 'N/A') . "\n";
    echo "API Success: " . (!empty($result['success']) ? 'YES' : 'NO') . "\n\n";

    echo "Speedaf Response:\n";

    if (isset($result['decoded'])) {
        echo json_encode(
            $result['decoded'],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
        );
    } elseif (isset($result['response'])) {
        echo $result['response'];
    } else {
        echo "No response received.";
    }

} catch (Throwable $e) {
    http_response_code(500);
    echo "TEST ERROR: " . $e->getMessage();
}
