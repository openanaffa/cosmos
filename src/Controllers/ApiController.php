<?php

namespace App\Controllers;

use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\ResponseInterface as Response;
use App\Utils\MsgPackResponse;
use PDO;

class ApiController
{
    private PDO $db;

    public function __construct(string $dbFile)
    {
        $this->db = new PDO("sqlite:" . $dbFile);
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    private function outputResponse(Response $response, array $data, string $format = 'json'): Response
    {
        if ($format === 'msgpack') {
            if (!extension_loaded('msgpack')) {
                throw new \Exception("MsgPack extension not enabled.");
            }
            return MsgPackResponse::withMsgPack($response, $data);
        } else {
            $response->getBody()->write(json_encode($data, JSON_PRETTY_PRINT));
            return $response->withHeader('Content-Type', 'application/json');
        }
    }

    public function getProducts(Request $request, Response $response): Response
    {
        $params = $request->getQueryParams();
        $page = max(1, (int) ($params['page'] ?? 1));
        $limit = min(100, max(1, (int) ($params['limit'] ?? 50)));
        $format = $params['format'] ?? 'json';

        $totalStmt = $this->db->query("SELECT COUNT(*) FROM products");
        $total = $totalStmt->fetchColumn();

        $offset = ($page - 1) * $limit;
        $stmt = $this->db->prepare("SELECT * FROM products LIMIT :limit OFFSET :offset");
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $products = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $data = [
            'products' => $products,
            'pagination' => [
                'total_products' => $total,
                'page' => $page,
                'limit' => $limit,
                'total_pages' => ceil($total / $limit)
            ]
        ];

        return $this->outputResponse($response, $data, $format);
    }

    public function searchProducts(Request $request, Response $response): Response
    {
        $params = $request->getQueryParams();
        $query = $params['q'] ?? '';
        $format = $params['format'] ?? 'json';

        $stmt = $this->db->prepare("SELECT * FROM products_fts WHERE products_fts MATCH :query");
        $stmt->bindValue(':query', $query);
        $stmt->execute();
        $products = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $data = ['products' => $products];
        return $this->outputResponse($response, $data, $format);
    }

    public function getProduct(Request $request, Response $response, array $args): Response
    {
        $id = (int) $args['id'];
        $params = $request->getQueryParams();
        $format = $params['format'] ?? 'json';

        $stmt = $this->db->prepare("SELECT * FROM products WHERE id = :id");
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        $product = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$product) {
            $response = $response->withStatus(404);
            $response->getBody()->write(json_encode(['error' => 'Product not found']));
            return $response->withHeader('Content-Type', 'application/json');
        }

        return $this->outputResponse($response, ['product' => $product], $format);
    }
}
