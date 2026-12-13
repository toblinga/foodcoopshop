<?php
declare(strict_types=1);

use Cake\Core\Configure;
use App\Model\Entity\Block;
use App\Services\Newsletter\NewsletterSubscriberService;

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

$this->element('addScript', ['script' =>
    Configure::read('app.jsNamespace').".Helper.init();"
]);

echo $this->element('acceptUpdatedTermsOfUseForm');

$srcLargeImage = $this->Html->getHomeImageSrc('single');
if ($srcLargeImage != '') {
    $srcMobileImage = $this->Html->getHomeImageSrc('mobile');
    if ($srcMobileImage == '') {
        $srcMobileImage = $srcLargeImage;
    }
    $this->set('pageHeaderImageDesktop', $srcLargeImage);
    $this->set('pageHeaderImageMobile', $srcMobileImage);
}

if ($identity !== null) {
    if ($identity->isSuperadmin() || $identity->isAdmin()) {
        echo $this->Html->link(
            '<i class="fas fa-pencil-alt"></i>',
            $this->Slug->getPageEditHome(),
            [
                'class' => 'btn btn-outline-light edit-shortcut-button home-edit-shortcut-button',
                'title' => __('Edit'),
                'escape' => false,
            ]
        );
    }
}

$blockHeadingFont = (string) Configure::read('appDb.FCS_FONT_BLOCK_HEADING');
if ($blockHeadingFont === '') {
    $blockHeadingFont = 'open-sans';
}
$blockHeadingFontClass = 'font-' . $blockHeadingFont;

if (!empty($homeBlocks)) {
    echo '<section class="home-blocks">';
        foreach ($homeBlocks as $block) {
            // Blockart "Produkte": immer als Slider (4 bis 6 Produkte), Überschrift frei
            if ($block instanceof Block && $block->isProductBlock()) {
                echo '<article class="home-block home-block-products">';
                    echo $this->element('productSlider', [
                        'heading' => trim((string) ($block->heading ?? '')),
                        'headingClass' => $blockHeadingFontClass,
                        'products' => $block->products ?? [],
                        'class' => 'home-product-slider',
                    ]);
                echo '</article>';
                continue;
            }
            $imagePosition = (int)($block->image_position ?? Block::IMAGE_POSITION_LEFT);
            $blockClass = $imagePosition === Block::IMAGE_POSITION_RIGHT ? 'home-block image-right' : 'home-block image-left';
            if (empty($block->image)) {
                $blockClass .= ' no-image';
            }
            echo '<article class="' . $blockClass . '">';
                echo '<div class="home-block-inner">';
                    if (!empty($block->image)) {
                        echo '<div class="home-block-image">';
                            // Vektor-Zeichnung: liegt neben dem Bild eine gleichnamige SVG, wird sie als Maske in Textfarbe gezeigt (passt sich Hell/Dunkel an)
                            $blockImageSrc = $this->Html->getBlockImageSrc($block);
                            $blockSvgPath = (string) preg_replace('/\.(png|jpe?g|webp)$/i', '.svg', (string) strtok($blockImageSrc, '?'));
                            if (str_ends_with($blockSvgPath, '.svg') && is_file(WWW_ROOT . ltrim($blockSvgPath, '/'))) {
                                echo '<span class="home-block-drawing" aria-hidden="true" style="--drawing:url(' . h($blockSvgPath) . ')"></span>';
                            } else {
                                $blockImageOptions = [];
                                $blockImageSrcset = $this->Html->getBlockImageSrcset($block);
                                if ($blockImageSrcset !== '') {
                                    // Desktop: Bild max. 500 px breit (bzw. 45 % bei schmalem Fenster), Handy: volle Breite
                                    $blockImageOptions['srcset'] = $blockImageSrcset;
                                    $blockImageOptions['sizes'] = !empty($isMobile) ? '100vw' : '(max-width: 1110px) 45vw, 500px';
                                }
                                echo $this->Html->image($blockImageSrc, $blockImageOptions);
                            }
                            $imageCredit = trim((string)($block->image_credit ?? ''));
                            if ($imageCredit !== '') {
                                echo '<p class="home-block-image-credit">' . h($imageCredit) . '</p>';
                            }
                        echo '</div>';
                    }
                    echo '<div class="home-block-body">';
                        if (!empty($block->heading)) {
                            echo '<h2 class="' . h($blockHeadingFontClass) . '">' . h($block->heading) . '</h2>';
                        }
                        if (!empty($block->content)) {
                            echo '<div class="home-block-text">' . $block->content . '</div>';
                        }
                        $primaryLabel = trim((string)($block->primary_label ?? ''));
                        $primaryHref = trim((string)($block->primary_href ?? ''));
                        $secondaryLabel = trim((string)($block->secondary_label ?? ''));
                        $secondaryHref = trim((string)($block->secondary_href ?? ''));
                        if (($primaryLabel !== '' && $primaryHref !== '') || ($secondaryLabel !== '' && $secondaryHref !== '')) {
                            echo '<div class="header-promo-actions home-block-actions">';
                                if ($primaryLabel !== '' && $primaryHref !== '') {
                                    echo '<a class="btn btn-success primary" href="' . h($primaryHref) . '">' . h($primaryLabel) . '</a>';
                                }
                                if ($secondaryLabel !== '' && $secondaryHref !== '') {
                                    echo '<a class="btn btn-outline-light secondary" href="' . h($secondaryHref) . '">' . h($secondaryLabel) . '</a>';
                                }
                            echo '</div>';
                        }
                    echo '</div>';
                echo '</div>';
            echo '</article>';
        }
    echo '</section>';
}

if (NewsletterSubscriberService::isEnabled()) {
    echo $this->element('Newsletter/signupForm', ['variant' => 'teaser']);
}

if (!empty($blogPosts) && $blogPosts->count() > 0) {
    echo '<h1 class="news">'.__('News').'</h1>';
}
if (!empty($blogPosts) && $blogPosts->count() > 0) {
    echo '<div class="blog-carousel">';
        echo '<button type="button" class="products-nav blog-nav blog-nav-prev" aria-label="zurück" onclick="document.querySelector(\'.blog-wrapper\').scrollBy({left: -280, behavior: \'smooth\'})">&#8249;</button>';
        echo $this->element('blogPosts', [
            'blogPosts' => $blogPosts,
            'useCarousel' => false
        ]);
        echo '<button type="button" class="products-nav blog-nav blog-nav-next" aria-label="weiter" onclick="document.querySelector(\'.blog-wrapper\').scrollBy({left: 280, behavior: \'smooth\'})">&#8250;</button>';
    echo '</div>';
}

if (Configure::read('appDb.FCS_FOODCOOPS_MAP_ENABLED')) {
    echo $this->element('foodCoopShopInstancesMap', [
        'isFirstElement' => empty($blogPosts) || $blogPosts->count() == 0
    ]);
}
?>
