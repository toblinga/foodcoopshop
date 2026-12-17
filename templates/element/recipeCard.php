<?php
declare(strict_types=1);

/**
 * Kachel eines Rezepts (Rezeptliste, Suche). Rezepte sind Blog-Beitraege (blog_posts).
 * Titel und Kurztext stehen je nach Herkunft schon HTML-kodiert in der Datenbank, deshalb h() ohne doppelte Kodierung.
 */
$recipeUrl = $this->Slug->getBlogPostDetail((int) $recipe->id_blog_post, $recipe->title);
$imageSrc = $this->Html->getBlogPostImageSrc($recipe, 'single');
?>
<article class="recipe-card">
    <a href="<?php echo h($recipeUrl); ?>">
        <?php echo $this->Html->responsiveImage($imageSrc, $this->Html->getBlogPostResponsiveImageData($recipe), [
            'lazy' => 'native',
            'sizes' => '(max-width: 767px) 100vw, 400px',
            'alt' => html_entity_decode((string) $recipe->title),
        ]); ?>
    </a>
    <div class="recipe-card-body">
        <h3>
            <a href="<?php echo h($recipeUrl); ?>"><?php echo h($recipe->title, false); ?></a>
        </h3>
        <?php if (!empty($recipe->short_description)) { ?>
            <p><?php echo h($recipe->short_description, false); ?></p>
        <?php } ?>
    </div>
</article>
