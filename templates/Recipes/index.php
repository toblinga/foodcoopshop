<?php
declare(strict_types=1);

$this->element('addScript', ['script' =>
    \Cake\Core\Configure::read('app.jsNamespace').".Helper.init();"
]);

/**
 * Rezeptliste: Rasteransicht wie bisher, Daten und Bilder kommen aus den Blog-Beitraegen (blog_posts).
 */
?>

<h1><?php echo h($title_for_layout); ?></h1>

<div class="recipes-grid">
<?php foreach ($recipes as $recipe) {
    $recipeUrl = $this->Slug->getBlogPostDetail((int) $recipe->id_blog_post, $recipe->title);
    $imageSrc = $this->Html->getBlogPostImageSrc($recipe, 'single');
    ?>
    <article class="recipe-card">
        <a href="<?php echo h($recipeUrl); ?>">
            <?php echo $this->Html->responsiveImage($imageSrc, $this->Html->getBlogPostResponsiveImageData($recipe), [
                'lazy' => 'native',
                'sizes' => '(max-width: 767px) 100vw, 400px',
                'alt' => (string) $recipe->title,
            ]); ?>
        </a>
        <div class="recipe-card-body">
            <h3>
                <a href="<?php echo h($recipeUrl); ?>"><?php echo h($recipe->title); ?></a>
            </h3>
            <?php if (!empty($recipe->short_description)) { ?>
                <p><?php echo h($recipe->short_description); ?></p>
            <?php } ?>
        </div>
    </article>
<?php } ?>
</div>
