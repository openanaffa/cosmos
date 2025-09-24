<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);
require __DIR__ . '/../vendor/autoload.php';
use App\Services\ProductProcessor;
$config = require __DIR__ . '/../config/app.php';
$sources = [
    [
        'domain' => 'pela',
        'url' => 'https://pelacase.com/products.json'
    ],
    [
        'domain' => 'aplus',
        'url' => 'https://apluslift.com/products.json'
    ],
    [
        'domain' => 'benchmark',
        'url' => 'https://benchmarktooling.com/products.json'
    ],
    [
        'domain' => 'being',
        'url' => 'https://beingshipped.com/products.json'
    ],
    [
        'domain' => 'teci',
        'url' => 'https://tecisoft.com/products.json'
    ],
    [
        'domain' => 'americas',
        'url' => 'https://americasind.com/products.json'
    ],
    [
        'domain' => 'pura',
        'url' => 'https://pura.com/products.json'
    ]
];
try {
    $processor = new ProductProcessor($sources, $config);
    $result = $processor->process();
    echo "\n=== Processing Complete ===\n";
    echo "Total products: " . $result['total_products'] . "\n";
    echo "Domains: " . implode(', ', $result['domains']) . "\n";
    echo "Product types: " . count($result['product_types']) . "\n";
    $db = new PDO("sqlite:" . $config['db_file']);
    $stmt = $db->query("SELECT product_type, COUNT(*) as count FROM products GROUP BY product_type");
    $productTypes = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo "\n--- Products by Type ---\n";
    foreach ($productTypes as $type) {
        echo "- " . ($type['product_type'] ?: 'Unknown') . ": " . $type['count'] . "\n";
    }

} catch (\Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
    exit(1);
}
