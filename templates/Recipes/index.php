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
    echo $this->element('recipeCard', [
        'recipe' => $recipe,
    ]);
} ?>
</div>
