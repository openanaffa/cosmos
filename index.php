<?php
// index.php
require __DIR__ . '/vendor/autoload.php';

use Slim\Factory\AppFactory;
use App\Controllers\ApiController;
use App\Services\ImageProxy;

$config = require __DIR__ . '/config/app.php';

$app = AppFactory::create();
$app->setBasePath('/cosmos');
$app->addRoutingMiddleware();
$app->addErrorMiddleware(true, true, true);

$api = new ApiController($config['db_file']);
$imageProxy = new ImageProxy($config);

$app->group('/products', function (\Slim\Routing\RouteCollectorProxy $group) use ($api) {
    $group->get('', [$api, 'getProducts']);
    $group->get('/search', [$api, 'searchProducts']);
    $group->get('/{id}', [$api, 'getProduct']);
});

$app->get('/image-proxy', [$imageProxy, 'output']);

$app->run();
