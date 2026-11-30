<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Services\Redirect\RedirectService;
use Cake\Http\Exception\MissingControllerException;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Response;
use Cake\Routing\Exception\MissingRouteException;
use Cake\Routing\Router;
use Cake\Utility\Inflector;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * 404-Fallback für Weiterleitungen alter URLs.
 *
 * Wird nur wirksam, wenn die Antwort ohnehin 404 wäre. Pfade, die auf eine vorhandene
 * Controller-Action routen (inkl. CMS-Seiten), werden nie umgeleitet.
 * Die Zuordnung kommt aus der Tabelle redirects (gecacht, siehe RedirectService).
 * Ein unbekannter Controller (MissingControllerException, z. B. alte Einzelsegment-Adressen)
 * wird wie ein 404 behandelt. Unbekannte Actions (MissingActionException) sind bewusst nicht
 * eingeschlossen: Ein Controller mit fehlender Action ist eher ein Code-Fehler als eine alte URL.
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class RedirectFallbackMiddleware implements MiddlewareInterface
{

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = null;
        $exception = null;
        try {
            $response = $handler->handle($request);
        } catch (MissingRouteException | MissingControllerException | NotFoundException $e) {
            $exception = $e;
        }

        if ($response !== null && $response->getStatusCode() !== 404) {
            return $response;
        }

        $redirect = $this->buildRedirect($request);
        if ($redirect !== null) {
            return $redirect;
        }

        if ($response === null) {
            throw $exception ?? new NotFoundException();
        }
        return $response;
    }

    private function buildRedirect(ServerRequestInterface $request): ?ResponseInterface
    {
        $path = rawurldecode($request->getUri()->getPath());
        $path = RedirectService::normalizePath($path);
        if ($path === '' || str_starts_with($path, '/api/')) {
            return null;
        }

        $entry = RedirectService::findRedirect($path, RedirectService::getMap());
        if ($entry === null || $this->isExistingRoute($request)) {
            return null;
        }

        $location = RedirectService::buildLocation($entry['target_path'], $request->getUri()->getQuery());
        return (new Response())
            ->withStatus($entry['status_code'])
            ->withHeader('Location', $location);
    }

    /**
     * True, wenn der Pfad auf ein Plugin oder eine vorhandene Controller-Action routet.
     */
    private function isExistingRoute(ServerRequestInterface $request): bool
    {
        try {
            $params = Router::parseRequest($request);
        } catch (MissingRouteException) {
            return false;
        }

        if (!empty($params['plugin'])) {
            return true;
        }
        $controller = (string)($params['controller'] ?? '');
        $action = (string)($params['action'] ?? 'index');
        if ($controller === '') {
            return false;
        }

        $class = 'App\\Controller\\' . Inflector::camelize($controller) . 'Controller';
        return class_exists($class) && method_exists($class, Inflector::variable($action));
    }

}
