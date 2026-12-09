<?php

declare(strict_types=1);

namespace App\Tests\Functional\Catalog\ApiPlatform;

use App\Account\Repository\UserRepository;
use App\Catalog\Repository\ProductRepository;
use App\Entity\Category;
use App\Entity\Product;
use App\Entity\ProductImage;
use App\Entity\User;
use App\Tests\TestUtils\Fixtures\UserFixtures;
use Doctrine\ORM\EntityManagerInterface;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\RouterInterface;

#[Group('functional')]
class ProductResourceTest extends \App\Tests\Functional\ApiPlatform\ResourceTestUtils
{
    /** @var string */
    protected string $uriKey = '/api/products';

    private const PRIVATE_FIELDS = [
        'createdAt',
        'updatedAt',
        'description',
        'isPublished',
        'isDeleted',
        'productImages',
        'slug',
        'cartProducts',
        'orderProducts',
    ];

    #[TestDox('Коллекция товаров возвращает публичные поля и пагинацию')]
    public function testGetProducts(): void
    {
        $client = self::createClient();
        $product = $this->getStableProduct('DESC');

        $client->request('GET', $this->uriKey . '?itemsPerPage=2', [], [], self::REQUEST_HEADERS);

        self::assertResponseStatusCodeSame(Response::HTTP_OK);

        $contentType = $client->getResponse()->headers->get('content-type');
        self::assertIsString($contentType);
        self::assertStringStartsWith('application/ld+json', $contentType);

        $document = $this->getResponseDecodedContent($client);
        self::assertSame('/api/contexts/Product', $document['@context']);
        self::assertSame('Collection', $document['@type']);
        self::assertIsArray($document['member']);
        self::assertCount(2, $document['member']);
        self::assertIsInt($document['totalItems']);
        self::assertGreaterThan(2, $document['totalItems']);
        self::assertIsArray($document['view']);
        self::assertSame('PartialCollectionView', $document['view']['@type']);
        self::assertArrayHasKey('first', $document['view']);
        self::assertArrayHasKey('last', $document['view']);
        self::assertSame('/api/products{?isPublished,category,category[]}', $document['search']['template']);
        self::assertSame('BasicRepresentation', $document['search']['variableRepresentation']);
        self::assertSame([
            ['@type' => 'IriTemplateMapping', 'variable' => 'isPublished', 'property' => 'isPublished', 'required' => false],
            ['@type' => 'IriTemplateMapping', 'variable' => 'category', 'property' => 'category', 'required' => false],
            ['@type' => 'IriTemplateMapping', 'variable' => 'category[]', 'property' => 'category', 'required' => false],
        ], $document['search']['mapping']);

        $expectedIri = $this->uriKey . '/' . $product->getUuid();
        $member = $this->findMemberByIri($document['member'], $expectedIri);

        self::assertSame('Product', $member['@type']);
        self::assertSame($product->getId(), $member['id']);
        self::assertSame((string) $product->getUuid(), $member['uuid']);
        self::assertSame($product->getTitle(), $member['title']);
        self::assertSame($product->getPrice(), $member['price']);
        self::assertSame($product->getQuantity(), $member['quantity']);
        self::assertSame($product->getIsNew(), $member['isNew']);
        self::assertSame($product->getIsOnSale(), $member['isOnSale']);
        self::assertSame($product->getCategory()?->getId(), $member['category']['id']);
        self::assertSame($product->getCategory()?->getTitle(), $member['category']['title']);
        $this->assertPrivateFieldsAreAbsent($member);
    }

