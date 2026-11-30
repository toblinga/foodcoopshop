<?php
declare(strict_types=1);

namespace App\Controller;

use App\Controller\Component\StringComponent;
use Cake\Core\Configure;
use Cake\Datasource\Exception\RecordNotFoundException;
use Cake\Event\EventInterface;
use Cake\Http\Response;
use Cake\ORM\TableRegistry;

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
class RecipesController extends FrontendController
{

    public function beforeFilter(EventInterface $event): void
    {
        parent::beforeFilter($event);
        $this->Authentication->allowUnauthenticated([
            'index',
            'detail',
        ]);
    }

    /**
     * Rezepte sind Blog-Beitraege, die als Rezept erkannt werden (BlogPost::isRecipe).
     * Bilder und Inhalte kommen damit aus derselben Ablage wie alle Blog-Beitraege.
     */
    public function index(): void
    {
        $blogPosts = TableRegistry::getTableLocator()->get('BlogPosts')->findBlogPosts();
        $list = is_array($blogPosts) ? $blogPosts : $blogPosts->toArray();
        $recipes = array_values(array_filter($list, fn ($blogPost) => $blogPost->isRecipe()));
        $this->set('recipes', $recipes);
        $this->set('title_for_layout', __('Recipes'));
    }

    /**
     * Alte Rezept-Adressen (/rezepte/{id}-{slug}) werden auf den Blog-Beitrag mit gleichem Titel umgeleitet.
     */
    public function detail(): ?Response
    {
        $recipeId = (int) $this->getRequest()->getParam('idAndSlug');
        $recipe = TableRegistry::getTableLocator()->get('Recipes')->find('all', conditions: [
            'Recipes.id_recipe' => $recipeId,
        ])->first();
        if (empty($recipe)) {
            throw new RecordNotFoundException('recipe not found');
        }

        $wantedSlug = StringComponent::slugify($recipe->title);
        $blogPosts = TableRegistry::getTableLocator()->get('BlogPosts')->findBlogPosts();
        $list = is_array($blogPosts) ? $blogPosts : $blogPosts->toArray();
        foreach ($list as $blogPost) {
            if ($blogPost->isRecipe() && StringComponent::slugify($blogPost->title) == $wantedSlug) {
                $url = '/' . __('route_news_detail') . '/' . $blogPost->id_blog_post . '-' . $wantedSlug;
                return $this->redirect($url, 301);
            }
        }

        throw new RecordNotFoundException('recipe not found');
    }
}
