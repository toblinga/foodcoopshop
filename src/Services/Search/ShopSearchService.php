<?php
declare(strict_types=1);

namespace App\Services\Search;

use Cake\Core\Configure;
use Cake\ORM\Locator\LocatorAwareTrait;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */

/**
 * Gegliederte Shop-Suche: Hersteller, Produkte, Rezepte und Blogeinträge zu einem Suchbegriff.
 *
 * Nicht für die Selbstbedienung, die sucht weiterhin mit CatalogService::getProducts(keyword: ...).
 */
class ShopSearchService
{

    use LocatorAwareTrait;

    private const int RANK_NAME_STARTS_WITH = 0;
    private const int RANK_NAME = 1;
    private const int RANK_VARIANT = 2;
    private const int RANK_TEXT = 3;

    private SearchTextMatcher $matcher;

    /**
     * @param string $term Suchbegriff, wie er eingegeben wurde (nicht HTML-kodiert)
     */
    public function __construct(
        private readonly string $term,
        private readonly mixed $identity,
    ) {
        $this->matcher = new SearchTextMatcher($term);
    }

    private function isAdminIdentity(): bool
    {
        return $this->identity !== null && ($this->identity->isAdmin() || $this->identity->isSuperadmin());
    }

    /**
     * Hersteller, deren Name den Begriff enthält (Sichtbarkeit wie auf der Herstellerseite).
     *
     * @return list<\App\Model\Entity\Manufacturer>
     */
    public function getManufacturers(): array
    {
        if (!Configure::read('app.showManufacturerListAndDetailPage')) {
            return [];
        }

        $conditions = [
            'Manufacturers.active' => APP_ON,
        ];
        if ($this->identity === null) {
            $conditions['Manufacturers.is_private'] = APP_OFF;
        }

        $manufacturers = $this->fetchTable('Manufacturers')->find('all',
            conditions: $conditions,
            order: [
                'Manufacturers.name' => 'ASC',
            ],
            contain: [
                'AddressManufacturers',
                'Customers',
            ],
        );

        $ranked = [];
        foreach ($manufacturers as $manufacturer) {
            $rank = $this->getNameRank($manufacturer->name);
            if ($rank !== null) {
                $ranked[$rank][] = $manufacturer;
            }
        }
        return $this->flatten($ranked);
    }

    /**
     * Produkte mit dem Begriff im Namen, in einer Variante oder im Text (Kurz- und Langbeschreibung), in dieser
     * Rangfolge. Ob ein Produkt angezeigt werden darf, entscheidet CatalogService::getProducts().
     *
     * @return list<int>
     */
    public function getProductIds(): array
    {
        $products = $this->fetchTable('Products')->find('all',
            fields: [
                'Products.id_product',
                'Products.name',
                'Products.description_short',
                'Products.description',
            ],
            // Admin/Superadmin sehen auch inaktive Produkte in der Suche (CatalogService::getProducts() filtert dann nicht)
            conditions: $this->isAdminIdentity() ? [] : [
                'Products.active' => APP_ON,
            ],
            order: [
                'Products.name' => 'ASC',
                'Products.id_product' => 'ASC',
            ],
        )->disableHydration();

        $productIdsByVariant = array_flip($this->getProductIdsByVariantName());
        $productIdsByNumber = array_flip($this->getProductIdsByNumber());

        $ranked = [];
        foreach ($products as $product) {
            $productId = (int) $product['id_product'];
            $rank = $this->getNameRank($product['name']);
            if ($rank === null && isset($productIdsByVariant[$productId])) {
                $rank = self::RANK_VARIANT;
            }
            if ($rank === null && (
                isset($productIdsByNumber[$productId])
                || $this->matcher->contains($product['description_short'])
                || $this->matcher->contains($product['description'])
            )) {
                $rank = self::RANK_TEXT;
            }
            if ($rank !== null) {
                $ranked[$rank][] = $productId;
            }
        }
        return $this->flatten($ranked);
    }

