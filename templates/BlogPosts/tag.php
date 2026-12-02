<?php
declare(strict_types=1);
/**
 * Stichwort-Seite: alle Beitraege zu einem Stichwort, neueste zuerst
 */
use Cake\Core\Configure;

// Helper.init() blendet #container ein; ohne den Aufruf bleibt die Seite am Desktop leer
$this->element('addScript', ['script' =>
    Configure::read('app.jsNamespace').".Helper.init();"
]);
?>
<h1><?php echo h($blogTag->name); ?></h1>
<?php
echo $this->element('blogPosts', [
    'blogPosts' => $blogPosts,
    'useCarousel' => false
]);
?>
