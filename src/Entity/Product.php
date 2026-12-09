<?php

declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Parameter as OpenApiParameter;
use App\Catalog\ApiPlatform\Filter\ProductCollectionFilter;
use App\Catalog\Repository\ProductRepository;
use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\GeneratedValue;
use Doctrine\ORM\Mapping\HasLifecycleCallbacks;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\OneToMany;
use Doctrine\ORM\Mapping\PreUpdate;
use Doctrine\ORM\Mapping\Table;
use Gedmo\Mapping\Annotation\Slug;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV4;

#[Table(name: '`product`'),
    Entity(repositoryClass: ProductRepository::class)]
#[HasLifecycleCallbacks]
#[ApiResource(
    operations: [
        new GetCollection(
            normalizationContext: ['groups' => ['product:list']],
            name: 'api_products_get_collection',
            parameters: [
                'isPublished' => new QueryParameter(
                    schema: ['type' => 'boolean'],
                    openApi: new OpenApiParameter('isPublished', 'query', '', style: 'form', explode: false),
                    filter: ProductCollectionFilter::class,
                    property: 'isPublished',
                    description: '',
                    required: false,
                    constraints: [],
                    castToNativeType: false,
                ),
                'category' => new QueryParameter(
                    schema: ['type' => 'string'],
                    openApi: new OpenApiParameter('category', 'query', '', style: 'form', explode: false),
                    filter: ProductCollectionFilter::class,
                    property: 'category',
                    description: '',
                    required: false,
                    constraints: [],
                ),
                'category[]' => new QueryParameter(
                    schema: ['type' => 'array', 'items' => ['type' => 'string']],
                    openApi: new OpenApiParameter('category[]', 'query', '', style: 'form', explode: true),
                    property: 'category',
                    description: '',
                    required: false,
                    constraints: [],
                ),
            ],
        ),
        new Post(
            normalizationContext: ['groups' => ['product:list:write']],
            denormalizationContext: [
                'groups' => ['product:list:write'],
                'allow_extra_attributes' => false,
            ],
            security: "is_granted('ROLE_ADMIN')",
            name: 'api_products_post_collection',
        ),
        new Get(
            normalizationContext: ['groups' => ['product:item']],
            name: 'api_products_get_item',
        ),
        new Patch(
            inputFormats: ['json' => ['application/merge-patch+json']],
            normalizationContext: ['groups' => ['product:item:write']],
            denormalizationContext: [
                'groups' => ['product:item:write'],
                'allow_extra_attributes' => false,
            ],
            security: "is_granted('ROLE_ADMIN')",
            name: 'api_products_patch_item',
        ),
    ],
    formats: ['jsonld', 'json'],
    order: ['id' => 'DESC'],
    paginationClientItemsPerPage: true,
    paginationEnabled: true,
)]
class Product
{
    #[ApiProperty(identifier: false)]
    #[Id, GeneratedValue, Column(type: Types::INTEGER)]
    #[Groups(['product:list', 'order:item', 'cart_product:list', 'cart_product:item', 'cart:list', 'cart:item'])]
    protected ?int $id;

    #[ApiProperty(identifier: true)]
    #[Column(type: 'uuid')]
    #[Groups(['product:list', 'product:item', 'order:item', 'cart_product:list', 'cart_product:item', 'cart:list', 'cart:item'])]
    protected UuidV4 $uuid;

    #[Column(type: Types::STRING, length: 255)]
    #[Groups(['product:list', 'product:list:write', 'product:item', 'product:item:write', 'order:item', 'cart_product:list', 'cart_product:item', 'cart:list', 'cart:item'])]
    protected ?string $title;

    #[Column(type: Types::DECIMAL, precision: 15, scale: 2)]
    #[Groups(['product:list', 'product:list:write', 'product:item', 'product:item:write', 'order:item', 'cart_product:list', 'cart_product:item', 'cart:list', 'cart:item'])]
    protected ?string $price;

    #[Column(type: Types::INTEGER)]
    #[Groups(['product:list', 'product:list:write', 'product:item', 'product:item:write', 'order:item', 'cart_product:list', 'cart_product:item', 'cart:list', 'cart:item'])]
    protected ?int $quantity;

    #[Column(type: Types::DATETIME_IMMUTABLE)]
    protected DateTimeImmutable $createdAt;

    #[Column(type: Types::DATETIME_IMMUTABLE)]
    protected DateTimeImmutable $updatedAt;

    #[Column(type: Types::TEXT, nullable: true)]
    protected ?string $description;

    #[Column(type: Types::BOOLEAN)]
    protected bool $isPublished;

    #[Column(type: Types::BOOLEAN)]
    protected bool $isDeleted;

    #[Column(type: Types::BOOLEAN, options: ['default' => false])]
    #[Groups(['product:list', 'product:list:write', 'product:item', 'product:item:write'])]
    protected bool $isNew;

