<?php
// src/Services/ProductProcessor.php
namespace App\Services;

use PDO;

ini_set('memory_limit', '512M');  // Increase memory limit to 512MB
ini_set('max_execution_time', 300);  // Increase execution time to 5 minutes
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

class ProductProcessor
{
    private PDO $db;
    private string $jsonFilePath; // Holds the path to the local products.json file

    // Removed: $sources, $httpClient, $userAgents

    public function __construct(string $jsonFilePath, array $config)
    {
        $this->jsonFilePath = $jsonFilePath; // New constructor signature
        // Removed: $this->httpClient = new Client();
        $this->setupDatabase($config['db_file']);
    }

    private function setupDatabase(string $dbFile): void
    {
        $dbDir = dirname($dbFile);
        if (!is_dir($dbDir)) {
            mkdir($dbDir, 0755, true);
        }
        $this->db = new PDO("sqlite:" . $dbFile);
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);


        $this->db->exec("DROP TABLE IF EXISTS products");
        $this->db->exec("DROP TABLE IF EXISTS products_fts");

        $this->db->exec("
            CREATE TABLE products (
                id INTEGER PRIMARY KEY,
                title TEXT,
                body_html TEXT,
                vendor TEXT,
                product_type TEXT,
                created_at TEXT,
                updated_at TEXT,
                published_at TEXT,
                source_domain TEXT,
                source_url TEXT,
                price REAL
            )
        ");
        $this->db->exec("
            CREATE VIRTUAL TABLE products_fts USING fts5(
                title, 
                body_html,
                product_type,
                content='products'
            )
        ");
    }

    // New method to load and decode the local JSON file
    private function loadProductsFromFile(string $jsonFilePath): array
    {
        if (!file_exists($jsonFilePath)) {
            throw new \Exception("Product JSON file not found at: " . $jsonFilePath);
        }
        
        $jsonContent = file_get_contents($jsonFilePath);
        $data = json_decode($jsonContent, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \Exception("Error decoding JSON file: " . json_last_error_msg());
        }

        if (!is_array($data)) {
            // Check if products are nested under a 'products' key, common in Shopify JSON structure
            if (isset($data['products']) && is_array($data['products'])) {
                return $data['products'];
            }
            throw new \Exception("JSON file content is not a valid product array.");
        }
        return $data;
    }

    // Removed: fetchProducts method

    private function insertProduct(array $product): void
    {
        // Added null coalescing operator (??) to safely pull data, assuming the Python script captured these fields
        $stmt = $this->db->prepare("
            INSERT OR REPLACE INTO products (
                id, title, body_html, vendor, product_type, created_at, updated_at, published_at, source_domain, source_url, price
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $product['id'] ?? null,
            $product['title'] ?? '',
            $product['body_html'] ?? '',
            $product['vendor'] ?? '',
            $product['product_type'] ?? '',
            $product['created_at'] ?? null,
            $product['updated_at'] ?? null,
            $product['published_at'] ?? null,
            $product['source_domain'] ?? 'local_file', // Default value
            $product['source_url'] ?? '',            // Default value
            $product['price'] ?? 0
        ]);

        $ftsStmt = $this->db->prepare("
            INSERT INTO products_fts (
                rowid, title, body_html, product_type
            ) VALUES (?, ?, ?, ?)
        ");
        $ftsStmt->execute([
            $product['id'] ?? null,
            $product['title'] ?? '',
            $product['body_html'] ?? '',
            $product['product_type'] ?? ''
        ]);
    }

    private function applyPricingLogic(): void
    {
        // 1. Retrieve & Sort: Fetch all products and sort them by their original price
        $stmt = $this->db->query("SELECT id, price FROM products ORDER BY price ASC");
        $products = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $updateStmt = $this->db->prepare("UPDATE products SET price = ? WHERE id = ?");
        $deleteStmt = $this->db->prepare("DELETE FROM products WHERE id = ?");

        foreach ($products as $product) {
            // 2. Price Adjustment: Reduce every product’s price by 60%
            $adjustedPrice = $product['price'] * 0.4;

            // 3. Filter Low-Priced Products: Remove any product with an adjusted price below $300
            if ($adjustedPrice < 300) {
                $deleteStmt->execute([$product['id']]);
                continue; // Skip to the next product
            }

            // 4. Apply Promo Pricing: For remaining products with an adjusted price above $10,000, set their price to $7,999.
            if ($adjustedPrice > 10000) {
                $adjustedPrice = 7999;
            }

            // Update the product with the new price
            $updateStmt->execute([$adjustedPrice, $product['id']]);
        }
    }

    public function process(): array
    {
        $domains = [];
        $productTypes = [];
        $allProducts = []; // To capture domain/type data for final output

        $this->db->beginTransaction();

        try {
            // Load all products from the local file
            $products = $this->loadProductsFromFile($this->jsonFilePath);
            echo "Loaded " . count($products) . " products from local JSON file.\n";

            foreach ($products as $product) {
                // Determine the price from variants (standard Shopify logic)
                if (!empty($product['variants'])) {
                    $prices = array_column($product['variants'], 'price');
                    $product['price'] = !empty($prices) ? min(array_map('floatval', $prices)) : 0;
                } else {
                    // Extract price if it's already a top-level key (or default to 0)
                    $product['price'] = floatval($product['price'] ?? 0); 
                }

                $this->insertProduct($product);
                $allProducts[] = $product;
                
                // Track all unique product types and domains for final output
                if (!empty($product['product_type']) && !in_array($product['product_type'], $productTypes)) {
                    $productTypes[] = $product['product_type'];
                }
                if (!empty($product['source_domain']) && !in_array($product['source_domain'], $domains)) {
                    $domains[] = $product['source_domain'];
                }
            }
            $this->db->commit();
        } catch (\Exception $e) {
            $this->db->rollBack();
            throw $e;
        }

        $this->applyPricingLogic();

        // Recalculate totals after applying pricing logic
        $stmt = $this->db->query("SELECT COUNT(*) FROM products");
        $totalProducts = $stmt->fetchColumn();

        return [
            'total_products' => $totalProducts,
            // Return unique domains found in the imported data
            'domains' => $domains, 
            'product_types' => $productTypes
        ];
    }
}
