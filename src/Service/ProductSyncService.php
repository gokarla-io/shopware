<?php

declare(strict_types=1);

namespace Karla\Delivery\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class ProductSyncService
{
    /**
     * @codeCoverageIgnore Simple dependency injection constructor
     */
    public function __construct(
        private EntityRepository $productRepository,
        private HttpClientInterface $httpClient,
        private SystemConfigService $systemConfigService,
        private LoggerInterface $logger,
        private Connection $connection
    ) {
    }

    /** @return list<string>|null Null preserves legacy unscoped catalog synchronization. */
    public function getSalesChannelIds(): ?array
    {
        if (! $this->systemConfigService->get('KarlaDelivery.config.salesChannelMapping') && ! $this->connection->fetchOne(
            "SELECT 1 FROM system_config WHERE sales_channel_id IS NOT NULL AND configuration_key IN
                ('KarlaDelivery.config.shopSlug', 'KarlaDelivery.config.productSyncEnabled') LIMIT 1",
        )) {
            return null;
        }

        return $this->connection->fetchFirstColumn('SELECT LOWER(HEX(id)) FROM sales_channel');
    }

    public function getShopSlug(?string $salesChannelId): string
    {
        $slug = (string) $this->systemConfigService->get('KarlaDelivery.config.shopSlug', $salesChannelId);
        foreach (explode(',', (string) $this->systemConfigService->get('KarlaDelivery.config.salesChannelMapping')) as $pair) {
            $mapping = array_map('trim', explode(':', $pair));
            if ($salesChannelId && count($mapping) === 2 && $mapping[0] === $salesChannelId && $mapping[1] !== '') {
                $slug = $mapping[1];
            }
        }

        return $slug;
    }

    public function scopeCriteria(Criteria $criteria, ?string $salesChannelId): void
    {
        if ($salesChannelId !== null) {
            $criteria->addFilter(new EqualsFilter('visibilities.salesChannelId', $salesChannelId));
        }
    }

    public function hasVariants(string $productId): bool
    {
        return (bool) $this->connection->fetchOne(
            'SELECT 1 FROM product WHERE parent_id = ? AND version_id = ? LIMIT 1',
            [Uuid::fromHexToBytes($productId), Uuid::fromHexToBytes(Defaults::LIVE_VERSION)]
        );
    }

