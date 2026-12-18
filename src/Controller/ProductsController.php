<?php
declare(strict_types=1);

namespace App\Controller;

use App\Controller\Component\StringComponent;
use Cake\Datasource\Exception\RecordNotFoundException;
use Cake\Event\EventInterface;
use Cake\Core\Configure;
use App\Services\CatalogService;
use App\Services\ProductRecommendation\ProductRecommendationService;
use Cake\Http\Response;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * @since         FoodCoopShop 1.0.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @author        Mario Rothauer <office@foodcoopshop.com>
 * @copyright     Copyright (c) Mario Rothauer, https://www.rothauer-it.com
 * @link          https://www.foodcoopshop.com
 */
class ProductsController extends FrontendController
{

    public function beforeFilter(EventInterface $event): void
    {
        parent::beforeFilter($event);
        $this->Authentication->allowUnauthenticated([
            'detail',
        ]);
    }

    public function detail(): ?Response
    {
        $productId = (int) $this->getRequest()->getParam('idAndSlug');

        $catalogService = new CatalogService();
        $product = $catalogService->getProducts(Configure::read('app.categoryAllProducts'), false, '', $productId);
        $product = $catalogService->prepareProducts($product);

        if (empty($product)) {
            throw new RecordNotFoundException('product not found');
        }

        // Bildnachweis (Credit) nur auf der Detailseite: die Produktlisten laden das Feld nicht
        if (!empty($product[0]->image)) {
            $product[0]->image->credit = $this->getTableLocator()->get('Images')->find()
                ->select(['credit'])
                ->where(['Images.id_image' => $product[0]->image->id_image])
                ->first()?->credit;
        }

        $this->set('product', $product[0]);

        $blogPostsTable = $this->getTableLocator()->get('BlogPosts');
        $productBlogPosts = $blogPostsTable->findBlogPostsForProduct($productId, (int) $product[0]->id_manufacturer, 4);
        $this->set('productBlogPosts', $productBlogPosts);

        $this->set('productRecommendations', $this->getProductRecommendations((int) $product[0]->id_product));

        $correctSlug = StringComponent::slugify($product[0]->name);
        $givenSlug = StringComponent::removeIdFromSlug($this->getRequest()->getParam('idAndSlug'));
        if ($correctSlug != $givenSlug) {
            return $this->redirect(Configure::read('app.slugHelper')->getProductDetail($productId, $product[0]->name));
        }

        $this->set('title_for_layout', $product[0]->name);
        return null;
    }

    /**
     * Block "Das könnte dir auch schmecken": nur wenn der Schalter an ist. Gäste bekommen keine persönliche Historie und keinen Warenkorb.
     *
     * @return list<array{reason: string, product: object, count: int}>
     */
    private function getProductRecommendations(int $productId): array
    {
        if (!ProductRecommendationService::isEnabled()) {
            return [];
        }
        $identity = $this->getRequest()->getAttribute('identity');
        $customerId = null;
        $cartProductIds = [];
        if ($identity !== null) {
            $customerId = (int) $identity->getId();
            foreach ($identity->getProducts() as $cartProduct) {
                $cartProductIds[] = (int) explode('-', (string) $cartProduct['productId'])[0];
            }
        }
        return (new ProductRecommendationService())->getSuggestions($productId, $customerId, $cartProductIds);
    }
}
