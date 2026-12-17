<?php
declare(strict_types=1);

namespace Admin\Traits\Products;

use Cake\Core\Configure;
use App\Services\FolderService;
use App\Services\ResponsiveImageService;
use Intervention\Image\ImageManager;
use Intervention\Image\Drivers\Imagick\Driver;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * @since         FoodCoopShop 4.0.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @author        Mario Rothauer <office@foodcoopshop.com>
 * @copyright     Copyright (c) Mario Rothauer, https://www.rothauer-it.com
 * @link          https://www.foodcoopshop.com
 */

trait SaveUploadedImageTrait 
{

    public function saveUploadedImageProduct(): void
    {
        $this->request = $this->request->withParam('_ext', 'json');

        $productId = (int) $this->getRequest()->getData('objectId');
        $filename = $this->getRequest()->getData('filename');
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        // optionaler Bildnachweis; leer = kein Credit (wird beim Ersetzen des Bildes ebenfalls geleert)
        $credit = mb_substr(trim((string) $this->getRequest()->getData('credit')), 0, 255);
        $credit = $credit === '' ? null : $credit;

        $productsTable = $this->getTableLocator()->get('Products');
        $product = $productsTable->find('all',
            conditions: [
                'Products.id_product' => $productId,
            ],
            contain: [
                'Images',
                'Manufacturers'
            ]
        )->first();

        // nur der Credit wurde geaendert (Bild unveraendert): nur speichern
        if ($filename === null || $filename === '') {
            if (!empty($product->image)) {
                $imagesTable = $this->getTableLocator()->get('Images');
                $imagesTable->save($imagesTable->patchEntity($product->image, ['credit' => $credit]));
                $productsTable->clearProductCache();
            }
            $this->set(['status' => 1, 'msg' => 'success', 'imageId' => $product->image->id_image ?? 0]);
            $this->viewBuilder()->setOption('serialize', ['status', 'msg', 'imageId']);
            return;
        }

        if (empty($product->image)) {
            $imagesTable = $this->getTableLocator()->get('Images');
            // product does not yet have image => create the necessary record
            $image = $imagesTable->save(
                $imagesTable->newEntity(
                    ['id_product' => $productId, 'credit' => $credit]
                )
            );
        } else {
            $imagesTable = $this->getTableLocator()->get('Images');
            $image = $imagesTable->save($imagesTable->patchEntity($product->image, ['credit' => $credit]));
            // cache needs to be cleared manually because neither image nor product record is changed
            $productsTable->clearProductCache();
        }

        // not (yet) implemented for attributes, only for productIds!
        $imageIdAsPath = Configure::read('app.htmlHelper')->getProductImageIdAsPath($image->id_image);
        $thumbsPath = Configure::read('app.htmlHelper')->getProductThumbsPath($imageIdAsPath);

        FolderService::nonRecursivelyRemoveAllFiles($thumbsPath);
        if (!file_exists($thumbsPath)) {
            mkdir($thumbsPath, 0755, true);
        }

        $manager = new ImageManager(new Driver());
        foreach (Configure::read('app.productImageSizes') as $thumbSize => $options) {

            $physicalImage = $manager->decodePath(WWW_ROOT . $filename);
            // make portrait images smaller
            if ($physicalImage->height() > $physicalImage->width()) {
                $thumbSize = (int) round($thumbSize * ($physicalImage->width() / $physicalImage->height()), 0);
            }
            $physicalImage->scale($thumbSize);
            $thumbsFileName = $thumbsPath . DS . $image->id_image . $options['suffix'] . '.' . $extension;
            $physicalImage
                ->save($thumbsFileName, quality: 100);
        }

        // hochaufloesende Bilder: Original geschuetzt ablegen, Breitenstaffel inkl. WebP erzeugen
        (new ResponsiveImageService())->processUpload(ResponsiveImageService::TYPE_PRODUCT, (int) $image->id_image, WWW_ROOT . explode('?', (string) $filename)[0]);

        $actionLogMessage = __('A_new_image_was_uploaded_to_product_{0}_from_manufacturer_{1}.', [
            '<b>' . $product->name . '</b>',
            '<b>' . $product->manufacturer->name . '</b>'
        ]);
        $this->Flash->success($actionLogMessage);
        $actionLogsTable = $this->getTableLocator()->get('ActionLogs');
        $actionLogsTable->customSave('product_image_added', $this->identity->getId(), $productId, 'products', $actionLogMessage);

        $this->getRequest()->getSession()->write('highlightedRowId', $productId);

        $this->set([
            'status' => 1,
            'msg' => 'success',
            'imageId' => $image->id_image,
        ]);
        $this->viewBuilder()->setOption('serialize', ['status', 'msg', 'imageId']);
    }

}