    /**
     * Sync a batch of products using bulk API
     * Fetches products from DB and sends them in a single bulk API request
     * Returns true if there are more products to sync
     */
    public function syncProductBatch(int $offset, int $limit, ?string $salesChannelId = null): bool
    {
        $context = Context::createDefaultContext();
        $context->setConsiderInheritance($salesChannelId !== null);

        $criteria = new Criteria();
        $criteria->setOffset($offset);
        $criteria->setLimit($limit);
        $this->scopeCriteria($criteria, $salesChannelId);
        $criteria->setTotalCountMode(Criteria::TOTAL_COUNT_MODE_EXACT);

        // Only sync active products
        $criteria->addFilter(new EqualsFilter('active', true));

        // Load associations
        $criteria->addAssociations([
            'cover.media',
            'translations.language.locale',  // Need locale for translation language codes
        ]);

        // The page mixes parents, standalone products and variants
        $productsResult = $this->productRepository->search($criteria, $context);

        if ($productsResult->count() === 0) {
            return false;
        }

        // Convert to array so we can iterate multiple times
        /** @var array<ProductEntity> $products */
        $products = $productsResult->getElements();

        // Now query for ALL variants separately
        // We need to get variants where parentId is one of the parent product IDs
        $parentIds = [];
        $productDebug = [];

        /** @var ProductEntity $product */
        foreach ($products as $product) {
            $parentId = $product->getParentId();
            $childCount = $product->getChildCount();

            $productDebug[] = [
                'number' => $product->getProductNumber(),
                'id' => $product->getId(),
                'parent_id' => $parentId,
                'child_count' => $childCount,
                'has_parent' => $parentId !== null,
                'is_parent' => $parentId === null && $childCount > 0,
            ];

            if ($parentId === null && $childCount > 0) {
                $parentIds[] = $product->getId();
            }
        }

        $this->logger->debug('Analyzing products for variants', [
            'component' => 'product.bulk_sync',
            'total_products' => count($products),
            'parent_ids_found' => count($parentIds),
            'products' => $productDebug,
        ]);

        $allVariants = [];
        if (count($parentIds) > 0) {
            // Shopware's repository blocks variant queries, so we query variant IDs directly from DB
            // then load them using Criteria (which Shopware allows for specific IDs)

            // Convert parent IDs to binary for SQL query (remove dashes first)
            $parentIdsBinary = array_map(fn ($id) => hex2bin(str_replace('-', '', $id)), $parentIds);

            // First check what version_id the parents have
            $parentCheck = 'SELECT LOWER(HEX(id)) as id, product_number, HEX(version_id) as version_id
                           FROM product
                           WHERE id IN (?)';
            $parentInfo = $this->connection->fetchAllAssociative(
                $parentCheck,
                [$parentIdsBinary],
                [\Doctrine\DBAL\ArrayParameterType::BINARY]
            );

            $this->logger->debug('Querying variant IDs from database', [
                'component' => 'product.bulk_sync',
                'parent_ids' => $parentIds,
                'parent_count' => count($parentIds),
                'parent_version_info' => $parentInfo,
            ]);

            // Debug: Check if variants exist at all
            $sqlAll = 'SELECT LOWER(HEX(id)) as id, product_number, active, HEX(version_id) as version_id
                       FROM product
                       WHERE parent_id IN (?)
                       LIMIT 20';

            $allVariantRows = $this->connection->fetchAllAssociative(
                $sqlAll,
                [$parentIdsBinary],
                [\Doctrine\DBAL\ArrayParameterType::BINARY]
            );

            $this->logger->debug('All variants in database (any version)', [
                'component' => 'product.bulk_sync',
                'all_variants_found' => count($allVariantRows),
                'sample_variants' => array_slice($allVariantRows, 0, 5),
            ]);

            // Query variant IDs directly from database
            // NOTE: Variants inherit active status from parent, so active column is NULL for variants
            $sql = 'SELECT LOWER(HEX(id)) as id, product_number
                    FROM product
                    WHERE parent_id IN (?) AND version_id = 0x0FA91CE3E96A4BC2BE4BD9CE752C3425';

            $variantRows = $this->connection->fetchAllAssociative(
                $sql,
                [$parentIdsBinary],
                [\Doctrine\DBAL\ArrayParameterType::BINARY]
            );

            $this->logger->debug('Active variants retrieved from database', [
                'component' => 'product.bulk_sync',
                'variants_found' => count($variantRows),
            ]);

            if (count($variantRows) > 0) {
                // Now load the full ProductEntity objects using their IDs
                $variantIds = array_column($variantRows, 'id');

                $variantCriteria = new Criteria($variantIds);
                $this->scopeCriteria($variantCriteria, $salesChannelId);
                $variantCriteria->addAssociations([
                    'cover.media',
                    'translations.language.locale',
                ]);

                $variantsResult = $this->productRepository->search($variantCriteria, $context);

                $this->logger->debug('Variant entities loaded', [
                    'component' => 'product.bulk_sync',
                    'variants_loaded' => $variantsResult->count(),
                ]);

                // Collect variants
                $variantDetails = [];
                /** @var ProductEntity $variant */
                foreach ($variantsResult as $variant) {
                    $allVariants[] = $variant;
                    $variantDetails[] = [
                        'number' => $variant->getProductNumber(),
                        'id' => $variant->getId(),
                        'parent_id' => $variant->getParentId(),
                    ];
                }

                $this->logger->debug('Variants retrieved', [
                    'component' => 'product.bulk_sync',
                    'variants' => $variantDetails,
                ]);
            }
        } else {
            $this->logger->warning('No parent products found with variants', [
                'component' => 'product.bulk_sync',
                'total_products' => count($products),
            ]);
        }

        // Process products - separate parents from standalone products
        $allProducts = [];
        $productDetails = [];

        /** @var ProductEntity $product */
        foreach ($products as $product) {
            $parentId = $product->getParentId();
            $childCount = $product->getChildCount();
            $isParentWithVariants = $parentId === null && $childCount > 0;

            if ($isParentWithVariants) {
                // Log parent (but don't add to sync list - we'll add variants instead)
                $productDetails[] = [
                    'number' => $product->getProductNumber(),
                    'active' => $product->getActive(),
                    'parent_id' => null,
                    'child_count' => $childCount,
                    'type' => 'PARENT',
                ];
            } else {
                // Standalone product, or a variant listed on this page - add to sync list
                $allProducts[] = $product;
                $productDetails[] = [
                    'number' => $product->getProductNumber(),
                    'active' => $product->getActive(),
                    'parent_id' => $parentId,
                    'child_count' => $childCount,
                    'type' => 'STANDALONE',
                ];
            }
        }

        // Add all variants we fetched separately
        /** @var ProductEntity $variant */
        foreach ($allVariants as $variant) {
            $allProducts[] = $variant;
            $productDetails[] = [
                'number' => $variant->getProductNumber(),
                'active' => $variant->getActive(),
                'parent_id' => $variant->getParentId(),
                'child_count' => 0,
                'type' => 'VARIANT',
            ];
        }

        $productsToSync = $allProducts;

        // Debug: Check if we're getting variants
        $variantCount = 0;
        $parentCount = 0;
        $standaloneCount = 0;
        foreach ($productDetails as $detail) {
            if ($detail['type'] === 'VARIANT') {
                $variantCount++;
            } elseif ($detail['type'] === 'PARENT') {
                $parentCount++;
            } else {
                $standaloneCount++;
            }
        }

        $this->logger->info('Syncing product batch', [
            'component' => 'product.bulk_sync',
            'offset' => $offset,
            'count' => $productsResult->count(),
            'total' => $productsResult->getTotal(),
            'products_to_sync' => count($productsToSync),
            'variants_found' => $variantCount,
            'parents_found' => $parentCount,
            'standalone_found' => $standaloneCount,
            'products' => $productDetails,
        ]);

        if (count($productsToSync) === 0) {
            // No products to sync in this batch, but continue to next batch
            return ($offset + $limit) < $productsResult->getTotal();
        }

        /** @var array<ProductEntity> $productArray */
        $productArray = $productsToSync;

        try {
            // Variants listed on this page may have their parent on another page
            $parents = $this->loadParents($productArray, $context);
            $this->logger->debug('Parent products loaded separately', [
                'component' => 'product.bulk_sync',
                'parents_loaded' => count($parents),
            ]);

            // Throws on a failed lookup, which skips the batch
            $productUrls = $this->resolveProductUrls($productArray, $salesChannelId);

            $this->bulkUpsertProducts($productArray, $parents, $productUrls, $salesChannelId);
        } catch (\Throwable $t) {
            // Log error but continue
            $this->logger->error('Failed to sync product batch', [
                'component' => 'product.bulk_sync',
                'offset' => $offset,
                'count' => count($productArray),
                'error' => $t->getMessage(),
                'file' => $t->getFile(),
                'line' => $t->getLine(),
            ]);
        }

        // Return true if there are more products to process
        return ($offset + $limit) < $productsResult->getTotal();
    }

