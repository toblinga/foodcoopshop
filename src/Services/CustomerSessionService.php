<?php
declare(strict_types=1);

namespace App\Services;

use Cake\Core\Configure;
use Cake\Datasource\EntityInterface;
use Cake\Http\ServerRequest;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;
use Cake\Routing\Router;
use Cake\Utility\Security;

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
 * Sitzungsuebersicht im Profil.
 *
 * Jede Anmeldung bekommt ein zufaelliges Token. Es liegt im Cookie FCS_SESSION (und in der Session),
 * in der Datenbank nur als HMAC-Hash (fcs_customer_sessions.session_key).
 * Bei jedem Request mit Identitaet wird geprueft, ob der Eintrag nicht revoked ist.
 * Alle Abfragen sind an id_customer gebunden, damit fremde Sitzungen weder sichtbar noch beendbar sind.
 */
class CustomerSessionService
{

    public const COOKIE_NAME = 'FCS_SESSION';
    public const SESSION_KEY_TOKEN = 'FCS.sessionToken';
    public const SESSION_KEY_PENDING_LOGIN = 'FCS.pendingLogin';
    public const SESSION_KEY_VERSION = 'FCS.sessionVersion';
    public const METHOD_PASSWORD = 'password';
    public const METHOD_OTP = 'otp';

    private const TOUCH_INTERVAL_SECONDS = 60;
    private const DEFAULT_REMEMBER_ME_DAYS = 180;

    public static function hashToken(string $token): string
    {
        return hash_hmac('sha256', $token, Security::getSalt());
    }

    public static function getRememberMeDays(): int
    {
        $days = (int) Configure::read('appDb.FCS_REMEMBER_ME_DAYS');
        return $days > 0 ? $days : self::DEFAULT_REMEMBER_ME_DAYS;
    }

    /**
     * Token aus der Session, sonst aus dem Cookie (z. B. nach Cookie-Anmeldung in neuer Session)
     */
    public static function getCurrentToken(ServerRequest $request): ?string
    {
        $fromSession = $request->getSession()->read(self::SESSION_KEY_TOKEN);
        if (is_string($fromSession) && $fromSession !== '') {
            return $fromSession;
        }
        $fromCookie = $request->getCookie(self::COOKIE_NAME);
        return is_string($fromCookie) && $fromCookie !== '' ? $fromCookie : null;
    }

    /**
     * Legt einen Eintrag an und gibt das Klartext-Token zurueck (nur fuer Cookie und Session).
     */
    public function createSession(int $customerId, string $method, ?string $userAgent, ?string $token = null): string
    {
        $token ??= bin2hex(random_bytes(32));
        $table = TableRegistry::getTableLocator()->get('CustomerSessions');
        $now = DateTime::now();
        $entity = $table->newEntity([
            'id_customer' => $customerId,
            'session_key' => self::hashToken($token),
            'login_method' => $method,
            'created' => $now,
            'last_seen' => $now,
            'user_agent_short' => self::shortUserAgent($userAgent),
            'revoked' => false,
        ]);
        $table->saveOrFail($entity);
        return $token;
    }

    /**
     * Eintrag fuer eine bestehende Anmeldung nachtragen (Altbestand, Anmeldung ueber den Remember-me-Cookie).
     * Ohne gemeinsame PHP-Session (z. B. mehrere wiederhergestellte Tabs) kommen mehrere Requests gleichzeitig an.
     * Alle schicken denselben Remember-me-Cookie: daraus wird das Token abgeleitet, damit nur ein Eintrag entsteht.
     */
    public function createSessionForExistingLogin(int $customerId, ?string $userAgent, mixed $rememberMeCookie): string
    {
        if (empty($rememberMeCookie)) {
            return $this->createSession($customerId, self::METHOD_PASSWORD, $userAgent);
        }

        $cookieValue = is_string($rememberMeCookie) ? $rememberMeCookie : json_encode($rememberMeCookie);
        $token = self::hashToken('rememberMe|' . $userAgent . '|' . $cookieValue);
        $connection = TableRegistry::getTableLocator()->get('CustomerSessions')->getConnection();
        $lockName = 'fcs_session_' . substr(self::hashToken($token), 0, 40);
        $connection->execute('SELECT GET_LOCK(?, 5)', [$lockName])->fetchAll();
        try {
            if ($this->findOwnSession($customerId, $token) === null) {
                $this->createSession($customerId, self::METHOD_PASSWORD, $userAgent, $token);
            }
        } finally {
            $connection->execute('SELECT RELEASE_LOCK(?)', [$lockName])->fetchAll();
        }
        return $token;
    }

    /**
     * Neue Anmeldung in einem Browser, dessen Eintrag noch gilt: Eintrag aktualisieren statt einen zweiten anzulegen.
     */
    public function renewSession(EntityInterface $session, string $method, ?string $userAgent): void
    {
        $now = DateTime::now();
        TableRegistry::getTableLocator()->get('CustomerSessions')->updateAll(
            [
                'login_method' => $method,
                'created' => $now,
                'last_seen' => $now,
                'user_agent_short' => self::shortUserAgent($userAgent),
            ],
            ['id' => $session->get('id')],
        );
    }

    public function findOwnSession(int $customerId, string $token): ?EntityInterface
    {
        return TableRegistry::getTableLocator()->get('CustomerSessions')->find()
            ->where([
                'id_customer' => $customerId,
                'session_key' => self::hashToken($token),
            ])
            ->first();
    }

