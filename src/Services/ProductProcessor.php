<?php

namespace App\Services;

use GuzzleHttp\Client;
use PDO;

ini_set('memory_limit', '512M');  // Increase memory limit to 512MB
ini_set('max_execution_time', 300);  // Increase execution time to 5 minutes
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

class ProductProcessor
{
    private PDO $db;
    private array $sources;
    private Client $httpClient;
    private array $userAgents = [
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/108.0.0.0 Safari/537.36',
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/109.0.0.0 Safari/537.36 Edg/108.0.1462.76',
        'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/108.0.0.0 Safari/537.36',
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:107.0) Gecko/20100101 Firefox/107.0',
        'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/16.1 Safari/605.1.15',
    ];

    public function __construct(array $sources, array $config)
    {
        $this->sources = $sources;

        $this->httpClient = new Client();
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
                source_url TEXT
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

    private function fetchProducts(string $url): array
    {
        echo "Fetching products from: {$url}\n";
        $page = 1;
        $allProducts = [];

        while (true) {
            $paginatedUrl = $url . '?page=' . $page;
            try {

                $randomUserAgent = $this->userAgents[array_rand($this->userAgents)];


                $response = $this->httpClient->get($paginatedUrl, [
                    'verify' => false,
                    'headers' => [
                        'User-Agent' => $randomUserAgent
                    ]
                ]);

                $data = json_decode((string) $response->getBody(), true);

                if (empty($data['products'])) {
                    break;
                }

                $allProducts = array_merge($allProducts, $data['products']);
                $page++;


                sleep(1);

            } catch (\Exception $e) {
                echo "Error fetching products from {$paginatedUrl}: " . $e->getMessage() . "\n";

                sleep(2);
                break;
            }
        }
        return $allProducts;
    }

    private function insertProduct(array $product): void
    {
        $stmt = $this->db->prepare("
            INSERT OR REPLACE INTO products (
                id, title, body_html, vendor, product_type, created_at, updated_at, published_at, source_domain, source_url
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $product['id'],
            $product['title'],
            $product['body_html'],
            $product['vendor'],
            $product['product_type'],
            $product['created_at'],
            $product['updated_at'],
            $product['published_at'],
            $product['source_domain'],
            $product['source_url']
        ]);

        $ftsStmt = $this->db->prepare("
            INSERT INTO products_fts (
                rowid, title, body_html, product_type
            ) VALUES (?, ?, ?, ?)
        ");
        $ftsStmt->execute([
            $product['id'],
            $product['title'],
            $product['body_html'],
            $product['product_type']
        ]);
    }

    public function process(): array
    {
        $allProducts = [];
        $domains = [];
        $productTypes = [];

        $this->db->beginTransaction();

        try {
            foreach ($this->sources as $source) {
                $domain = $source['domain'];
                $domains[] = $domain;
                $products = $this->fetchProducts($source['url']);

                if (!$products) {
                    continue;
                }

                foreach ($products as &$product) {
                    $product['source_domain'] = $domain;
                    $product['source_url'] = $source['url'];
                    $this->insertProduct($product);
                    $allProducts[] = $product;
                    if (!in_array($product['product_type'], $productTypes)) {
                        $productTypes[] = $product['product_type'];
                    }
                }
            }
            $this->db->commit();
        } catch (\Exception $e) {
            $this->db->rollBack();
            throw $e;
        }

        return [
            'total_products' => count($allProducts),
            'domains' => $domains,
            'product_types' => $productTypes
        ];
    }
}