    /**
     * Upsert a single product to Karla (real-time sync)
     * Uses individual PUT endpoint for precision and better error handling
     * Never throws - errors are logged only to prevent blocking Shopware operations
     *
     * @param ProductEntity $product The product/variant to sync
     * @param ProductEntity|null $parent Optional parent product (if syncing a variant)
     * @param string|null $productUrl Link from resolveProductUrls(); null clears the link stored in Karla
     */
    public function upsertProduct(
        ProductEntity $product,
        ?ProductEntity $parent = null,
        ?string $salesChannelId = null,
        ?string $productUrl = null
    ): void {
        try {
            $shopSlug = $this->getShopSlug($salesChannelId);
            $apiUrl = $this->systemConfigService->get('KarlaDelivery.config.apiUrl', $salesChannelId);
            $debugMode = $this->systemConfigService->get('KarlaDelivery.config.debugMode', $salesChannelId) ?? false;

            // Validate required config
            if (empty($shopSlug) || empty($apiUrl)) {
                throw new \RuntimeException('Missing required config (shopSlug or apiUrl)');
            }

            $variantPayload = $this->buildVariantPayload($product, $parent, $productUrl);

            $karlaProductId = $variantPayload['product_id'];
            $karlaVariantId = $variantPayload['variant_id'];

            if ($debugMode) {
                $this->logger->debug('Upserting product to Karla', [
                    'component' => 'product.sync',
                    'product_number' => $product->getProductNumber(),
                    'product_id' => $karlaProductId,
                    'variant_id' => $karlaVariantId,
                ]);
            }

            // Individual PUT endpoint: /shops/{slug}/products/{product_id}/variants/{variant_id}
            $url = sprintf(
                '%s/v1/shops/%s/products/%s/variants/%s',
                $apiUrl,
                urlencode($shopSlug),
                urlencode($karlaProductId),
                urlencode($karlaVariantId)
            );

            // Remove IDs from payload (they're in the URL)
            unset($variantPayload['product_id'], $variantPayload['variant_id']);

            $this->sendRequestToKarlaApi($url, 'PUT', $variantPayload, $salesChannelId);
        } catch (\Throwable $t) {
            // NEVER let exceptions escape - log only to prevent blocking Shopware operations
            $this->logger->error('Failed to upsert product to Karla', [
                'component' => 'product.sync',
                'product_id' => $product->getId(),
                'product_number' => $product->getProductNumber(),
                'error' => $t->getMessage(),
                'file' => $t->getFile(),
                'line' => $t->getLine(),
            ]);
        }
    }