    /**
     * Aktualisiert "zuletzt aktiv" hoechstens einmal pro Minute (weniger Schreibzugriffe).
     */
    public function touchSession(EntityInterface $session): void
    {
        $lastSeen = $session->get('last_seen');
        if ($lastSeen instanceof DateTime && DateTime::now()->toUnixString() - $lastSeen->toUnixString() < self::TOUCH_INTERVAL_SECONDS) {
            return;
        }
        TableRegistry::getTableLocator()->get('CustomerSessions')->updateAll(
            ['last_seen' => DateTime::now()],
            ['id' => $session->get('id')],
        );
    }

    /**
     * Beendet eine Sitzung des Kontos. Gibt 0 zurueck, wenn sie nicht dem Konto gehoert oder schon beendet ist.
     */
    public function revokeOwnSession(int $customerId, int $sessionRowId): int
    {
        return TableRegistry::getTableLocator()->get('CustomerSessions')->updateAll(
            ['revoked' => true],
            ['id' => $sessionRowId, 'id_customer' => $customerId, 'revoked' => false],
        );
    }

    /**
     * Beendet alle aktiven Sitzungen des Kontos bis auf die mit $keepToken (falls angegeben).
     */
    public function revokeOtherSessions(int $customerId, ?string $keepToken): int
    {
        $conditions = ['id_customer' => $customerId, 'revoked' => false];
        if ($keepToken !== null) {
            $conditions['session_key !='] = self::hashToken($keepToken);
        }
        return TableRegistry::getTableLocator()->get('CustomerSessions')->updateAll(['revoked' => true], $conditions);
    }

    /**
     * "Alle beenden": alle Sitzungen revoken und Sitzungsversion des Kontos in einer Transaktion erhoehen.
     */
    public function revokeAllSessionsAndBumpVersion(int $customerId): void
    {
        $customersTable = TableRegistry::getTableLocator()->get('Customers');
        $customersTable->getConnection()->transactional(function () use ($customerId, $customersTable) {
            $this->revokeOtherSessions($customerId, null);
            $customersTable->updateAll(
                ['session_version' => $customersTable->query()->expr('session_version + 1')],
                ['id_customer' => $customerId],
            );
        });
    }

    /**
     * @return list<array{entity: EntityInterface, current: bool}>
     */
    public function listActiveSessions(int $customerId, ?string $currentToken): array
    {
        $keepHash = $currentToken !== null ? self::hashToken($currentToken) : null;
        $rows = TableRegistry::getTableLocator()->get('CustomerSessions')->find()
            ->where([
                'id_customer' => $customerId,
                'revoked' => false,
                'last_seen >=' => DateTime::now()->subDays(self::getRememberMeDays()),
            ])
            ->orderByDesc('last_seen')
            ->all();

        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'entity' => $row,
                'current' => $keepHash !== null && $row->get('session_key') === $keepHash,
            ];
        }
        return $result;
    }

    /**
     * Wird aus CustomersTable::beforeSave aufgerufen, wenn sich das Passwort aendert (innerhalb der Save-Transaktion).
     * Die aktuelle Sitzung bleibt bestehen, alle anderen werden beendet, und die Sitzungsversion der
     * aktuellen Sitzung wird nachgezogen, damit die Versionspruefung sie nicht abmeldet.
     */
    public static function onPasswordChanged(int $customerId, int $newVersion): void
    {
        $request = Router::getRequest();
        $keepToken = $request !== null ? self::getCurrentToken($request) : null;

        (new self())->revokeOtherSessions($customerId, $keepToken);

        if ($request !== null && $keepToken !== null) {
            $request->getSession()->write(self::SESSION_KEY_VERSION, $newVersion);
        }
    }

    /**
     * Gekuerzte Geraetebeschreibung aus dem User-Agent, z. B. "Chrome unter Android". Keine IP-Adresse.
     */
    public static function shortUserAgent(?string $userAgent): string
    {
        if ($userAgent === null || trim($userAgent) === '') {
            return '';
        }

        $os = '';
        if (preg_match('/Android/i', $userAgent)) {
            $os = 'Android';
        } elseif (preg_match('/iPhone|iPad|iPod/i', $userAgent)) {
            $os = 'iOS';
        } elseif (preg_match('/Windows/i', $userAgent)) {
            $os = 'Windows';
        } elseif (preg_match('/Macintosh|Mac OS X/i', $userAgent)) {
            $os = 'macOS';
        } elseif (preg_match('/CrOS/i', $userAgent)) {
            $os = 'ChromeOS';
        } elseif (preg_match('/Linux/i', $userAgent)) {
            $os = 'Linux';
        }

        if (preg_match('/Edg\//', $userAgent)) {
            $browser = 'Edge';
        } elseif (preg_match('/OPR\/|Opera/', $userAgent)) {
            $browser = 'Opera';
        } elseif (preg_match('/SamsungBrowser/', $userAgent)) {
            $browser = 'Samsung Internet';
        } elseif (preg_match('/Firefox|FxiOS/', $userAgent)) {
            $browser = 'Firefox';
        } elseif (preg_match('/Chrome|CriOS/', $userAgent)) {
            $browser = 'Chrome';
        } elseif (preg_match('/Safari/', $userAgent)) {
            $browser = 'Safari';
        } else {
            $browser = 'Browser';
        }

        return $os === '' ? $browser : $browser . ' unter ' . $os;
    }

}