    #[TestDox('Карточка товара возвращает публичные поля без внутреннего идентификатора')]
    public function testGetProduct(): void
    {
        $client = self::createClient();
        $product = $this->getStableProduct();

        $uri = $this->uriKey . '/' . $product->getUuid();

        $client->request('GET', $uri, [], [], self::REQUEST_HEADERS);

        self::assertResponseStatusCodeSame(Response::HTTP_OK);

        $document = $this->getResponseDecodedContent($client);
        self::assertSame('/api/contexts/Product', $document['@context']);
        self::assertSame($uri, $document['@id']);
        self::assertSame('Product', $document['@type']);
        self::assertSame((string) $product->getUuid(), $document['uuid']);
        self::assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D',
            $document['uuid'],
        );
        self::assertStringEndsWith('/' . $document['uuid'], $document['@id']);
        self::assertSame($product->getTitle(), $document['title']);
        self::assertSame($product->getPrice(), $document['price']);
        self::assertSame($product->getQuantity(), $document['quantity']);
        self::assertSame($product->getIsNew(), $document['isNew']);
        self::assertSame($product->getIsOnSale(), $document['isOnSale']);
        self::assertSame($product->getCategory()?->getId(), $document['category']['id']);
        self::assertSame($product->getCategory()?->getTitle(), $document['category']['title']);
        self::assertArrayNotHasKey('id', $document);
        $this->assertPrivateFieldsAreAbsent($document);
    }

    #[TestDox('Анонимный пользователь видит только опубликованные и не удалённые товары')]
    public function testAnonymousProductVisibility(): void
    {
        $client = self::createClient();
        $published = $this->createProduct('Published product', true);
        $unpublished = $this->createProduct('Unpublished product');
        $deleted = $this->createProduct('Deleted product', true, true);

        $client->request('GET', $this->uriKey . '?itemsPerPage=100', [], [], self::REQUEST_HEADERS);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        $iris = array_column($this->getResponseDecodedContent($client)['member'], '@id');
        self::assertContains($this->uriKey . '/' . $published->getUuid(), $iris);
        self::assertNotContains($this->uriKey . '/' . $unpublished->getUuid(), $iris);
        self::assertNotContains($this->uriKey . '/' . $deleted->getUuid(), $iris);

        $client->request('GET', $this->uriKey . '/' . $published->getUuid(), [], [], self::REQUEST_HEADERS);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);

        foreach ([$unpublished, $deleted] as $product) {
            $client->request('GET', $this->uriKey . '/' . $product->getUuid(), [], [], self::REQUEST_HEADERS);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        }

        $client->request('GET', $this->uriKey . '?isPublished=false', [], [], self::REQUEST_HEADERS);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertSame([], $this->getResponseDecodedContent($client)['member']);
    }

    #[TestDox('Обычный пользователь видит только опубликованные и не удалённые товары')]
    public function testRegularUserProductVisibility(): void
    {
        $client = self::createClient();
        $published = $this->createProduct('User published product', true);
        $unpublished = $this->createProduct('User unpublished product');
        $deleted = $this->createProduct('User deleted product', true, true);
        $client->loginUser($this->getUser(UserFixtures::USER_1_EMAIL), 'website');

        $client->request('GET', $this->uriKey . '/' . $published->getUuid(), [], [], self::REQUEST_HEADERS);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);

        foreach ([$unpublished, $deleted] as $product) {
            $client->request('GET', $this->uriKey . '/' . $product->getUuid(), [], [], self::REQUEST_HEADERS);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        }

        $client->request('GET', $this->uriKey . '?isPublished=false', [], [], self::REQUEST_HEADERS);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertSame([], $this->getResponseDecodedContent($client)['member']);
    }

    #[TestDox('Администратор читает и изменяет черновик, но не удалённый товар')]
    public function testAdminCanReadAndPatchUnpublishedProductButNotDeletedProduct(): void
    {
        $client = self::createClient();
        $unpublished = $this->createProduct('Admin unpublished product');
        $deleted = $this->createProduct('Admin deleted product', true, true);
        $client->loginUser($this->getUser(UserFixtures::USER_ADMIN_1_EMAIL), 'website');

        $client->request('GET', $this->uriKey . '?isPublished=false', [], [], self::REQUEST_HEADERS);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertContains(
            $this->uriKey . '/' . $unpublished->getUuid(),
            array_column($this->getResponseDecodedContent($client)['member'], '@id'),
        );

        $uri = $this->uriKey . '/' . $unpublished->getUuid();
        $client->request('GET', $uri, [], [], self::REQUEST_HEADERS);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);

        $client->request('PATCH', $uri, [], [], self::REQUEST_HEADERS_PATCH, json_encode(['title' => 'Updated admin draft'], JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        $document = $this->getResponseDecodedContent($client);
        self::assertSame('Updated admin draft', $document['title']);

        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $reloaded = self::getContainer()->get(ProductRepository::class)->findOneBy([
            'uuid' => (string) $unpublished->getUuid(),
        ]);
        self::assertInstanceOf(Product::class, $reloaded);
        self::assertSame('Updated admin draft', $reloaded->getTitle());

        $client->request('GET', $this->uriKey . '/' . $deleted->getUuid(), [], [], self::REQUEST_HEADERS);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    #[TestDox('Администратор создаёт товар с переданными публичными полями')]
    public function testCreatedProductWithAccess(): void
    {
        $client = self::createClient();
        $user = $this->getUser(UserFixtures::USER_ADMIN_1_EMAIL);
        $client->loginUser($user, 'website');

        $productCount = self::getContainer()->get(ProductRepository::class)->count([]);

        $context = [
            'title' => 'New product',
            'price' => '100',
            'quantity' => 5,
            'isNew' => true,
            'isOnSale' => false,
            'category' => null,
        ];

        $client->request(
            'POST',
            $this->uriKey,
            [],
            [],
            self::REQUEST_HEADERS,
            json_encode($context, JSON_THROW_ON_ERROR),
        );

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $document = $this->getResponseDecodedContent($client);
        self::assertSame('Product', $document['@type']);
        self::assertStringStartsWith($this->uriKey . '/', $document['@id']);
        self::assertSame($context['title'], $document['title']);
        self::assertSame($context['price'], $document['price']);
        self::assertSame(5, $document['quantity']);
        self::assertTrue($document['isNew']);
        self::assertFalse($document['isOnSale']);
        self::assertResponseHeaderSame('location', $document['@id']);
        self::assertSame(
            $productCount + 1,
            self::getContainer()->get(ProductRepository::class)->count([]),
        );

        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $created = self::getContainer()->get(ProductRepository::class)->findOneBy([
            'uuid' => basename($document['@id']),
        ]);
        self::assertInstanceOf(Product::class, $created);
        self::assertSame($context['title'], $created->getTitle());
        self::assertSame($context['price'], $created->getPrice());
        self::assertSame(5, $created->getQuantity());
        self::assertTrue($created->getIsNew());
        self::assertFalse($created->getIsOnSale());
        self::assertFalse($created->getIsPublished());
        self::assertFalse($created->getIsDeleted());
        self::assertNull($created->getCategory());
    }

    #[TestDox('Обычный пользователь не создаёт товар')]
    public function testCreatedProductWithoutAccess(): void
    {
        $client = self::createClient();
        $user = $this->getUser(UserFixtures::USER_1_EMAIL);
        $client->loginUser($user, 'website');

        $productCount = self::getContainer()->get(ProductRepository::class)->count([]);

        $context = [
            'title' => 'Forbidden product',
            'price' => '100',
            'quantity' => 5,
        ];

        $client->request(
            'POST',
            $this->uriKey,
            [],
            [],
            self::REQUEST_HEADERS,
            json_encode($context, JSON_THROW_ON_ERROR),
        );

        $this->assertSecurityProblem($client, Response::HTTP_FORBIDDEN);
        self::assertSame(
            $productCount,
            self::getContainer()->get(ProductRepository::class)->count([]),
        );
    }

    #[TestDox('Анонимный пользователь не создаёт товар')]
    public function testAnonymousUserCannotCreateProduct(): void
    {
        $client = self::createClient();
        $productCount = self::getContainer()->get(ProductRepository::class)->count([]);

        $context = [
            'title' => 'Anonymous product',
            'price' => '100',
            'quantity' => 5,
        ];

        $client->request(
            'POST',
            $this->uriKey,
            [],
            [],
            self::REQUEST_HEADERS,
            json_encode($context, JSON_THROW_ON_ERROR),
        );

        $this->assertSecurityProblem($client, Response::HTTP_UNAUTHORIZED);
        self::assertSame(
            $productCount,
            self::getContainer()->get(ProductRepository::class)->count([]),
        );
    }

    #[TestDox('Администратор изменяет разрешённые поля товара')]
    public function testPathProductWithAccess(): void
    {
        $client = self::createClient();
        $product = $this->getStableProduct();
        $user = $this->getUser(UserFixtures::USER_ADMIN_1_EMAIL);

        $client->loginUser($user, 'website');

        $uri = $this->uriKey . '/' . $product->getUuid();
        $context = [
            'title' => 'Update product',
            'isNew' => true,
            'isOnSale' => true,
        ];

        $client->request(
            'PATCH',
            $uri,
            [],
            [],
            self::REQUEST_HEADERS_PATCH,
            json_encode($context, JSON_THROW_ON_ERROR),
        );

        self::assertResponseStatusCodeSame(Response::HTTP_OK);

        $document = $this->getResponseDecodedContent($client);
        self::assertSame($uri, $document['@id']);
        self::assertSame('Product', $document['@type']);
        self::assertSame($context['title'], $document['title']);
        self::assertTrue($document['isNew']);
        self::assertTrue($document['isOnSale']);

        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $updatedProduct = self::getContainer()->get(ProductRepository::class)->findOneBy([
            'uuid' => (string) $product->getUuid(),
        ]);
        self::assertInstanceOf(Product::class, $updatedProduct);
        self::assertSame($context['title'], $updatedProduct->getTitle());
        self::assertTrue($updatedProduct->getIsNew());
        self::assertTrue($updatedProduct->getIsOnSale());
    }

    #[DataProvider('forbiddenProductFields')]
    #[TestDox('POST отклоняет неизвестные и системные поля товара без записи')]
    public function testPostRejectsFieldsOutsideWriteContract(string $field, mixed $value): void
    {
        $client = self::createClient();
        $client->loginUser($this->getUser(UserFixtures::USER_ADMIN_1_EMAIL), 'website');
        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $productCount = $entityManager->getRepository(Product::class)->count([]);
        $imageCount = $entityManager->getRepository(ProductImage::class)->count([]);

        $client->request('POST', $this->uriKey, [], [], self::REQUEST_HEADERS, json_encode([
            'title' => 'Rejected product',
            'price' => '10.00',
            'quantity' => 1,
            $field => $value,
        ], JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        self::assertSame($productCount, $entityManager->getRepository(Product::class)->count([]));
        self::assertSame($imageCount, $entityManager->getRepository(ProductImage::class)->count([]));
    }

    #[DataProvider('forbiddenProductFields')]
    #[TestDox('PATCH отклоняет неизвестные и системные поля без частичного изменения товара')]
    public function testPatchRejectsFieldsOutsideWriteContract(string $field, mixed $value): void
    {
        $client = self::createClient();
        $client->loginUser($this->getUser(UserFixtures::USER_ADMIN_1_EMAIL), 'website');
        $product = $this->getStableProduct();
        $uuid = (string) $product->getUuid();
        $before = $this->productSnapshot($uuid);

        $client->request('PATCH', $this->uriKey . '/' . $uuid, [], [], self::REQUEST_HEADERS_PATCH, json_encode([
            'title' => 'Rejected update',
            $field => $value,
        ], JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        self::assertSame($before, $this->productSnapshot($uuid));
    }

    #[TestDox('Создание товара не позволяет внедрить изображения или изменить файлы')]
    public function testPostRejectsImageInjectionWithoutPersistenceOrFileChanges(): void
    {
        $client = self::createClient();
        $client->loginUser($this->getUser(UserFixtures::USER_ADMIN_1_EMAIL), 'website');
        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $productCount = $entityManager->getRepository(Product::class)->count([]);
        $imageCount = $entityManager->getRepository(ProductImage::class)->count([]);
        $files = $this->uploadSnapshot();

        $client->request('POST', $this->uriKey, [], [], self::REQUEST_HEADERS, json_encode([
            'title' => 'Rejected image product',
            'price' => '10.00',
            'quantity' => 1,
            'productImages' => [[
                'filenameBig' => 'injected_big.jpg',
                'filenameMiddle' => 'injected_middle.jpg',
                'filenameSmall' => 'injected_small.jpg',
            ]],
        ], JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        self::assertSame($productCount, $entityManager->getRepository(Product::class)->count([]));
        self::assertSame($imageCount, $entityManager->getRepository(ProductImage::class)->count([]));
        self::assertSame($files, $this->uploadSnapshot());
    }

    #[TestDox('PATCH не удаляет изображения товара и не изменяет файлы через запрещённую связь')]
    public function testPatchRejectsImageRemovalWithoutPersistenceOrFileChanges(): void
    {
        $client = self::createClient();
        $client->loginUser($this->getUser(UserFixtures::USER_ADMIN_1_EMAIL), 'website');
        $product = $this->createProduct('Protected image product');
        $image = new ProductImage()
            ->setFilenameBig('protected_big.jpg')
            ->setFilenameMiddle('protected_middle.jpg')
            ->setFilenameSmall('protected_small.jpg');
        $product->addProductImage($image);
        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->flush();
        $imageCount = $entityManager->getRepository(ProductImage::class)->count([]);
        $uuid = (string) $product->getUuid();
        $before = $this->productSnapshot($uuid);
        $files = $this->uploadSnapshot();

        $client->request('PATCH', $this->uriKey . '/' . $uuid, [], [], self::REQUEST_HEADERS_PATCH, json_encode([
            'title' => 'Rejected image removal',
            'productImages' => [],
        ], JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        self::assertSame($before, $this->productSnapshot($uuid));
        self::assertSame($imageCount, self::getContainer()->get(EntityManagerInterface::class)->getRepository(ProductImage::class)->count([]));
        self::assertSame($files, $this->uploadSnapshot());
    }

    #[TestDox('OpenAPI разрешает только согласованные поля создания и изменения товара')]
    public function testOpenApiProductWriteSchemasExposeOnlyAllowedFields(): void
    {
        $client = self::createClient();
        $client->request('GET', '/api/docs.jsonopenapi', [], [], ['HTTP_ACCEPT' => 'application/vnd.openapi+json']);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        $document = $this->getResponseDecodedContent($client);

        $filterNames = ['isPublished', 'category', 'category[]'];
        $filters = [];
        foreach ($document['paths'][$this->uriKey]['get']['parameters'] as $parameter) {
            if (in_array($parameter['name'], $filterNames, true)) {
                $filters[] = [$parameter['name'], $parameter['in'], $parameter['required'], $parameter['schema'], $parameter['style'], $parameter['explode']];
            }
        }
        self::assertSame([
            ['isPublished', 'query', false, ['type' => 'boolean'], 'form', false],
            ['category', 'query', false, ['type' => 'string'], 'form', false],
            ['category[]', 'query', false, ['type' => 'array', 'items' => ['type' => 'string']], 'form', true],
        ], $filters);
        foreach ([[$this->uriKey, 'post'], [$this->uriKey . '/{uuid}', 'get'], [$this->uriKey . '/{uuid}', 'patch']] as [$path, $method]) {
            self::assertSame([], array_intersect($filterNames, array_column($document['paths'][$path][$method]['parameters'] ?? [], 'name')));
        }

        foreach (['post', 'patch'] as $method) {
            $path = 'post' === $method ? $this->uriKey : $this->uriKey . '/{uuid}';
            $contentType = 'post' === $method ? 'application/json' : 'application/merge-patch+json';
            $reference = $document['paths'][$path][$method]['requestBody']['content'][$contentType]['schema']['$ref'];
            $schema = $document['components']['schemas'][substr($reference, strlen('#/components/schemas/'))];
            $properties = array_keys($schema['properties']);
            sort($properties);
            self::assertSame(['category', 'isNew', 'isOnSale', 'price', 'quantity', 'title'], $properties);
        }
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function forbiddenProductFields(): iterable
    {
        yield 'unknown' => ['unexpected', true];
        yield 'deleted' => ['isDeleted', true];
        yield 'published' => ['isPublished', true];
        yield 'created at' => ['createdAt', '2000-01-01T00:00:00+00:00'];
        yield 'updated at' => ['updatedAt', '2000-01-01T00:00:00+00:00'];
        yield 'slug' => ['slug', 'injected-slug'];
    }

    /** @return array<string, mixed> */
    private function productSnapshot(string $uuid): array
    {
        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $product = $entityManager->getRepository(Product::class)->findOneBy(['uuid' => $uuid]);
        self::assertInstanceOf(Product::class, $product);
        $images = [];
        foreach ($product->getProductImages() as $image) {
            $images[$image->getId() ?? self::fail('Fixture image has no ID.')] = [
                $image->getProduct()?->getId(),
                $image->getFilenameBig(),
                $image->getFilenameMiddle(),
                $image->getFilenameSmall(),
            ];
        }
        ksort($images);

        return [
            'count' => $entityManager->getRepository(Product::class)->count([]),
            'id' => $product->getId(),
            'uuid' => (string) $product->getUuid(),
            'title' => $product->getTitle(),
            'price' => $product->getPrice(),
            'quantity' => $product->getQuantity(),
            'category' => $product->getCategory()?->getId(),
            'description' => $product->getDescription(),
            'createdAt' => $product->getCreatedAt()?->format(DATE_ATOM),
            'updatedAt' => $product->getUpdatedAt()->format(DATE_ATOM),
            'slug' => $product->getSlug(),
            'isPublished' => $product->getIsPublished(),
            'isDeleted' => $product->getIsDeleted(),
            'isNew' => $product->getIsNew(),
            'isOnSale' => $product->getIsOnSale(),
            'images' => $images,
        ];
    }

    /** @return array<string, string> */
    private function uploadSnapshot(): array
    {
        $snapshot = [];
        foreach (['uploads_dir', 'uploads_temp_dir'] as $parameter) {
            $directory = self::getContainer()->getParameter($parameter);
            if (!is_dir($directory)) {
                $snapshot[$directory] = 'absent';
                continue;
            }
            $snapshot[$directory] = 'directory';
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST,
            );
            foreach ($iterator as $file) {
                if ($file->isDir()) {
                    $snapshot[$file->getPathname()] = 'directory';
                    continue;
                }
                $hash = hash_file('sha256', $file->getPathname());
                self::assertIsString($hash);
                $snapshot[$file->getPathname()] = $hash;
            }
        }
        ksort($snapshot);

        return $snapshot;
    }

    #[TestDox('Обычный пользователь не изменяет товар')]
    public function testPathProductWithoutAccess(): void
    {
        $client = self::createClient();
        $product = $this->getStableProduct();
        $originalTitle = $product->getTitle();
        $uuid = (string) $product->getUuid();
        $user = $this->getUser(UserFixtures::USER_1_EMAIL);

        $client->loginUser($user, 'website');

        $uri = $this->uriKey . '/' . $product->getUuid();
        $context = [
            'title' => 'Update product',
        ];

        $client->request(
            'PATCH',
            $uri,
            [],
            [],
            self::REQUEST_HEADERS_PATCH,
            json_encode($context, JSON_THROW_ON_ERROR),
        );

        $this->assertSecurityProblem($client, Response::HTTP_FORBIDDEN);

        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $unchangedProduct = self::getContainer()->get(ProductRepository::class)->findOneBy(['uuid' => $uuid]);
        self::assertInstanceOf(Product::class, $unchangedProduct);
        self::assertSame($originalTitle, $unchangedProduct->getTitle());
    }

    #[TestDox('Фильтр категорий принимает целые идентификаторы и отклоняет весь список при недопустимом значении')]
    public function testProductCategoryFilterAcceptsIntegerIdsAndRejectsAnInvalidSelection(): void
    {
        $client = self::createClient();
        /** @var RouterInterface $router */
        $router = self::getContainer()->get(RouterInterface::class);
        self::assertNull($router->getRouteCollection()->get('api_categories_get_item'));
        $suffix = str_replace('.', '', uniqid('', true));
        $selectedCategory = new Category()->setTitle('Filtered category ' . $suffix);
        $otherCategory = new Category()->setTitle('Other category ' . $suffix);
        $selectedProduct = new Product()
            ->setTitle('Selected product ' . $suffix)
            ->setPrice('10.00')
            ->setQuantity(1)
            ->setIsPublished(true)
            ->setCategory($selectedCategory);
        $otherProduct = new Product()
            ->setTitle('Other product ' . $suffix)
            ->setPrice('10.00')
            ->setQuantity(1)
            ->setIsPublished(true)
            ->setCategory($otherCategory);
        $draft = new Product()
            ->setTitle('Draft product ' . $suffix)
            ->setPrice('10.00')
            ->setQuantity(1)
            ->setCategory($selectedCategory);
        $deleted = new Product()
            ->setTitle('Deleted product ' . $suffix)
            ->setPrice('10.00')
            ->setQuantity(1)
            ->setIsPublished(true)
            ->setIsDeleted(true)
            ->setCategory($selectedCategory);
        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        foreach ([$selectedCategory, $otherCategory, $selectedProduct, $otherProduct, $draft, $deleted] as $entity) {
            $entityManager->persist($entity);
        }
        $entityManager->flush();

        $selectedCategoryId = $selectedCategory->getId();
        self::assertIsInt($selectedCategoryId);
        $selectedProductIri = $this->uriKey . '/' . $selectedProduct->getUuid();
        $otherProductIri = $this->uriKey . '/' . $otherProduct->getUuid();

        $client->request('GET', $this->uriKey . '?category=' . $selectedCategoryId . '&isPublished=true&itemsPerPage=100', [], [], self::REQUEST_HEADERS);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        $numericDocument = $this->getResponseDecodedContent($client);
        $numericIris = array_column($numericDocument['member'], '@id');
        self::assertContains($selectedProductIri, $numericIris);
        self::assertNotContains($otherProductIri, $numericIris);

        $numericProduct = $this->findMemberByIri($numericDocument['member'], $selectedProductIri);
        self::assertSame($selectedCategoryId, $numericProduct['category']['id']);
        self::assertSame($selectedCategory->getTitle(), $numericProduct['category']['title']);
        $this->assertPrivateFieldsAreAbsent($numericProduct);

        $otherCategoryId = $otherCategory->getId();
        $list = 'category[]=' . $selectedCategoryId . '&category[3]=' . $otherCategoryId;
        $accepted = [
            'category=000' . $selectedCategoryId => [$selectedProductIri],
            'category[]=' . $selectedCategoryId . '&category[x]=bad&category[2][]=bad' => [$selectedProductIri],
            $list . '&isPublished=1' => [$otherProductIri, $selectedProductIri],
        ];
        foreach ($accepted as $query => $expectedIris) {
            $client->request('GET', $this->uriKey . '?' . $query, [], [], self::REQUEST_HEADERS);
            self::assertResponseStatusCodeSame(Response::HTTP_OK);
            self::assertSame($expectedIris, array_column($this->getResponseDecodedContent($client)['member'], '@id'));
        }

        $client->request('GET', $this->uriKey . '?' . $list . '&itemsPerPage=1', [], [], self::REQUEST_HEADERS);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        $page = $this->getResponseDecodedContent($client);
        self::assertSame(2, $page['totalItems']);
        self::assertSame([$otherProductIri], array_column($page['member'], '@id'));

        $client->request('GET', $this->uriKey, [], [], self::REQUEST_HEADERS);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        $unfilteredIris = array_column($this->getResponseDecodedContent($client)['member'], '@id');
        foreach (['category=', 'category[x]=bad&category[2][]=bad'] as $query) {
            $client->request('GET', $this->uriKey . '?' . $query, [], [], self::REQUEST_HEADERS);
            self::assertResponseStatusCodeSame(Response::HTTP_OK);
            self::assertSame($unfilteredIris, array_column($this->getResponseDecodedContent($client)['member'], '@id'));
        }

        foreach ([
            'category=2147483647',
            'category=2147483648',
            'category=9223372036854775808',
            'category=0',
            'category=-1',
            'category=' . $selectedCategoryId . '.0',
            'category=' . $selectedCategoryId . 'e0',
            'category=' . rawurlencode($selectedProductIri),
            'category=' . rawurlencode('/api/categories/' . $selectedCategoryId),
            $list . '&category[]=bad',
            $list . '&category[]=',
        ] as $query) {
            $client->request('GET', $this->uriKey . '?' . $query, [], [], self::REQUEST_HEADERS);
            self::assertResponseStatusCodeSame(Response::HTTP_OK);
            $result = $this->getResponseDecodedContent($client);
            self::assertSame(0, $result['totalItems'], $query);
            self::assertSame([], $result['member']);
        }

        $client->loginUser($this->getUser(UserFixtures::USER_1_EMAIL), 'website');
        $client->request('GET', $this->uriKey . '?' . $list . '&isPublished=0', [], [], self::REQUEST_HEADERS);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertSame([], $this->getResponseDecodedContent($client)['member']);

        $client->loginUser($this->getUser(UserFixtures::USER_ADMIN_1_EMAIL), 'website');
        $draftIri = $this->uriKey . '/' . $draft->getUuid();
        foreach ([
            'isPublished=0' => [$draftIri],
            'isPublished=1' => [$otherProductIri, $selectedProductIri],
            'isPublished=FALSE' => [$draftIri, $otherProductIri, $selectedProductIri],
            'isPublished[]=true' => [$draftIri, $otherProductIri, $selectedProductIri],
        ] as $query => $expectedIris) {
            $client->request('GET', $this->uriKey . '?' . $list . '&' . $query, [], [], self::REQUEST_HEADERS);
            self::assertResponseStatusCodeSame(Response::HTTP_OK);
            self::assertSame($expectedIris, array_column($this->getResponseDecodedContent($client)['member'], '@id'));
        }
        $client->request('GET', $this->uriKey . '?' . $list . '&category[]=bad&isPublished=false', [], [], self::REQUEST_HEADERS);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);
        self::assertSame([], $this->getResponseDecodedContent($client)['member']);
    }

    private function getStableProduct(string $order = 'ASC'): Product
    {
        $product = self::getContainer()->get(ProductRepository::class)->findOneBy([], ['id' => $order]);

        self::assertInstanceOf(Product::class, $product);

        return $product;
    }

    private function getUser(string $email): User
    {
        $user = self::getContainer()->get(UserRepository::class)->findOneBy(['email' => $email]);

        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function createProduct(string $title, bool $isPublished = false, bool $isDeleted = false): Product
    {
        $product = new Product()
            ->setTitle($title . ' ' . uniqid('', true))
            ->setPrice('10.00')
            ->setQuantity(1)
            ->setIsPublished($isPublished)
            ->setIsDeleted($isDeleted);
        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($product);
        $entityManager->flush();

        return $product;
    }

    /**
     * @param array<int, array<string, mixed>> $members
     *
     * @return array<string, mixed>
     */
    private function findMemberByIri(array $members, string $iri): array
    {
        foreach ($members as $member) {
            if (($member['@id'] ?? null) === $iri) {
                return $member;
            }
        }

        self::fail(sprintf('Product with IRI "%s" was not found in the collection.', $iri));
    }

    /**
     * @param array<string, mixed> $document
     */
    private function assertPrivateFieldsAreAbsent(array $document): void
    {
        foreach (self::PRIVATE_FIELDS as $field) {
            self::assertArrayNotHasKey($field, $document);
        }
    }
}