    /**
     * Bulk upsert products to Karla (batch sync)
     * Uses bulk POST endpoint for efficiency
     *
     * @param ProductEntity[] $products
     * @param array<string, ProductEntity> $parents
     * @param array<string, string> $productUrls
     */
    private function bulkUpsertProducts(array $products, array $parents, array $productUrls, ?string $salesChannelId): void
    {
        $shopSlug = $this->getShopSlug($salesChannelId);
        $apiUrl = $this->systemConfigService->get('KarlaDelivery.config.apiUrl', $salesChannelId);
        $debugMode = $this->systemConfigService->get('KarlaDelivery.config.debugMode', $salesChannelId) ?? false;

        // Validate required config
        if (empty($shopSlug) || empty($apiUrl)) {
            throw new \RuntimeException('Missing required config (shopSlug or apiUrl)');
        }

        // Build array of variant payloads
        // buildVariantPayload() is fully defensive and cannot throw
        $variantPayloads = [];
        foreach ($products as $product) {
            $variantPayloads[] = $this->buildVariantPayload(
                $product,
                $parents[$product->getParentId() ?? ''] ?? null,
                $productUrls[$product->getId()] ?? null
            );
        }

        if ($debugMode) {
            $this->logger->debug('Bulk upserting products to Karla', [
                'component' => 'product.bulk_sync',
                'count' => count($variantPayloads),
            ]);
        }

        // Bulk POST endpoint: /shops/{slug}/products
        $url = $apiUrl . '/v1/shops/' . urlencode($shopSlug) . '/products';
        $this->sendRequestToKarlaApi($url, 'POST', $variantPayloads, $salesChannelId);
    }

