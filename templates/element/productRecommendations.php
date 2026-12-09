<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Block "Dazu passt" auf der Produktdetailseite (siehe ProductRecommendationService).
 *
 * @var \App\View\AppView $this
 * @var list<array{reason: string, product: object, count: int}> $recommendations
 */

use App\Services\ProductRecommendation\ProductRecommendationService;
use Cake\Core\Configure;

$tags = [
    ProductRecommendationService::REASON_COPURCHASE => __('Product_recommendation_tag_copurchase'),
    ProductRecommendationService::REASON_OWN => __('Product_recommendation_tag_own'),
    ProductRecommendationService::REASON_POPULAR => __('Product_recommendation_tag_popular'),
];
?>
<section class="product-recommendations">
    <h2 class="product-recommendations-title"><?= __('Product_recommendation_block_title') ?></h2>
    <div class="product-recommendations-row">
        <?php foreach ($recommendations as $recommendation): ?>
            <?php
                $product = $recommendation['product'];
                $why = match ($recommendation['reason']) {
                    ProductRecommendationService::REASON_COPURCHASE => __('Product_recommendation_why_copurchase'),
                    ProductRecommendationService::REASON_OWN => __('Product_recommendation_why_own_{0}', [$recommendation['count']]),
                    default => __('Product_recommendation_why_popular'),
                };
                $url = Configure::read('app.slugHelper')->getProductDetail((int) $product->id_product, $product->name);
            ?>
            <a class="product-recommendation-card" href="<?= h($url) ?>">
                <span class="product-recommendation-tag"><?= h($tags[$recommendation['reason']]) ?></span>
                <span class="product-recommendation-name"><?= h($product->name) ?></span>
                <span class="product-recommendation-why"><?= h($why) ?></span>
            </a>
        <?php endforeach; ?>
    </div>
</section>
