<?php
declare(strict_types=1);

namespace App\Authenticator;

use ArrayAccess;
use Authentication\Authenticator\CookieAuthenticator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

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

/**
 * Remember-me-Cookie mit gleitender Lebensdauer.
 *
 * Standard-CookieAuthenticator setzt den Cookie nur bei angehakter Checkbox und nur auf der Login-URL.
 * Diese Klasse setzt den Cookie zusaetzlich,
 * - wenn das Request-Attribut ATTRIBUTE_REMEMBER_ME gesetzt ist (Einmal-Code-Login), oder
 * - wenn der Request bereits einen Cookie enthaelt (gleitende Verlaengerung bei jeder Aktivitaet).
 *
 * Der Token enthaelt einen HMAC ueber Benutzername, Passwort-Hash und Ablaufzeit.
 * Aendert sich das Passwort (und damit der Hash), ist der Cookie ungueltig.
 */
class AppCookieAuthenticator extends CookieAuthenticator
{

    public const COOKIE_NAME = 'CookieAuth';
    public const ATTRIBUTE_REMEMBER_ME = 'fcsRememberMe';

    /**
     * @return array{request: ServerRequestInterface, response: ResponseInterface}
     */
    public function persistIdentity(
        ServerRequestInterface $request,
        ResponseInterface $response,
        ArrayAccess|array $identity,
    ): array {
        $cookies = $request->getCookieParams();
        $keepCookie = $request->getAttribute(self::ATTRIBUTE_REMEMBER_ME) === true
            || isset($cookies[self::COOKIE_NAME]);

        if (!$keepCookie) {
            return parent::persistIdentity($request, $response, $identity);
        }

        $value = $this->_createToken($identity);
        $cookie = $this->_createCookie($value);

        return [
            'request' => $request,
            'response' => $response->withAddedHeader('Set-Cookie', $cookie->toHeaderValue()),
        ];
    }

}