    /**
     * Load the parents of the given products in one query, keyed by ID.
     * Shopware doesn't allow reading the parent association directly.
     *
     * @param iterable<ProductEntity> $products
     * @return array<string, ProductEntity>
     */
    public function loadParents(iterable $products, Context $context): array
    {
        $parentIds = [];
        foreach ($products as $product) {
            $parentIds[] = $product->getParentId();
        }
        $parentIds = array_values(array_unique(array_filter($parentIds)));
        if ($parentIds === []) {
            return [];
        }

        $criteria = new Criteria($parentIds);
        $criteria->addAssociation('cover.media');

        $parents = [];
        /** @var ProductEntity $parent */
        foreach ($this->productRepository->search($criteria, $context) as $parent) {
            $parents[$parent->getId()] = $parent;
        }

        return $parents;
    }

    /**
     * Resolve the storefront links of the given products with one lookup, keyed by product ID.
     * Products without a page in the storefront are left out. A failed query throws, so that callers
     * skip the write: Karla overwrites the stored link even when product_url is null or left out.
     *
     * @param iterable<ProductEntity> $products
     * @return array<string, string>
     */
    public function resolveProductUrls(iterable $products, ?string $salesChannelId): array
    {
        $parentIds = [];
        foreach ($products as $product) {
            $parentIds[$product->getId()] = $product->getParentId();
        }
        $domain = $parentIds === [] ? null : $this->resolveStorefrontDomain($salesChannelId);
        if ($domain === null) {
            return [];
        }
        [$channelId, $domainUrl, $languageId] = $domain;

        $ids = array_unique(array_filter([...array_keys($parentIds), ...array_values($parentIds)]));
        // Paths shared by all channels have no channel ID. They sort first, so the channel's own path wins.
        /** @var array<string, string|null> $paths */
        $paths = $this->connection->fetchAllKeyValue(
            "SELECT LOWER(HEX(p.id)), s.seo_path_info
             FROM product p
             LEFT JOIN seo_url s ON s.foreign_key = p.id AND s.route_name = 'frontend.detail.page'
                AND s.language_id = :language AND (s.sales_channel_id = :channel OR s.sales_channel_id IS NULL)
                AND s.is_canonical = 1 AND s.is_deleted = 0
             WHERE p.id IN (:ids) AND p.version_id = :version AND EXISTS (
                SELECT 1 FROM product_visibility v
                WHERE v.product_id = COALESCE(p.visibilities, p.parent_id, p.id)
                    AND v.product_version_id = p.version_id AND v.sales_channel_id = :channel
             )
             ORDER BY s.sales_channel_id",
            [
                'ids' => Uuid::fromHexToBytesList($ids),
                'version' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
                'channel' => Uuid::fromHexToBytes($channelId),
                'language' => Uuid::fromHexToBytes($languageId),
            ],
            ['ids' => ArrayParameterType::BINARY]
        );

        $urls = [];
        foreach (array_intersect_key($parentIds, $paths) as $id => $parentId) {
            // Shopware creates SEO paths after the product is written; its technical path works right away
            $urls[$id] = rtrim($domainUrl, '/') . '/' . ($paths[$id] ?? $paths[$parentId ?? ''] ?? 'detail/' . $id);
        }

        return $urls;
    }

    /**
     * Find the storefront domain for product links: the synced sales channel's own domain, or the
     * domain of the only storefront that belongs to the same Karla shop. Prefers the channel's
     * default language, then HTTPS. Null when there is no storefront or the choice is ambiguous.
     *
     * @return array{string, string, string}|null Channel ID, URL and language ID
     */
    private function resolveStorefrontDomain(?string $salesChannelId): ?array
    {
        /** @var list<array{string, string, string}> $rows */
        $rows = $this->connection->fetchAllNumeric(
            "SELECT LOWER(HEX(c.id)), d.url, LOWER(HEX(d.language_id))
             FROM sales_channel c
             JOIN sales_channel_domain d ON d.sales_channel_id = c.id
             WHERE c.active = 1 AND c.type_id = ?
             ORDER BY d.language_id = c.language_id DESC, d.url LIKE 'https://%' DESC, d.url",
            [Uuid::fromHexToBytes(Defaults::SALES_CHANNEL_TYPE_STOREFRONT)]
        );

        $shopSlug = $this->getShopSlug($salesChannelId);
        $domains = [];
        foreach ($rows as $row) {
            if ($this->getShopSlug($row[0]) === $shopSlug) {
                $domains[$row[0]] ??= $row;
            }
        }

        $domain = $domains[$salesChannelId ?? ''] ?? (count($domains) === 1 ? reset($domains) : null);
        if ($domain === null) {
            $this->logger->info('No unambiguous storefront domain, syncing products without link', [
                'component' => 'product.sync',
                'sales_channel_id' => $salesChannelId,
                'storefronts_found' => count($domains),
            ]);
        }

        return $domain;
    }