    #[Column(type: Types::BOOLEAN, options: ['default' => false])]
    #[Groups(['product:list', 'product:list:write', 'product:item', 'product:item:write'])]
    protected bool $isOnSale;

    /** @var Collection<int, ProductImage> */
    #[OneToMany(targetEntity: ProductImage::class, mappedBy: 'product', cascade: ['persist'], orphanRemoval: true)]
    #[Groups(['cart_product:list', 'cart_product:item', 'cart:list', 'cart:item'])]
    protected Collection $productImages;

    #[Slug(fields: ['title'])]
    #[Column(type: Types::STRING, length: 128, unique: true, nullable: true)]
    protected ?string $slug;

    #[ManyToOne(targetEntity: Category::class, inversedBy: 'products')]
    #[Groups(['product:list', 'product:list:write', 'product:item', 'product:item:write', 'order:item', 'cart_product:list', 'cart_product:item', 'cart:list', 'cart:item'])]
    protected ?Category $category;

    /** @var Collection<int, CartProduct> */
    #[OneToMany(targetEntity: CartProduct::class, mappedBy: 'product')]
    protected Collection $cartProducts;

    /** @var Collection<int, OrderProduct> */
    #[OneToMany(targetEntity: OrderProduct::class, mappedBy: 'product')]
    protected Collection $orderProducts;

    public function __construct()
    {
        $this->id = null;
        $this->uuid = Uuid::v4();
        $now = new DateTimeImmutable();
        $this->isDeleted = false;
        $this->isPublished = false;
        $this->isNew = false;
        $this->isOnSale = false;
        $this->createdAt = $now;
        $this->updatedAt = $now;
        $this->productImages = new ArrayCollection();
        $this->cartProducts = new ArrayCollection();
        $this->orderProducts = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUuid(): UuidV4
    {
        return $this->uuid;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function setTitle(string $title): static
    {
        $this->title = $title;

        return $this;
    }

    public function getPrice(): ?string
    {
        return $this->price;
    }

    public function setPrice(?string $price): static
    {
        $this->price = $price;

        return $this;
    }

    public function getQuantity(): ?int
    {
        return $this->quantity;
    }

    public function setQuantity(int $quantity): static
    {
        $this->quantity = $quantity;

        return $this;
    }

    public function getCreatedAt(): ?DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(DateTimeImmutable $createdAt): static
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(DateTimeImmutable $updatedAt): static
    {
        $this->updatedAt = $updatedAt;

        return $this;
    }

    #[PreUpdate]
    public function refreshUpdatedAt(): void
    {
        $this->updatedAt = new DateTimeImmutable();
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): static
    {
        $this->description = $description;

        return $this;
    }

    public function getIsPublished(): ?bool
    {
        return $this->isPublished;
    }

    public function setIsPublished(bool $isPublished): static
    {
        $this->isPublished = $isPublished;

        return $this;
    }

    public function getIsDeleted(): ?bool
    {
        return $this->isDeleted;
    }

    public function setIsDeleted(bool $isDeleted): static
    {
        $this->isDeleted = $isDeleted;

        return $this;
    }

    public function getIsNew(): bool
    {
        return $this->isNew;
    }

    public function setIsNew(bool $isNew): static
    {
        $this->isNew = $isNew;

        return $this;
    }

    public function getIsOnSale(): bool
    {
        return $this->isOnSale;
    }

    public function setIsOnSale(bool $isOnSale): static
    {
        $this->isOnSale = $isOnSale;

        return $this;
    }

    /** @return Collection<int, ProductImage> */
    public function getProductImages(): Collection
    {
        return $this->productImages;
    }

    public function addProductImage(ProductImage $productImage): static
    {
        if (!$this->productImages->contains($productImage)) {
            $this->productImages[] = $productImage;
            $productImage->setProduct($this);
        }

        return $this;
    }

    public function removeProductImage(ProductImage $productImage): static
    {
        // RU: Сбрасываем владеющую сторону связи, если она ещё не изменилась.
        // EN: set the owning side to null (unless already changed)
        if ($this->productImages->removeElement($productImage) && $productImage->getProduct() === $this) {
            $productImage->setProduct(null);
        }

        return $this;
    }

    public function getSlug(): ?string
    {
        return $this->slug;
    }

    public function setSlug(?string $slug): static
    {
        $this->slug = $slug;

        return $this;
    }

    public function getCategory(): ?Category
    {
        return $this->category;
    }

    public function setCategory(?Category $category): self
    {
        $this->category = $category;

        return $this;
    }

    /** @return Collection<int, CartProduct> */
    public function getCartProducts(): Collection
    {
        return $this->cartProducts;
    }

    /** @return Collection<int, OrderProduct> */
    public function getOrderProducts(): Collection
    {
        return $this->orderProducts;
    }
}
