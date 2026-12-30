<?php
declare(strict_types=1);

namespace Denavand\Catalog;

use InvalidArgumentException;
use PDO;
use RuntimeException;

final class CatalogRepository
{
    public function __construct(private PDO $pdo) {}

    public function listProducts(array $filters = []): array
    {
        $where = ['p.is_active = 1', 'p.deleted_at IS NULL'];
        $params = [];
        if (!empty($filters['category'])) {
            $filters['category'] = $this->text($filters['category'], 64);
            $where[] = '(p.category_id = :category OR c.slug = :category_slug)';
            $params[':category'] = (string)$filters['category'];
            $params[':category_slug'] = (string)$filters['category'];
        }
        if (!empty($filters['q'])) {
            $filters['q'] = $this->text($filters['q'], 100);
            $where[] = '(p.title LIKE :q1 OR p.code LIKE :q2 OR p.description LIKE :q3 OR p.material_label LIKE :q4 OR p.product_type LIKE :q5)';
            $escapedQuery = '%' . $this->likeEscape((string)$filters['q']) . '%';
            $params[':q1'] = $escapedQuery;
            $params[':q2'] = $escapedQuery;
            $params[':q3'] = $escapedQuery;
            $params[':q4'] = $escapedQuery;
            $params[':q5'] = $escapedQuery;
        }
        $materials = $filters['materials'] ?? [];
        if (is_string($materials)) $materials = array_filter(array_map('trim', explode(',', $materials)));
        if (!is_array($materials)) $materials = [];
        if (!empty($filters['material'])) $materials[] = (string)$filters['material'];
        $materials = array_values(array_unique(array_map(fn($v) => $this->text($v, 64, true), $materials)));
        if (count($materials) > 20) throw new InvalidArgumentException('تعداد فیلترهای متریال بیش از حد مجاز است.');
        if ($materials) {
            $placeholders = [];
            foreach ($materials as $index => $material) {
                $key = ':material_' . $index;
                $placeholders[] = $key;
                $params[$key] = $material;
            }
            $where[] = 'p.material IN (' . implode(',', $placeholders) . ')';
        }
        if (!empty($filters['productType'])) {
            $where[] = 'p.product_type = :product_type';
            $params[':product_type'] = $this->text($filters['productType'], 120);
        }
        if (!empty($filters['collection'])) {
            $where[] = 'JSON_CONTAINS(p.collections_json, JSON_QUOTE(:collection)) = 1';
            $params[':collection'] = $this->text($filters['collection'], 40);
        }
        if (isset($filters['maxPrice']) && $filters['maxPrice'] !== '') {
            $where[] = 'p.price_toman <= :max_price';
            $params[':max_price'] = $this->positiveInt($filters['maxPrice'], 'حداکثر قیمت');
        }
        if (!empty($filters['available'])) $where[] = 'p.is_available = 1';
        if (!empty($filters['featured'])) $where[] = 'p.is_featured = 1';
        if (!empty($filters['customizable'])) $where[] = 'p.is_customizable = 1';

        $limit = min(100, max(1, (int)($filters['limit'] ?? 24)));
        $offset = min(1000000, max(0, (int)($filters['offset'] ?? 0)));
        $sqlWhere = implode(' AND ', $where);
        $count = $this->pdo->prepare(
            'SELECT COUNT(*) FROM products p JOIN categories c ON c.id=p.category_id WHERE c.is_active=1 AND ' . $sqlWhere
        );
        $count->execute($params);
        $total = (int)$count->fetchColumn();

        $sort = (string)($filters['sort'] ?? 'featured');
        $order = match ($sort) {
            'price_asc', 'price-asc' => 'p.price_toman ASC, p.id ASC',
            'price_desc', 'price-desc' => 'p.price_toman DESC, p.id ASC',
            'newest' => 'p.is_new DESC, p.created_at DESC, p.id ASC',
            'popular' => 'p.is_best_seller DESC, p.sort_order ASC, p.created_at DESC',
            default => 'p.is_featured DESC, p.sort_order ASC, p.created_at DESC',
        };
        $stmt = $this->pdo->prepare(
            'SELECT p.*, c.slug AS category_slug FROM products p
             JOIN categories c ON c.id=p.category_id
             WHERE c.is_active=1 AND ' . $sqlWhere . ' ORDER BY ' . $order . ' LIMIT :limit OFFSET :offset'
        );
        foreach ($params as $key => $value) $stmt->bindValue($key, $value, PDO::PARAM_STR);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        return ['items' => array_map([$this, 'formatProduct'], $stmt->fetchAll(PDO::FETCH_ASSOC)), 'total' => $total, 'limit' => $limit, 'offset' => $offset];
    }