    /**
     * Build product variant payload for Karla API
     */
    private function buildVariantPayload(ProductEntity $product, ?ProductEntity $parent, ?string $productUrl): array
    {
        // Determine product_id and variant_id
        // For Shopware: parent ID is the container, product ID is the variant
        $parentId = $product->getParentId();
        $productId = $product->getId();

        $karlaProductId = $parentId ?? $productId;  // Use parent if exists, else self
        $karlaVariantId = $productId;  // The actual variant/product ID

        // For variants: title = parent name, variant_title = variant name
        // For standalone products: title = product name, variant_title = null
        // A variant without its parent falls back to its own name: the API rejects a null title
        $variantName = $product->getName();
        if (empty($variantName)) {
            $variantName = $product->getProductNumber() ?: 'Unknown Product';
        }

        $parentName = null;
        if ($parent) {
            $parentName = $parent->getName();
            if (empty($parentName)) {
                $parentName = $parent->getProductNumber() ?: 'Unknown Product';
            }
        } elseif ($parentId !== null) {
            $this->logger->warning('Variant synced without its parent, using its own name as title', [
                'component' => 'product.sync',
                'product_id' => $productId,
                'parent_id' => $parentId,
            ]);
        }

        // Determine price: try variant price first, then parent price
        $price = null;
        if ($product->getPrice()) {
            $price = $product->getPrice()->first()?->getGross();
        } elseif ($parent && $parent->getPrice()) {
            $price = $parent->getPrice()->first()?->getGross();
        }

        // Build base payload
        $payload = [
            'product_id' => $karlaProductId,
            'variant_id' => $karlaVariantId,
            'title' => $parentName ?? $variantName,
            'variant_title' => $parentId ? $variantName : null,  // Variant name if it's a variant, null otherwise
            'price' => $price,
            'sku' => $product->getProductNumber(),
            'product_url' => $productUrl,
        ];

        // Add cover image if available
        // Try variant's own cover first, then fallback to parent's cover
        $cover = $product->getCover();
        if ($cover && $cover->getMedia()) {
            $payload['image_url'] = $cover->getMedia()->getUrl();
        } elseif ($parent) {
            // Variant has no image, try to use parent's image
            $parentCover = $parent->getCover();
            if ($parentCover && $parentCover->getMedia()) {
                $payload['image_url'] = $parentCover->getMedia()->getUrl();
            }
        }

        // Add translations if available
        $translations = $this->buildTranslations($product);
        if (! empty($translations)) {
            $payload['translations'] = $translations;
        }

        return $payload;
    }

    /**
     * Build translations object from product translations
     * Converts Shopware locale codes (e.g., de-DE) to Karla language codes (e.g., de)
     */
    private function buildTranslations(ProductEntity $product): array
    {
        $translations = [];

        $productTranslations = $product->getTranslations();
        if (! $productTranslations) {
            return $translations;
        }

        foreach ($productTranslations as $translation) {
            // Get language and locale
            $language = $translation->getLanguage();
            if (! $language) {
                continue;
            }

            $locale = $language->getLocale();
            if (! $locale) {
                continue;
            }

            // Extract language code (first 2 chars of locale code: de-DE -> de)
            $localeCode = $locale->getCode();
            if (empty($localeCode) || strlen($localeCode) < 2) {
                continue;
            }
            $languageCode = substr($localeCode, 0, 2);

            // Build translation object
            $translationData = [];
            if ($translation->getName()) {
                $translationData['title'] = $translation->getName();
            }

            // Only add if we have translation data
            if (! empty($translationData)) {
                $translations[$languageCode] = $translationData;
            }
        }

        return $translations;
    }

