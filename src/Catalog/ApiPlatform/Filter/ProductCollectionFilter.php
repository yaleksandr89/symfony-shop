<?php

declare(strict_types=1);

namespace App\Catalog\ApiPlatform\Filter;

use ApiPlatform\Doctrine\Orm\Filter\FilterInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\BackwardCompatibleFilterDescriptionTrait;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Parameter;
use App\Entity\Product;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\QueryBuilder;

final class ProductCollectionFilter implements FilterInterface
{
    use BackwardCompatibleFilterDescriptionTrait;

    // RU: Идентификатор категории хранится в PostgreSQL как знаковый INTEGER.
    // EN: The category identifier is stored as a signed PostgreSQL INTEGER.
    private const string MAX_CATEGORY_ID = '2147483647';

    public function apply(
        QueryBuilder $queryBuilder,
        QueryNameGeneratorInterface $queryNameGenerator,
        string $resourceClass,
        ?Operation $operation = null,
        array $context = [],
    ): void {
        $parameter = $context['parameter'] ?? null;
        if (Product::class !== $resourceClass || !$operation instanceof GetCollection || !$parameter instanceof Parameter) {
            return;
        }

        $alias = $queryBuilder->getRootAliases()[0];
        $value = $parameter->getValue();

        if ('isPublished' === $parameter->getKey()) {
            $published = match ($value) {
                'true', '1' => true,
                'false', '0' => false,
                default => null,
            };
            if (null !== $published) {
                $name = $queryNameGenerator->generateParameterName('isPublished');
                $queryBuilder->andWhere(sprintf('%s.isPublished = :%s', $alias, $name))
                    ->setParameter($name, $published);
            }

            return;
        }

        if ('category' !== $parameter->getKey() || '' === $value) {
            return;
        }

        $ids = [];
        foreach (is_array($value) ? $value : [$value] as $key => $entry) {
            if (!is_int($key) || (!is_string($entry) && !is_int($entry))) {
                continue;
            }

            $digits = ltrim((string) $entry, '0');
            $length = strlen($digits);
            if ($length > strlen(self::MAX_CATEGORY_ID) || 1 !== preg_match('/\\A[0-9]+\\z/', $digits)
                || ($length === strlen(self::MAX_CATEGORY_ID) && strcmp($digits, self::MAX_CATEGORY_ID) > 0)
            ) {
                $queryBuilder->andWhere('1 = 0');

                return;
            }

            $ids[] = (int) $digits;
        }

        if ([] !== $ids) {
            $name = $queryNameGenerator->generateParameterName('category');
            $queryBuilder->andWhere(sprintf('%s.category IN (:%s)', $alias, $name))
                ->setParameter($name, $ids, ArrayParameterType::INTEGER);
        }
    }
}
