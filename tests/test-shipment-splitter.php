
<?php

define('ABSPATH', __DIR__ . '/');

require_once dirname(__DIR__) . '/includes/logistics/class-shipment-splitter.php';

$splitter = new SefrelShop_Shipment_Splitter();

function testItem(
    int $vendorId,
    int $productId,
    string $profile,
    int $quantity = 1,
    float $weight = 1.0
): array {
    return [
        'vendor_id' => $vendorId,
        'product_id' => $productId,
        'pickup_state' => 'Lagos',
        'pickup_city' => 'Ikeja',
        'pickup_zone' => 'LAGOS',
        'pickup_source' => 'vendor',
        'pickup_profile_key' => $profile,
        'sender' => [
            'name' => 'Vendor ' . $vendorId,
            'phone' => '08000000000',
        ],
        'unit_weight_kg' => $weight,
        'quantity' => $quantity,
        'order_item_id' => $productId + 1000,
    ];
}

function assertTest(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $message);
    }

    echo "PASS: {$message}\n";
}

echo "\nTEST 1: Five products from three vendors\n";

$items = [
    testItem(101, 1001, 'vendor-a-profile'),
    testItem(101, 1002, 'vendor-a-profile'),
    testItem(101, 1003, 'vendor-a-profile'),
    testItem(102, 2001, 'vendor-b-profile'),
    testItem(103, 3001, 'vendor-c-profile'),
];

$groups = $splitter->groupAndSplit($items);

$totalWaybills = 0;
$vendorWaybills = [];

foreach ($groups as $group) {
    $vendorId = $group['vendor_id'];
    $vendorWaybills[$vendorId] = count($group['waybills']);
    $totalWaybills += count($group['waybills']);
}

assertTest(count($groups) === 3, 'Three separate vendor groups');
assertTest($totalWaybills === 3, 'Three total waybills');
assertTest(
    $vendorWaybills[101] === 1,
    'Vendor A receives one waybill for three products'
);
assertTest(
    count($groups[0]['waybills'][0]['items']) === 3,
    'Vendor A waybill contains all three product lines'
);

echo "\nTEST 2: Ten-kilogram shipment limit\n";

$heavyItems = [
    testItem(101, 1001, 'vendor-a-profile', 1, 6.0),
    testItem(101, 1002, 'vendor-a-profile', 1, 5.0),
];

$heavyGroups = $splitter->groupAndSplit($heavyItems);
$waybills = $heavyGroups[0]['waybills'];

assertTest(count($waybills) === 2, 'Weight exceeding 10 kg creates two waybills');

foreach ($waybills as $waybill) {
    assertTest(
        $waybill['weight_kg'] <= 10.0,
        'Every waybill stays within the 10 kg limit'
    );
}

echo "\nALL SPLITTER TESTS COMPLETED.\n";