    /**
     * Delete product from Karla by product ID
     * This uses cascade delete - removes product and all its variants
     * Never throws - errors are logged only to prevent blocking Shopware operations
     */
    public function deleteProduct(string $productId, ?string $salesChannelId = null): void
    {
        try {
            $shopSlug = $this->getShopSlug($salesChannelId);
            $apiUrl = $this->systemConfigService->get('KarlaDelivery.config.apiUrl', $salesChannelId);
            $debugMode = $this->systemConfigService->get('KarlaDelivery.config.debugMode', $salesChannelId) ?? false;

            // Validate required config
            if (empty($shopSlug) || empty($apiUrl)) {
                throw new \RuntimeException('Missing required config (shopSlug or apiUrl)');
            }

            if ($debugMode) {
                $this->logger->debug('Deleting product from Karla', [
                    'component' => 'product.sync',
                    'product_id' => $productId,
                ]);
            }

            // Cascade delete endpoint: DELETE /shops/{slug}/products/{product_id}
            $url = sprintf(
                '%s/v1/shops/%s/products/%s',
                $apiUrl,
                urlencode($shopSlug),
                urlencode($productId)
            );

            $this->sendRequestToKarlaApi($url, 'DELETE', [], $salesChannelId);
        } catch (\Throwable $t) {
            // NEVER let exceptions escape - log only to prevent blocking Shopware operations
            $this->logger->error('Failed to delete product from Karla', [
                'component' => 'product.sync',
                'product_id' => $productId,
                'error' => $t->getMessage(),
                'file' => $t->getFile(),
                'line' => $t->getLine(),
            ]);
        }
    }

    /**
     * Send request to Karla's API
     *
     * @throws \RuntimeException if config is invalid or JSON encoding fails
     */
    private function sendRequestToKarlaApi(string $url, string $method, array $data, ?string $salesChannelId): void
    {
        $apiUsername = $this->systemConfigService->get('KarlaDelivery.config.apiUsername', $salesChannelId);
        $apiKey = $this->systemConfigService->get('KarlaDelivery.config.apiKey', $salesChannelId);
        $requestTimeout = $this->systemConfigService->get('KarlaDelivery.config.requestTimeout', $salesChannelId) ?? 10.0;
        $debugMode = $this->systemConfigService->get('KarlaDelivery.config.debugMode', $salesChannelId) ?? false;

        // Validate required config
        if (empty($apiUsername) || empty($apiKey)) {
            throw new \RuntimeException('Missing API credentials (apiUsername or apiKey)');
        }

        $auth = base64_encode($apiUsername . ':' . $apiKey);
        $headers = [
            'Authorization' => 'Basic ' . $auth,
            'Content-Type' => 'application/json',
        ];

        $requestOptions = [
            'headers' => $headers,
            'timeout' => $requestTimeout,
        ];

        // Only add body for PUT/POST
        if (in_array($method, ['PUT', 'POST'])) {
            $requestOptions['body'] = json_encode($data);
        }

        if ($debugMode) {
            $this->logger->debug('Preparing API request to Karla', [
                'component' => 'product.api',
                'method' => $method,
                'url' => $url,
                'payload' => $data,
            ]);
        }

        $response = $this->httpClient->request($method, $url, $requestOptions);
        $statusCode = $response->getStatusCode();

        if ($debugMode) {
            $content = $response->getContent(false); // false = don't throw on error status
            $this->logger->debug('API request to Karla completed', [
                'component' => 'product.api',
                'method' => $method,
                'url' => $url,
                'status_code' => $statusCode,
                'response' => $content,
            ]);
        }
    }
}
