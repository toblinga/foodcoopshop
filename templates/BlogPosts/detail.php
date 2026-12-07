<?php
declare(strict_types=1);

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
use Cake\Core\Configure;

$this->element('addScript', ['script' =>
    Configure::read('app.jsNamespace').".Helper.init();".
    Configure::read('app.jsNamespace').".ModalImage.init('.blog_posts.detail .img-wrapper a');"
]);
?>

<h1><?php echo $title_for_layout; ?></h1>

<?php
    echo '<div class="img-wrapper">';
        $srcLargeImage = $this->Html->getBlogPostImageSrc($blogPost, 'single');
        $largeImageExists = preg_match('/(no-single-default|default-large)/', $srcLargeImage);
if (!$largeImageExists) {
    $blogPostSrcsetData = $this->Html->getBlogPostResponsiveImageData($blogPost);
    echo '<a href="javascript:void(0);" data-modal-title="' . h($blogPost->title) . '" data-modal-image="'.$srcLargeImage.'"' . $this->Html->getModalImageSrcsetAttributes($blogPostSrcsetData) . '>';
    echo $this->Html->responsiveImage($srcLargeImage, $blogPostSrcsetData, [
        'class' => 'blog-post-image',
        'sizes' => '(max-width: 767px) 100vw, 300px',
        'alt' => strip_tags((string) $blogPost->title),
    ]);
    echo '</a>';
}
    echo '</div>';

if ($blogPost->short_description != '') {
    echo '<p><b>'.$blogPost->short_description.'</b></p>';
}


    $isRecipe = $blogPost->isRecipe();
    echo '<div class="content' . ($isRecipe ? ' is-recipe' : '') . '">';
        echo $blogPost->content;
    echo '</div>';

    if (!empty($blogCategories)) {
        echo '<ul class="blog-category-tree">';
        foreach ($blogCategories as $blogCategory) {
            $label = ($blogCategory['icon'] !== '' ? '<i class="fas ' . h($blogCategory['icon']) . '"></i> ' : '') . h($blogCategory['path']);
            echo '<li>' . $this->Html->link($label, $this->Slug->getBlogCategory($blogCategory['id'], $blogCategory['name']), ['escape' => false]) . '</li>';
        }
        echo '</ul>';
    }
    if (!empty($blogTags)) {
        echo '<p class="blog-tags">';
        foreach ($blogTags as $blogTag) {
            echo $this->Html->link($blogTag['name'], $this->Slug->getBlogTag($blogTag['id'], $blogTag['name']), ['class' => 'blog-tag']) . ' ';
        }
        echo '</p>';
    }
if (!empty($blogPost->manufacturer)) {
    echo '<p><i>';
    if ($blogPost->manufacturer->active) {
        echo $this->Html->link(
            $blogPost->manufacturer->name,
            $this->Slug->getManufacturerDetail($blogPost->manufacturer->id_manufacturer, $blogPost->manufacturer->name)
        );
    } else {
        echo $blogPost->manufacturer->name;
    }
    echo '</i></p>';
}
    echo '<div class="sc"></div>';

if ($identity !== null) {
    if ($identity->isSuperadmin() || $identity->isAdmin()) {
        echo $this->Html->link(
            '<i class="fas fa-pencil-alt"></i>',
            $this->Slug->getBlogPostEdit($blogPost->id_blog_post),
            [
                'class' => 'btn btn-outline-light edit-shortcut-button',
                'title' => __('Edit'),
                'escape' => false
            ]
        );
    }
}

if (!empty($randomBlogPosts) && count($randomBlogPosts) > 0) {
    echo '<h2 class="further-news">' . __('Further_news') . '</h2>';
    echo '<div class="blog-related-row blog-carousel">';
        echo '<button type="button" class="products-nav blog-nav blog-nav-prev" aria-label="zurück" onclick="document.querySelector(\'.blog-related-row .blog-wrapper\').scrollBy({left: -280, behavior: \'smooth\'})">&#8249;</button>';
        echo $this->element('blogPosts', [
            'blogPosts' => $randomBlogPosts,
            'useCarousel' => false
        ]);
        echo '<button type="button" class="products-nav blog-nav blog-nav-next" aria-label="weiter" onclick="document.querySelector(\'.blog-related-row .blog-wrapper\').scrollBy({left: 280, behavior: \'smooth\'})">&#8250;</button>';
    echo '</div>';
}
?>
