<?php
declare(strict_types=1);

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

namespace App\Test\TestCase\Services\Pdf;

use App\Services\Pdf\AppTcpdfService;
use Cake\TestSuite\TestCase;

/**
 * Security-Review F3: PDFs duerfen keine Bilder/Stylesheets von URLs nachladen.
 */
class AppTcpdfServiceTest extends TestCase
{

    public function testExternalImagesAndStylesheetsAreRemoved(): void
    {
        $html = '<p>Kommentar <img src="http://127.0.0.1:8080/intern.png"> und <IMG SRC=\'https://example.com/a.jpg\' width="5">'
            . '<img src=//example.com/b.png><img src="file:///etc/passwd"><img alt="ohne Quelle">'
            . '<link rel="stylesheet" href="http://10.0.0.1/a.css"></p>';
        $this->assertSame('<p>Kommentar  und </p>', AppTcpdfService::removeExternalResources($html));
    }

    public function testLocalAndEmbeddedImagesStay(): void
    {
        $logo = ROOT . DS . 'webroot' . DS . 'img' . DS . 'order-round-box.svg';
        $html = '<img src="' . $logo . '" height="12"><img src="@iVBORw0KGgo=">';
        $this->assertSame($html, AppTcpdfService::removeExternalResources($html));
    }

    public function testLocalPathsOutsideProjectAreRemoved(): void
    {
        $html = '<img src="/etc/hostname"><img src="' . ROOT . DS . 'webroot' . DS . '..' . DS . '..' . DS . 'etc' . DS . 'hostname">'
            . '<img src="' . ROOT . DS . 'gibt-es-nicht.png">';
        $this->assertSame('', AppTcpdfService::removeExternalResources($html));
    }

}
