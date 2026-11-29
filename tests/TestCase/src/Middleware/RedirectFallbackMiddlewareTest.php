<?php
declare(strict_types=1);

namespace App\Test\TestCase\Middleware;

use App\Services\Redirect\RedirectService;
use App\Test\TestCase\AppCakeTestCase;
use Cake\ORM\TableRegistry;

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
class RedirectFallbackMiddlewareTest extends AppCakeTestCase
{

    public function setUp(): void
    {
        parent::setUp();
        $this->truncateRedirects();
        RedirectService::clearCache();
    }

    public function tearDown(): void
    {
        $this->truncateRedirects();
        RedirectService::clearCache();
        parent::tearDown();
    }

    private function truncateRedirects(): void
    {
        TableRegistry::getTableLocator()->get('Redirects')->deleteAll(['id IS NOT' => null]);
    }

    private function addRedirect(string $source, string $target, int $status = 301): void
    {
        $table = TableRegistry::getTableLocator()->get('Redirects');
        $table->saveOrFail($table->newEntity([
            'source_path' => $source,
            'target_path' => $target,
            'status_code' => $status,
        ]));
    }

    public function testMatchingOldPathRedirectsAndKeepsQueryString(): void
    {
        $this->addRedirect('/old-page', '/new-page/');

        $this->get('/old-page/?foo=bar&baz=1');

        $this->assertResponseCode(301);
        $this->assertHeader('Location', '/new-page/?foo=bar&baz=1');
    }

    public function testRedirectWithStatus302(): void
    {
        $this->addRedirect('/old-temp', '/new-temp/', 302);

        $this->get('/old-temp');

        $this->assertResponseCode(302);
        $this->assertHeader('Location', '/new-temp/');
    }

    public function testExistingRouteIsNeverRedirected(): void
    {
        // Eintrag für eine Adresse, die auf eine vorhandene Route geht (Startseite)
        $this->addRedirect('/', '/should-not-be-used/');

        $this->get('/');

        $this->assertNotEquals(301, $this->_response->getStatusCode());
        $this->assertNotEquals('/should-not-be-used/', $this->_response->getHeaderLine('Location'));
    }

    public function testUnknownPathStaysNotFound(): void
    {
        $this->addRedirect('/old-page', '/new-page/');

        $this->get('/does-not-exist-at-all');

        $this->assertResponseCode(404);
    }

}