    /**
     * Beiträge mit dem Begriff in Titel, Kurztext oder Inhalt, getrennt in Rezepte und übrige Blogeinträge.
     * Treffer im Titel zuerst, sonst zuletzt bearbeitete zuerst.
     *
     * @return array{recipes: list<\App\Model\Entity\BlogPost>, blogPosts: list<\App\Model\Entity\BlogPost>}
     */
    public function getRecipesAndBlogPosts(): array
    {
        $recipes = [];
        $blogPosts = [];
        /** @var \App\Model\Table\BlogPostsTable $blogPostsTable */
        $blogPostsTable = $this->fetchTable('BlogPosts');
        foreach ($blogPostsTable->findAllVisibleBlogPosts() as $blogPost) {
            if ($this->matcher->contains($blogPost->title)) {
                $rank = self::RANK_NAME;
            } elseif ($this->matcher->contains($blogPost->short_description) || $this->matcher->contains($blogPost->content)) {
                $rank = self::RANK_TEXT;
            } else {
                continue;
            }
            if ($blogPost->isRecipe()) {
                $recipes[$rank][] = $blogPost;
            } else {
                $blogPosts[$rank][] = $blogPost;
            }
        }
        return [
            'recipes' => $this->flatten($recipes),
            'blogPosts' => $this->flatten($blogPosts),
        ];
    }

    private function getNameRank(?string $name): ?int
    {
        if ($this->matcher->isPrefixOf($name)) {
            return self::RANK_NAME_STARTS_WITH;
        }
        return $this->matcher->contains($name) ? self::RANK_NAME : null;
    }

    /**
     * @return list<int>
     */
    private function getProductIdsByVariantName(): array
    {
        $attributeIds = [];
        foreach ($this->fetchTable('Attributes')->find('all')->select(['id_attribute', 'name'])->disableHydration() as $attribute) {
            if ($this->matcher->contains($attribute['name'])) {
                $attributeIds[] = (int) $attribute['id_attribute'];
            }
        }
        if ($attributeIds === []) {
            return [];
        }
        $rows = $this->fetchTable('ProductAttributes')->find('all')
            ->select(['ProductAttributes.id_product'])
            ->innerJoinWith('ProductAttributeCombinations')
            ->where(['ProductAttributeCombinations.id_attribute IN' => $attributeIds])
            ->disableHydration()
            ->all()
            ->extract('id_product')
            ->toList();
        return array_values(array_unique(array_map('intval', $rows)));
    }

    /**
     * Wie bisher findet die Suche auch die Produkt-ID und, wenn die Selbstbedienung aktiv ist, eigene Barcodes.
     *
     * @return list<int>
     */
    private function getProductIdsByNumber(): array
    {
        $term = trim($this->term);
        $productIds = [];
        if (preg_match('/^\d{1,9}$/', $term)) {
            $productIds[] = (int) $term;
        }
        if (Configure::read('appDb.FCS_SELF_SERVICE_MODE_FOR_STOCK_PRODUCTS_ENABLED')) {
            $barcodes = $this->fetchTable('BarcodeProducts')->find('all')
                ->select(['product_id', 'product_attribute_id'])
                ->where(['barcode' => $term])
                ->disableHydration()
                ->all()
                ->toList();
            foreach ($barcodes as $barcode) {
                if (!empty($barcode['product_id'])) {
                    $productIds[] = (int) $barcode['product_id'];
                }
            }
            $attributeIds = array_values(array_filter(array_map(fn ($barcode) => (int) $barcode['product_attribute_id'], $barcodes)));
            if ($attributeIds !== []) {
                $productIds = array_merge($productIds, $this->fetchTable('ProductAttributes')->find('all')
                    ->select(['id_product'])
                    ->where(['id_product_attribute IN' => $attributeIds])
                    ->disableHydration()
                    ->all()
                    ->extract('id_product')
                    ->toList());
            }
        }
        return array_map('intval', $productIds);
    }

    /**
     * @template T
     * @param array<int, list<T>> $ranked
     * @return list<T>
     */
    private function flatten(array $ranked): array
    {
        ksort($ranked);
        return array_merge(...array_values($ranked));
    }

}
