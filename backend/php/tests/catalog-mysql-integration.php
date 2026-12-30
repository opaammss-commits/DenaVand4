<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/autoload.php';

use Denavand\Auth\AuthMiddleware;
use Denavand\Catalog\CatalogRepository;
use Denavand\Catalog\MediaStorageService;

$dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', getenv('DB_HOST') ?: '127.0.0.1', getenv('DB_NAME') ?: 'denavand_test');
$pdo = new PDO($dsn, getenv('DB_USER') ?: 'root', getenv('DB_PASSWORD') ?: 'root', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$catalog = new CatalogRepository($pdo);

$categories = $catalog->listCategories();
if (count($categories) !== 8) throw new RuntimeException('Initial catalog categories were not seeded.');

$pdo->prepare("INSERT INTO users (mobile,password_hash,role,mobile_verified_at) VALUES (?,?, 'owner', UTC_TIMESTAMP())")
    ->execute(['09121110000', password_hash('CatalogTest123', PASSWORD_DEFAULT)]);
$actorId = (int)$pdo->lastInsertId();

$product = $catalog->createProduct([
    'code' => 'DNV-TEST-0001',
    'slug' => 'catalog-integration-test',
    'title' => 'محصول آزمایشی کاتالوگ',
    'category' => 'wall-art',
    'material' => 'walnut',
    'materialLabel' => 'چوب گردو',
    'productType' => 'آزمایشی',
    'price' => 1250000,
    'oldPrice' => null,
    'stock' => 4,
    'available' => true,
    'featured' => true,
    'isNew' => false,
    'bestSeller' => false,
    'customizable' => true,
    'masonryRatio' => 'ratio-square',
    'image' => '',
    'gallery' => [['type' => 'art', 'preset' => 'column-study', 'alt' => 'آزمایش']],
    'dimensions' => '۲۰×۲۰ سانتی‌متر',
    'weight' => '۱ کیلوگرم',
    'colors' => [['name' => 'گردویی', 'hex' => '#5a3d2b']],
    'sizes' => ['استاندارد'],
    'sizePrices' => ['استاندارد' => 1250000],
    'collections' => ['pick'],
    'description' => 'شرح آزمایشی',
    'shippingNote' => 'ارسال آزمایشی',
    'readyToShip' => true,
    'shippingDays' => 0,
    'seo' => ['seoTitle' => 'محصول آزمایشی'],
    'sortOrder' => 1,
], $actorId);

if ($product['price'] !== 1250000 || $product['category'] !== 'wall-art' || !$product['customizable']) {
    throw new RuntimeException('Product creation or JSON field round-trip failed.');
}
$updated = $catalog->updateProduct($product['id'], ['title' => 'محصول آزمایشی ویرایش‌شده', 'price' => 1300000], $actorId);
if ($updated['title'] !== 'محصول آزمایشی ویرایش‌شده' || $updated['price'] !== 1300000) {
    throw new RuntimeException('Product update failed.');
}
$search = $catalog->listProducts(['q' => 'ویرایش‌شده', 'limit' => 10]);
if ($search['total'] !== 1 || $search['items'][0]['id'] !== $product['id']) {
    throw new RuntimeException('Catalog search/filter failed.');
}
$inventoryUpdated = $catalog->updateProductInventory($product['id'], 9, $actorId);
if ($inventoryUpdated['stock'] !== 9 || !$inventoryUpdated['available']) {
    throw new RuntimeException('Dedicated inventory update failed.');
}
$productionUpdated = $catalog->updateProductProduction($product['id'], true, 3, $actorId);
if (!$productionUpdated['readyToShip'] || $productionUpdated['shippingDays'] !== 0) {
    throw new RuntimeException('Dedicated production update failed.');
}
$filtered = $catalog->listProducts([
    'materials' => 'walnut,oak',
    'collection' => 'pick',
    'maxPrice' => 1300000,
    'available' => true,
    'customizable' => true,
    'sort' => 'price-asc',
]);
if ($filtered['total'] !== 1 || $filtered['items'][0]['id'] !== $product['id']) {
    throw new RuntimeException('Catalog material/collection/price/availability filters failed.');
}

$category = $catalog->createCategory([
    'slug' => 'integration-category',
    'name' => 'دسته آزمایشی',
    'description' => 'دسته آزمایشی برای تست',
    'image' => '',
    'layoutClass' => 'cat-tile--std',
    'parentId' => null,
    'order' => 99,
    'filterAttributes' => ['material'],
    'artPreset' => 'column-study',
    'seo' => [],
], $actorId);
$child = $catalog->createCategory([
    'slug' => 'integration-child',
    'name' => 'زیر‌دسته آزمایشی',
    'parentId' => $category['id'],
    'filterAttributes' => [],
], $actorId);

try {
    $catalog->deleteCategory($category['id'], $actorId);
    throw new RuntimeException('Category with active child was deleted.');
} catch (RuntimeException $e) {
    if ($e->getMessage() === 'Category with active child was deleted.') throw $e;
}
$catalog->deleteCategory($child['id'], $actorId);
$catalog->deleteCategory($category['id'], $actorId);

$catalog->deleteProduct($product['id'], $actorId);
if ($catalog->getProduct($product['id']) !== null) {
    throw new RuntimeException('Soft-deleted product remained publicly visible.');
}

if (!AuthMiddleware::roleCan('order_manager', 'inventory.manage')
    || !AuthMiddleware::roleCan('order_manager', 'production.manage')
    || AuthMiddleware::roleCan('customer_support', 'inventory.manage')) {
    throw new RuntimeException('Inventory/production role policy test failed.');
}

$uploadDir = sys_get_temp_dir() . '/denavand-upload-' . bin2hex(random_bytes(6));
$media = new MediaStorageService($uploadDir, '/uploads/products');
$png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/X8sAAAAASUVORK5CYII=';
$mediaUrl = $media->storeDataUrl($png);
if (!str_starts_with($mediaUrl, '/uploads/products/') || !is_file($uploadDir . DIRECTORY_SEPARATOR . basename($mediaUrl))) {
    throw new RuntimeException('Safe product image storage failed.');
}
try {
    $media->storeDataUrl('data:image/svg+xml;base64,PHN2Zy8+');
    throw new RuntimeException('Unsafe SVG upload was accepted.');
} catch (RuntimeException $e) {
    if ($e->getMessage() === 'Unsafe SVG upload was accepted.') throw $e;
}
foreach (glob($uploadDir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) if (is_file($file)) unlink($file);
foreach (glob($uploadDir . DIRECTORY_SEPARATOR . '.*') ?: [] as $file) if (is_file($file)) unlink($file);
rmdir($uploadDir);

echo "Catalog MySQL integration tests passed.\n";
