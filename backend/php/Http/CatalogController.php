<?php
declare(strict_types=1);

namespace Denavand\Http;

use Denavand\Auth\AuthMiddleware;
use Denavand\Catalog\CatalogRepository;
use PDOException;
use RuntimeException;
use Throwable;
use InvalidArgumentException;

final class CatalogController
{
    public function __construct(private CatalogRepository $catalog, private AuthMiddleware $auth) {}

    public function publicProducts(): void
    {
        try {
            $result = $this->catalog->listProducts([
                'category' => (string)($_GET['category'] ?? ''),
                'q' => (string)($_GET['q'] ?? ''),
                'material' => (string)($_GET['material'] ?? ''),
                'materials' => (string)($_GET['materials'] ?? ''),
                'productType' => (string)($_GET['productType'] ?? ''),
                'collection' => (string)($_GET['collection'] ?? ''),
                'maxPrice' => $_GET['maxPrice'] ?? '',
                'available' => ($_GET['available'] ?? '') === '1',
                'sort' => (string)($_GET['sort'] ?? 'featured'),
                'limit' => (int)($_GET['limit'] ?? 24),
                'offset' => (int)($_GET['offset'] ?? 0),
                'featured' => ($_GET['featured'] ?? '') === '1',
                'customizable' => ($_GET['customizable'] ?? '') === '1',
            ]);
            Router::json(200, ['ok' => true] + $result);
        } catch (Throwable $e) { $this->fail($e); }
    }

    public function publicProduct(string $id): void
    {
        $product = $this->catalog->getProduct($id);
        if (!$product) {
            Router::json(404, ['ok' => false, 'message' => 'محصول مورد نظر یافت نشد.']);
            return;
        }
        Router::json(200, ['ok' => true, 'product' => $product]);
    }

    public function publicCategories(): void
    {
        Router::json(200, ['ok' => true, 'categories' => $this->catalog->listCategories()]);
    }

    public function adminProducts(): void
    {
        $this->auth->requireAdminPermission('products.read');
        $this->publicProducts();
    }

    public function adminCreateProduct(): void
    {
        $this->auth->verifySameOrigin();
        $actor = $this->auth->requireAdminPermission('products.manage');
        try {
            $product = $this->catalog->createProduct($this->body(), $actor['userId']);
            Router::json(201, ['ok' => true, 'product' => $product]);
        } catch (Throwable $e) { $this->fail($e); }
    }

    public function adminUpdateProduct(string $id): void
    {
        $this->auth->verifySameOrigin();
        $actor = $this->auth->requireAdminPermission('products.manage');
        try {
            $product = $this->catalog->updateProduct($id, $this->body(), $actor['userId']);
            Router::json(200, ['ok' => true, 'product' => $product]);
        } catch (Throwable $e) { $this->fail($e); }
    }

    public function adminDeleteProduct(string $id): void
    {
        $this->auth->verifySameOrigin();
        $actor = $this->auth->requireAdminPermission('products.manage');
        try {
            $this->catalog->deleteProduct($id, $actor['userId']);
            Router::json(200, ['ok' => true, 'message' => 'محصول غیرفعال شد.']);
        } catch (Throwable $e) { $this->fail($e); }
    }

    public function adminUpdateInventory(string $id): void
    {
        $this->auth->verifySameOrigin();
        $actor = $this->auth->requireAdminPermission('inventory.manage');
        try {
            $body = $this->body();
            $product = $this->catalog->updateProductInventory($id, $body['stock'] ?? null, $actor['userId']);
            Router::json(200, ['ok' => true, 'product' => $product]);
        } catch (Throwable $e) { $this->fail($e); }
    }

    public function adminUpdateProduction(string $id): void
    {
        $this->auth->verifySameOrigin();
        $actor = $this->auth->requireAdminPermission('production.manage');
        try {
            $body = $this->body();
            $product = $this->catalog->updateProductProduction(
                $id,
                !empty($body['readyToShip']),
                $body['shippingDays'] ?? 0,
                $actor['userId']
            );
            Router::json(200, ['ok' => true, 'product' => $product]);
        } catch (Throwable $e) { $this->fail($e); }
    }

    public function adminCreateCategory(): void
    {
        $this->auth->verifySameOrigin();
        $actor = $this->auth->requireAdminPermission('categories.manage');
        try {
            $category = $this->catalog->createCategory($this->body(), $actor['userId']);
            Router::json(201, ['ok' => true, 'category' => $category]);
        } catch (Throwable $e) { $this->fail($e); }
    }

    public function adminUpdateCategory(string $id): void
    {
        $this->auth->verifySameOrigin();
        $actor = $this->auth->requireAdminPermission('categories.manage');
        try {
            $category = $this->catalog->updateCategory($id, $this->body(), $actor['userId']);
            Router::json(200, ['ok' => true, 'category' => $category]);
        } catch (Throwable $e) { $this->fail($e); }
    }

    public function adminDeleteCategory(string $id): void
    {
        $this->auth->verifySameOrigin();
        $actor = $this->auth->requireAdminPermission('categories.manage');
        try {
            $this->catalog->deleteCategory($id, $actor['userId']);
            Router::json(200, ['ok' => true, 'message' => 'دسته‌بندی غیرفعال شد.']);
        } catch (Throwable $e) { $this->fail($e); }
    }

    private function body(): array
    {
        $raw = file_get_contents('php://input');
        if (!is_string($raw) || strlen($raw) > 262144) throw new RuntimeException('درخواست نامعتبر است.', 400);
        $data = json_decode($raw, true);
        if (!is_array($data)) throw new RuntimeException('بدنه JSON معتبر نیست.', 400);
        return $data;
    }

    private function fail(Throwable $e): void
    {
        if ($e instanceof PDOException && (string)$e->getCode() === '23000') {
            Router::json(409, ['ok' => false, 'message' => 'کد یا نامک تکراری است یا این رکورد به داده دیگری وابسته است.']);
            return;
        }
        $status = (int)$e->getCode();
        if ($e instanceof InvalidArgumentException) $status = 422;
        if ($status < 400 || $status > 599) $status = 500;
        Router::json($status, [
            'ok' => false,
            'message' => $status >= 500 ? 'خطای داخلی مدیریت کاتالوگ.' : $e->getMessage()
        ]);
    }
}
