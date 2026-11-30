<?php
declare(strict_types=1);

/**
 * Rezeptliste: nutzt dieselben Blog-Karten wie der Blog (Bilder aus blog_posts).
 */
?>

<h1><?php echo h($title_for_layout); ?></h1>

<?php
echo $this->element('blogPosts', [
    'blogPosts' => $recipes,
    'useCarousel' => false,
]);
