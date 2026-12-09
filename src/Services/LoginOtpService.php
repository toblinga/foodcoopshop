<?php
declare(strict_types=1);

namespace App\Services;

use App\Mailer\AppMailer;
use App\Model\Entity\Customer;
use Cake\Core\Configure;
use Cake\I18n\DateTime;
use Cake\Log\Log;
use Cake\ORM\TableRegistry;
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
 * Einmal-Code-Login per E-Mail.
 *
 * Sicherheitsregeln:
 * - Codes werden nur als HMAC-SHA256 (Schluessel: Security::getSalt()) gespeichert, nie im Klartext
 * - Codes laufen nach FCS_OTP_VALIDITY_MINUTES ab (Standard 10)
 * - Maximal 5 falsche Eingaben pro Code, danach ist der Code verbraucht
 * - Maximal 3 Code-Anforderungen pro Konto in 15 Minuten
 * - Ein neuer Code macht alle aelteren, unbenutzten Codes desselben Kontos ungueltig
 * - Codes werden nie geloggt
 */
class LoginOtpService
{

    public const CODE_LENGTH = 6;
    public const MAX_ATTEMPTS = 5;
    public const MAX_REQUESTS_PER_WINDOW = 3;
    public const REQUEST_WINDOW_MINUTES = 15;
    public const DEFAULT_VALIDITY_MINUTES = 10;

    /**
     * Session-Schluessel: Id des Kontos, das gerade einen Code angefordert hat
     */
    public const SESSION_KEY_CUSTOMER_ID = 'LoginOtp.customerId';

    public static function isEnabled(): bool
    {
        $value = Configure::read('appDb.FCS_OTP_LOGIN_ENABLED');
        return $value === null ? true : (bool) (int) $value;
    }

    public static function getValidityMinutes(): int
    {
        $value = (int) Configure::read('appDb.FCS_OTP_VALIDITY_MINUTES');
        return $value > 0 ? $value : self::DEFAULT_VALIDITY_MINUTES;
    }

    public function hashCode(string $code): string
    {
        return hash_hmac('sha256', $code, Security::getSalt());
    }

    public function generateCode(): string
    {
        $max = (10 ** self::CODE_LENGTH) - 1;
        return str_pad((string) random_int(0, $max), self::CODE_LENGTH, '0', STR_PAD_LEFT);
    }

    /**
     * Erzeugt einen Code und versendet ihn per E-Mail.
     * Gibt false zurueck, wenn das Rate-Limit erreicht ist (Aufrufer zeigt trotzdem dieselbe Meldung).
     */
    public function requestCode(Customer $customer): bool
    {
        // Einmal-Code nur fuer Kundenkonten, nicht fuer Admin-Konten
        if (!self::isEligible($customer)) {
            return false;
        }

        $table = TableRegistry::getTableLocator()->get('LoginOtps');
        $customerId = (int) $customer->id_customer;
        $now = DateTime::now();

        $recentRequests = $table->find()
            ->where([
                'id_customer' => $customerId,
                'created >=' => $now->subMinutes(self::REQUEST_WINDOW_MINUTES),
            ])
            ->count();
        if ($recentRequests >= self::MAX_REQUESTS_PER_WINDOW) {
            return false;
        }

        // aeltere, noch nicht verbrauchte Codes ungueltig machen
        $table->updateAll(['used' => true], ['id_customer' => $customerId, 'used' => false]);

        $code = $this->generateCode();
        $validityMinutes = self::getValidityMinutes();
        $entity = $table->newEntity([
            'id_customer' => $customerId,
            'code_hash' => $this->hashCode($code),
            'expires' => $now->addMinutes($validityMinutes),
            'attempts' => 0,
            'used' => false,
            'created' => $now,
        ]);
        $table->saveOrFail($entity);

        // Direktversand statt Queue: der Code darf nicht als Klartext in queued_jobs landen.
        // Den Code im Fehlerfall nicht loggen, nur die Exception-Klasse.
        $email = new AppMailer();
        $email->viewBuilder()->setTemplate('login_otp_code');
        $email->setSubject(__('Your_one_time_code_for_{0}', [Configure::read('appDb.FCS_APP_NAME')]))
            ->setTo($customer->email)
            ->setViewVars([
                'code' => $code,
                'customer' => $customer,
                'validityMinutes' => $validityMinutes,
            ]);
        $email->setTransport(MailTransportService::getTransportName());
        try {
            MailTransportService::waitForSendSlot();
            $email->deliver();
        } catch (\Throwable $e) {
            // Code als verbraucht markieren, damit er nicht mehr nutzbar ist
            $table->updateAll(['used' => true], ['id' => $entity->id]);
            Log::error('Einmal-Code-Mail konnte nicht gesendet werden: ' . get_class($e));
            return false;
        }

        return true;
    }

    /**
     * Nur Kundenkonten (Mitglieder und Selbstbedienungs-Kunden) duerfen sich per Einmal-Code anmelden.
     * Admin-, Superadmin- und Hersteller-Konten nicht.
     */
    public static function isEligible(Customer $customer): bool
    {
        return $customer->isCustomer();
    }

    /**
     * Prueft den eingegebenen Code. Bei Erfolg wird der Code als verbraucht markiert.
     * Jede falsche Eingabe erhoeht den Fehlzaehler des aktuellen Codes.
     */
    public function verifyCode(int $customerId, string $input): bool
    {
        $table = TableRegistry::getTableLocator()->get('LoginOtps');
        $now = DateTime::now();

        $otp = $table->find()
            ->where([
                'id_customer' => $customerId,
                'used' => false,
                'expires >' => $now,
            ])
            ->orderByDesc('id')
            ->first();
        if ($otp === null || $otp->attempts >= self::MAX_ATTEMPTS) {
            return false;
        }

        $input = preg_replace('/\s+/', '', $input) ?? '';
        if (preg_match('/^\d{' . self::CODE_LENGTH . '}$/', $input) === 1
            && hash_equals((string) $otp->code_hash, $this->hashCode($input))) {
            // atomar: nur einmal verbrauchbar, auch bei parallelen Anfragen
            return $table->updateAll(['used' => true], ['id' => $otp->id, 'used' => false]) === 1;
        }

        $otp->attempts = $otp->attempts + 1;
        $table->saveOrFail($otp);
        return false;
    }

}