    public function getProduct(string $idOrSlug): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT p.*, c.slug AS category_slug FROM products p
             JOIN categories c ON c.id=p.category_id
             WHERE (p.id=? OR p.slug=?) AND p.is_active=1 AND p.deleted_at IS NULL AND c.is_active=1 LIMIT 1'
        );
        $stmt->execute([$idOrSlug, $idOrSlug]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->formatProduct($row) : null;
    }

    public function listCategories(): array
    {
        $stmt = $this->pdo->query(
            'SELECT * FROM categories WHERE is_active=1 ORDER BY sort_order ASC, name ASC'
        );
        return array_map([$this, 'formatCategory'], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function createProduct(array $input, int $actorUserId): array
    {
        $data = $this->validateProduct($input);
        $data['id'] = $this->normalizeId((string)($input['id'] ?? 'prd_' . bin2hex(random_bytes(8))));
        $this->assertUniqueProduct($data['id'], $data['code'], $data['slug']);
        $columns = [
            'id','code','slug','title','category_id','material','material_label','product_type','price_toman','old_price_toman',
            'stock','is_available','is_featured','is_new','is_best_seller','is_customizable','masonry_ratio','image_url','art_preset',
            'gallery_json','dimensions','weight','colors_json','sizes_json','size_prices_json','collections_json','description',
            'shipping_note','ready_to_ship','shipping_days','seo_json','sort_order','created_by','updated_by'
        ];
        $values = [
            $data['id'],$data['code'],$data['slug'],$data['title'],$data['category'],$data['material'],$data['materialLabel'],$data['productType'],
            $data['price'],$data['oldPrice'],$data['stock'],$data['available'],$data['featured'],$data['isNew'],$data['bestSeller'],$data['customizable'],
            $data['masonryRatio'],$data['image'],$data['artPreset'],$this->json($data['gallery']),$data['dimensions'],$data['weight'],$this->json($data['colors']),
            $this->json($data['sizes']),$this->json($data['sizePrices']),$this->json($data['collections']),$data['description'],$data['shippingNote'],
            $data['readyToShip'],$data['shippingDays'],$this->json($data['seo']),$data['sortOrder'],$actorUserId,$actorUserId
        ];
        $placeholders = implode(',', array_fill(0, count($columns), '?'));
        $sql = 'INSERT INTO products (' . implode(',', $columns) . ') VALUES (' . $placeholders . ')';
        $this->pdo->prepare($sql)->execute($values);
        return $this->getProduct($data['id']) ?? throw new RuntimeException('Created product could not be loaded.');
    }

    public function updateProduct(string $id, array $input, int $actorUserId): array
    {
        $existing = $this->getProduct($id);
        if (!$existing) throw new RuntimeException('محصول مورد نظر یافت نشد.', 404);
        $merged = array_replace($existing, $input);
        $data = $this->validateProduct($merged);
        $this->assertUniqueProduct($id, $data['code'], $data['slug']);
        $sql = 'UPDATE products SET
            code=?,slug=?,title=?,category_id=?,material=?,material_label=?,product_type=?,price_toman=?,old_price_toman=?,
            stock=?,is_available=?,is_featured=?,is_new=?,is_best_seller=?,is_customizable=?,masonry_ratio=?,image_url=?,art_preset=?,
            gallery_json=?,dimensions=?,weight=?,colors_json=?,sizes_json=?,size_prices_json=?,collections_json=?,description=?,
            shipping_note=?,ready_to_ship=?,shipping_days=?,seo_json=?,sort_order=?,updated_by=?,version=version+1
            WHERE id=? AND is_active=1 AND deleted_at IS NULL';
        $this->pdo->prepare($sql)->execute([
            $data['code'],$data['slug'],$data['title'],$data['category'],$data['material'],$data['materialLabel'],$data['productType'],
            $data['price'],$data['oldPrice'],$data['stock'],$data['available'],$data['featured'],$data['isNew'],$data['bestSeller'],
            $data['customizable'],$data['masonryRatio'],$data['image'],$data['artPreset'],$this->json($data['gallery']),$data['dimensions'],$data['weight'],
            $this->json($data['colors']),$this->json($data['sizes']),$this->json($data['sizePrices']),$this->json($data['collections']),
            $data['description'],$data['shippingNote'],$data['readyToShip'],$data['shippingDays'],$this->json($data['seo']),
            $data['sortOrder'],$actorUserId,$id
        ]);
        return $this->getProduct($id) ?? throw new RuntimeException('Updated product could not be loaded.');
    }

    public function deleteProduct(string $id, int $actorUserId): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE products SET is_active=0,deleted_at=UTC_TIMESTAMP(),updated_by=?,version=version+1
             WHERE id=? AND is_active=1 AND deleted_at IS NULL'
        );
        $stmt->execute([$actorUserId, $id]);
        if ($stmt->rowCount() !== 1) throw new RuntimeException('محصول مورد نظر یافت نشد.', 404);
    }

    public function updateProductInventory(string $id, mixed $stockValue, int $actorUserId): array
    {
        $stock = $this->nonNegativeInt($stockValue, 'موجودی');
        if (!$this->getProduct($id)) throw new RuntimeException('محصول مورد نظر یافت نشد.', 404);
        $stmt = $this->pdo->prepare(
            'UPDATE products SET stock=?,is_available=?,updated_by=?,version=version+1
             WHERE id=? AND is_active=1 AND deleted_at IS NULL'
        );
        $stmt->execute([$stock, $stock > 0 ? 1 : 0, $actorUserId, $id]);
        return $this->getProduct($id) ?? throw new RuntimeException('محصول پس از تغییر موجودی یافت نشد.');
    }

    public function updateProductProduction(string $id, bool $readyToShip, mixed $shippingDaysValue, int $actorUserId): array
    {
        $shippingDays = $this->nonNegativeInt($shippingDaysValue, 'زمان ارسال');
        if ($readyToShip) $shippingDays = 0;
        if (!$this->getProduct($id)) throw new RuntimeException('محصول مورد نظر یافت نشد.', 404);
        $stmt = $this->pdo->prepare(
            'UPDATE products SET ready_to_ship=?,shipping_days=?,updated_by=?,version=version+1
             WHERE id=? AND is_active=1 AND deleted_at IS NULL'
        );
        $stmt->execute([$readyToShip ? 1 : 0, $shippingDays, $actorUserId, $id]);
        return $this->getProduct($id) ?? throw new RuntimeException('محصول پس از تغییر زمان تولید یافت نشد.');
    }

    public function createCategory(array $input, int $actorUserId): array
    {
        $data = $this->validateCategory($input);
        $defaultId = $this->unicodeLength($data['slug']) <= 64 ? $data['slug'] : 'cat_' . bin2hex(random_bytes(8));
        $data['id'] = $this->normalizeId((string)($input['id'] ?? $defaultId));
        $stmt = $this->pdo->prepare(
            'INSERT INTO categories (id,slug,name,description,image_url,layout_class,parent_id,sort_order,filter_attributes,art_preset,seo_json,created_by,updated_by)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)'
        );
        $stmt->execute([
            $data['id'],$data['slug'],$data['name'],$data['description'],$data['image'],$data['layoutClass'],$data['parentId'],
            $data['order'],$this->json($data['filterAttributes']),$data['artPreset'],$this->json($data['seo']),$actorUserId,$actorUserId
        ]);
        return $this->getCategory($data['id']) ?? throw new RuntimeException('Created category could not be loaded.');
    }

    public function updateCategory(string $id, array $input, int $actorUserId): array
    {
        $existing = $this->getCategory($id);
        if (!$existing) throw new RuntimeException('دسته‌بندی مورد نظر یافت نشد.', 404);
        $data = $this->validateCategory(array_replace($existing, $input));
        $this->assertParentChain($id, $data['parentId']);
        $stmt = $this->pdo->prepare(
            'UPDATE categories SET slug=?,name=?,description=?,image_url=?,layout_class=?,parent_id=?,sort_order=?,filter_attributes=?,art_preset=?,seo_json=?,updated_by=?
             WHERE id=? AND is_active=1'
        );
        $stmt->execute([
            $data['slug'],$data['name'],$data['description'],$data['image'],$data['layoutClass'],$data['parentId'],
            $data['order'],$this->json($data['filterAttributes']),$data['artPreset'],$this->json($data['seo']),$actorUserId,$id
        ]);
        return $this->getCategory($id) ?? throw new RuntimeException('Updated category could not be loaded.');
    }

    public function deleteCategory(string $id, int $actorUserId): void
    {
        $check = $this->pdo->prepare('SELECT COUNT(*) FROM products WHERE category_id=? AND is_active=1 AND deleted_at IS NULL');
        $check->execute([$id]);
        if ((int)$check->fetchColumn() > 0) {
            throw new RuntimeException('ابتدا محصولات این دسته‌بندی را منتقل یا غیرفعال کنید.', 409);
        }
        $children = $this->pdo->prepare('SELECT COUNT(*) FROM categories WHERE parent_id=? AND is_active=1');
        $children->execute([$id]);
        if ((int)$children->fetchColumn() > 0) throw new RuntimeException('ابتدا زیر‌دسته‌های این دسته‌بندی را منتقل یا غیرفعال کنید.', 409);
        $stmt = $this->pdo->prepare('UPDATE categories SET is_active=0,updated_by=? WHERE id=? AND is_active=1');
        $stmt->execute([$actorUserId, $id]);
        if ($stmt->rowCount() !== 1) throw new RuntimeException('دسته‌بندی مورد نظر یافت نشد.', 404);
    }

    private function getCategory(string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM categories WHERE id=? AND is_active=1 LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->formatCategory($row) : null;
    }

    private function validateProduct(array $input): array
    {
        $title = $this->text($input['title'] ?? '', 200, true);
        $code = $this->text($input['code'] ?? '', 64, true);
        $slug = $this->slug((string)($input['slug'] ?? ''));
        $category = $this->text($input['category'] ?? '', 64, true);
        $cat = $this->pdo->prepare('SELECT id FROM categories WHERE id=? AND is_active=1 LIMIT 1');
        $cat->execute([$category]);
        if (!$cat->fetchColumn()) throw new InvalidArgumentException('دسته‌بندی انتخاب‌شده معتبر نیست.');
        $price = $this->positiveInt($input['price'] ?? null, 'قیمت');
        $oldPrice = ($input['oldPrice'] ?? null) === null || (int)($input['oldPrice'] ?? 0) <= 0 ? null : $this->positiveInt($input['oldPrice'], 'قیمت قبلی');
        $stock = $this->nonNegativeInt($input['stock'] ?? 0, 'موجودی');
        $colors = $this->arrayValue($input['colors'] ?? [], 20);
        foreach ($colors as &$color) {
            if (!is_array($color)) throw new InvalidArgumentException('ساختار رنگ محصول معتبر نیست.');
            $color = ['name' => $this->text($color['name'] ?? '', 80, true), 'hex' => preg_match('/^#[0-9a-fA-F]{6}$/', (string)($color['hex'] ?? '')) ? $color['hex'] : '#5a3d2b'];
        }
        unset($color);
        $sizes = array_map(fn($v) => $this->text($v, 100, true), $this->arrayValue($input['sizes'] ?? ['استاندارد'], 20));
        $sizePrices = $input['sizePrices'] ?? [];
        if (!is_array($sizePrices) || count($sizePrices) > 20) throw new InvalidArgumentException('قیمت سایزها معتبر نیست.');
        foreach ($sizePrices as $k => $v) {
            if (!is_string($k) || strlen($k) > 120 || !is_numeric($v) || (int)$v < 1 || (float)$v !== (float)(int)$v) throw new InvalidArgumentException('قیمت سایزها معتبر نیست.');
            $sizePrices[$k] = (int)$v;
        }
        $collections = array_map(fn($v) => $this->text($v, 40, true), $this->arrayValue($input['collections'] ?? [], 20));
        $gallery = $this->arrayValue($input['gallery'] ?? [], 30);
        foreach ($gallery as &$item) {
            if (!is_array($item) || !in_array($item['type'] ?? '', ['image','art'], true)) throw new InvalidArgumentException('گالری محصول معتبر نیست.');
            $type = (string)$item['type'];
            $normalized = ['type' => $type, 'alt' => $this->text($item['alt'] ?? '', 220)];
            if ($type === 'image') {
                $normalized['src'] = $this->safeMediaUrl((string)($item['src'] ?? ''));
            } else {
                $normalized['preset'] = $this->text($item['preset'] ?? 'column-study', 100, true);
            }
            $item = $normalized;
        }
        unset($item);
        $seo = $this->seo($input['seo'] ?? []);
        return [
            'title'=>$title,'code'=>$code,'slug'=>$slug,'category'=>$category,
            'material'=>$this->text($input['material'] ?? '',64),'materialLabel'=>$this->text($input['materialLabel'] ?? '',160),
            'productType'=>$this->text($input['productType'] ?? '',120),'price'=>$price,'oldPrice'=>$oldPrice,'stock'=>$stock,
            'available'=>$stock > 0 && !empty($input['available']),'featured'=>!empty($input['featured']) ? 1 : 0,
            'isNew'=>!empty($input['isNew']) ? 1 : 0,'bestSeller'=>!empty($input['bestSeller']) ? 1 : 0,
            'customizable'=>!empty($input['customizable']) ? 1 : 0,'masonryRatio'=>$this->text($input['masonryRatio'] ?? '',32),
            'artPreset'=>$this->text($input['artPreset'] ?? '',100),
            'image'=>$this->safeMediaUrl((string)($input['image'] ?? ''), true),'gallery'=>$gallery,
            'dimensions'=>$this->text($input['dimensions'] ?? '',255),'weight'=>$this->text($input['weight'] ?? '',120),
            'colors'=>$colors,'sizes'=>$sizes,'sizePrices'=>$sizePrices,'collections'=>$collections,
            'description'=>$this->text($input['description'] ?? '',12000),'shippingNote'=>$this->text($input['shippingNote'] ?? '',2000),
            'readyToShip'=>!empty($input['readyToShip']) ? 1 : 0,'shippingDays'=>$this->nonNegativeInt($input['shippingDays'] ?? 0,'زمان ارسال'),
            'seo'=>$seo,'sortOrder'=>$this->nonNegativeInt($input['sortOrder'] ?? 0,'ترتیب')
        ];
    }

    private function validateCategory(array $input): array
    {
        $slug = $this->slug((string)($input['slug'] ?? ''));
        $parent = $input['parentId'] ?? null;
        if ($parent !== null && $parent !== '') {
            $stmt = $this->pdo->prepare('SELECT id FROM categories WHERE id=? AND is_active=1 LIMIT 1');
            $stmt->execute([(string)$parent]);
            if (!$stmt->fetchColumn()) throw new InvalidArgumentException('دسته‌بندی والد معتبر نیست.');
            $parent = (string)$parent;
        } else $parent = null;
        $filterAttributes = $this->arrayValue($input['filterAttributes'] ?? [], 30);
        foreach ($filterAttributes as &$attribute) $attribute = $this->text($attribute, 64, true);
        unset($attribute);
        return [
            'slug'=>$slug,'name'=>$this->text($input['name'] ?? '',120,true),
            'description'=>$this->text($input['description'] ?? '',600),
            'image'=>$this->safeMediaUrl((string)($input['image'] ?? ''),true),
            'layoutClass'=>$this->text($input['layoutClass'] ?? 'cat-tile--std',64),
            'parentId'=>$parent,'order'=>$this->nonNegativeInt($input['order'] ?? 0,'ترتیب'),
            'filterAttributes'=>$filterAttributes,
            'artPreset'=>$this->text($input['artPreset'] ?? '',100),
            'seo'=>$this->seo($input['seo'] ?? [])
        ];
    }

    private function assertUniqueProduct(string $id, string $code, string $slug): void
    {
        $stmt = $this->pdo->prepare('SELECT id FROM products WHERE (id=? OR code=? OR slug=?) AND id<>? LIMIT 1');
        $stmt->execute([$id,$code,$slug,$id]);
        if ($stmt->fetchColumn()) throw new RuntimeException('شناسه، کد یا نامک محصول تکراری است.', 409);
    }

    private function formatProduct(array $r): array
    {
        return [
            'id'=>(string)$r['id'],'code'=>(string)$r['code'],'slug'=>(string)$r['slug'],'title'=>(string)$r['title'],
            'category'=>(string)$r['category_id'],'material'=>$r['material'],'materialLabel'=>$r['material_label'],
            'productType'=>$r['product_type'],'price'=>(int)$r['price_toman'],'oldPrice'=>$r['old_price_toman'] === null ? null : (int)$r['old_price_toman'],
            'stock'=>(int)$r['stock'],'available'=>(bool)$r['is_available']&&(!(bool)$r['ready_to_ship']||(int)$r['stock']>0),'featured'=>(bool)$r['is_featured'],
            'isNew'=>(bool)$r['is_new'],'bestSeller'=>(bool)$r['is_best_seller'],'customizable'=>(bool)$r['is_customizable'],
            'masonryRatio'=>$r['masonry_ratio'],'image'=>$r['image_url'],'artPreset'=>$r['art_preset'],'gallery'=>$this->decode($r['gallery_json'],[]),
            'dimensions'=>$r['dimensions'],'weight'=>$r['weight'],'colors'=>$this->decode($r['colors_json'],[]),
            'sizes'=>$this->decode($r['sizes_json'],[]),'sizePrices'=>$this->decode($r['size_prices_json'],[]),
            'collections'=>$this->decode($r['collections_json'],[]),'description'=>$r['description'],'shippingNote'=>$r['shipping_note'],
            'readyToShip'=>(bool)$r['ready_to_ship'],'shippingDays'=>(int)$r['shipping_days'],'seo'=>$this->decode($r['seo_json'],[]),
            'sortOrder'=>(int)$r['sort_order'],'version'=>(int)$r['version']
        ];
    }

    private function formatCategory(array $r): array
    {
        return [
            'id'=>(string)$r['id'],'slug'=>(string)$r['slug'],'name'=>(string)$r['name'],'description'=>$r['description'],
            'image'=>$r['image_url'],'layoutClass'=>(string)$r['layout_class'],'parentId'=>$r['parent_id'],
            'order'=>(int)$r['sort_order'],'filterAttributes'=>$this->decode($r['filter_attributes'],[]),
            'artPreset'=>$r['art_preset'],'seo'=>$this->decode($r['seo_json'],[])
        ];
    }

    private function seo(mixed $value): array
    {
        if (!is_array($value)) throw new InvalidArgumentException('تنظیمات سئو معتبر نیست.');
        return [
            'seoTitle'=>$this->text($value['seoTitle'] ?? '',140),'metaDescription'=>$this->text($value['metaDescription'] ?? '',300),
            'focusKeyword'=>$this->text($value['focusKeyword'] ?? '',100),'canonicalUrl'=>$this->safeMediaUrl((string)($value['canonicalUrl'] ?? ''),true),
            'ogTitle'=>$this->text($value['ogTitle'] ?? '',140),'ogDescription'=>$this->text($value['ogDescription'] ?? '',300),
            'ogImage'=>$this->safeMediaUrl((string)($value['ogImage'] ?? ''),true),'imageAlt'=>$this->text($value['imageAlt'] ?? '',220),
            'robotsIndex'=>($value['robotsIndex'] ?? 'index') === 'noindex' ? 'noindex' : 'index',
            'robotsFollow'=>($value['robotsFollow'] ?? 'follow') === 'nofollow' ? 'nofollow' : 'follow'
        ];
    }

    private function text(mixed $value, int $max, bool $required = false): string
    {
        if (!is_scalar($value)) throw new InvalidArgumentException('مقدار متنی معتبر نیست.');
        $value = trim((string)$value);
        if ($required && $value === '') throw new InvalidArgumentException('تکمیل فیلدهای الزامی ضروری است.');
        if ($this->unicodeLength($value) > $max) throw new InvalidArgumentException('طول یکی از فیلدها بیش از حد مجاز است.');
        return $value;
    }

    private function slug(string $value): string
    {
        $value = trim($value);
        if ($value === '' || !preg_match('/^[\p{L}\p{N}]+(?:-[\p{L}\p{N}]+)*$/u', $value) || $this->unicodeLength($value) > 191) {
            throw new InvalidArgumentException('نامک محصول یا دسته‌بندی معتبر نیست.');
        }
        return $value;
    }

    private function normalizeId(string $value): string
    {
        $value = trim($value);
        if (!preg_match('/^[\\p{L}\\p{N}][\\p{L}\\p{N}_-]{1,63}$/u', $value)) throw new InvalidArgumentException('شناسه رکورد معتبر نیست.');
        return $value;
    }

    private function unicodeLength(string $value): int
    {
        $count = preg_match_all('/./us', $value);
        return $count === false ? strlen($value) : $count;
    }

    private function assertParentChain(string $categoryId, ?string $parentId): void
    {
        $seen = [$categoryId => true];
        $cursor = $parentId;
        while ($cursor !== null) {
            if (isset($seen[$cursor])) throw new InvalidArgumentException('ساختار والد و زیر‌دسته باعث ایجاد چرخه می‌شود.');
            $seen[$cursor] = true;
            $stmt = $this->pdo->prepare('SELECT parent_id FROM categories WHERE id=? AND is_active=1 LIMIT 1');
            $stmt->execute([$cursor]);
            $next = $stmt->fetchColumn();
            $cursor = $next === false || $next === null ? null : (string)$next;
        }
    }

    private function positiveInt(mixed $value, string $label): int
    {
        if (!is_numeric($value) || (float)$value !== (float)(int)$value || (int)$value < 1 || (float)$value > 9000000000000) throw new InvalidArgumentException($label . ' معتبر نیست.');
        return (int)$value;
    }

    private function nonNegativeInt(mixed $value, string $label): int
    {
        if (!is_numeric($value) || (float)$value !== (float)(int)$value || (int)$value < 0 || (float)$value > 2000000000) throw new InvalidArgumentException($label . ' معتبر نیست.');
        return (int)$value;
    }

    private function arrayValue(mixed $value, int $max): array
    {
        if (!is_array($value) || count($value) > $max) throw new InvalidArgumentException('ساختار داده ارسالی معتبر نیست.');
        return array_values($value);
    }

    private function safeMediaUrl(string $value, bool $allowEmpty = false): string
    {
        $value = trim($value);
        if ($value === '' && $allowEmpty) return '';
        if (str_starts_with($value, '/') && !str_starts_with($value, '//') && !str_contains($value, '..')) return $value;
        if (filter_var($value, FILTER_VALIDATE_URL) && strtolower((string)parse_url($value, PHP_URL_SCHEME)) === 'https') return $value;
        throw new InvalidArgumentException('نشانی تصویر یا لینک معتبر نیست.');
    }

    private function json(mixed $value): string
    {
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return $encoded;
    }

    private function decode(mixed $value, mixed $fallback): mixed
    {
        if (!is_string($value) || $value === '') return $fallback;
        $decoded = json_decode($value, true);
        return json_last_error() === JSON_ERROR_NONE ? $decoded : $fallback;
    }

    private function likeEscape(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($value));
    }
}
