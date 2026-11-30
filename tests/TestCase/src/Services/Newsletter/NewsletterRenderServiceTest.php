<?php
declare(strict_types=1);

namespace App\Test\TestCase\src\Services\Newsletter;

use App\Services\Newsletter\NewsletterRenderService;
use App\Test\TestCase\AppCakeTestCase;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Listen im Newsletter-Text: leere Punkte fallen weg, echte Listen bleiben,
 * Anreden werden nie als nummerierte Liste ausgegeben.
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class NewsletterRenderServiceTest extends AppCakeTestCase
{

    public function testEmptyListItemsAreRemoved(): void
    {
        $html = '<ul><li>Erster Punkt</li><li></li><li>&nbsp;</li><li><br></li><li>Zweiter Punkt</li></ul>';
        $result = NewsletterRenderService::cleanListHtml($html);
        $this->assertSame('<ul><li>Erster Punkt</li><li>Zweiter Punkt</li></ul>', $result);
    }

    public function testListWithOnlyEmptyItemsIsRemoved(): void
    {
        $this->assertSame('<p>Text</p>', NewsletterRenderService::cleanListHtml('<p>Text</p><ol><li></li></ol>'));
    }

    public function testNormalListsArePreserved(): void
    {
        $html = '<ol><li>Eins</li><li>Zwei <strong>fett</strong></li></ol><ul><li>Punkt</li></ul>';
        $this->assertSame($html, NewsletterRenderService::cleanListHtml($html));
    }

    public function testGreetingInListBecomesParagraph(): void
    {
        $html = '<ol><li>Hallo {{vorname|liebe Mitglieder}}!</li><li>Dein Text</li></ol>';
        $expected = '<p>Hallo {{vorname|liebe Mitglieder}}!</p><p>Dein Text</p>';
        $this->assertSame($expected, NewsletterRenderService::cleanListHtml($html));
    }

    public function testSanitizeHtmlKeepsListsAndDropsEmptyItems(): void
    {
        $service = new NewsletterRenderService();
        $result = $service->sanitizeHtml('<ul><li>A</li><li><br></li></ul><p>Text</p>');
        $this->assertSame('<ul><li>A</li></ul><p>Text</p>', $result);
    }

}
