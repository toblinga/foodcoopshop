<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Automatische Löschung inaktiver Kund:innen (Datenschutzerklärung 3.6.4):
 *
 * 1. Wer seit FCS_INACTIVE_CUSTOMER_AFTER_MONTHS Monaten (36) nicht bestellt hat (ohne Bestellung: seit der
 *    Registrierung, nach einer Reaktion: seit der Reaktion), bekommt eine Ankündigung per E-Mail.
 * 2. Reagiert die Person nicht (Anmeldung oder Bestellung), wird das Konto FCS_INACTIVE_CUSTOMER_NOTICE_DAYS
 *    Tage (28) nach dem Versand der Ankündigung gelöscht – mit der Löschlogik aus dem Admin
 *    (CustomerDeletionService) und deren Sperren.
 * 3. Ist das Löschen gesperrt (Guthaben, offene Bestellungen, …), wird nicht angekündigt bzw. nicht gelöscht,
 *    sondern im Admin angezeigt und einmal per Mail an die Shop-Adresse gemeldet.
 *
 * Betroffen sind nur Konten der Gruppen "Selbstbedienungs-Kunde" und "Mitglied" (im Einzelhandelsmodus "Kunde"),
 * aktive und deaktivierte Konten gleichermaßen (gleiche Frist, gleiche Ausnahmen). Deaktivierte Konten können sich
 * nicht anmelden: Ihre Ankündigung bittet um eine Antwort statt um eine Anmeldung; aktiviert ein Admin das Konto
 * während der Frist wieder (registerReactivation), zählt das als Reaktion. Keine Admins, Superadmins, technischen API-Benutzer, Hersteller-Konten (E-Mail-Adresse eines Herstellers bzw.
 * keine Kundenadresse) und nicht der Hosting-Benutzer.
 *
 * Schutz gegen Massenfehler: je Lauf höchstens FCS_INACTIVE_CUSTOMER_MAX_PER_RUN Ankündigungen und ebenso viele
 * Löschungen; was darüber hinaus fällig ist, kommt in den nächsten Läufen dran und wird gemeldet.
 *
 * Standardmäßig aus (FCS_INACTIVE_CUSTOMER_DELETION_ENABLED). Die Vorschau (getPlan, Trockenlauf) geht immer.
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */

namespace App\Services\DataRetention;

use App\Mailer\AppMailer;
use App\Model\Entity\Customer;
use App\Model\Entity\InactiveCustomerNotice;
use App\Model\Entity\NewsletterSubscriber;
use App\Model\Table\InactiveCustomerNoticesTable;
use App\Services\CustomerDeletionService;
use App\Services\MailTransportService;
use Cake\Core\Configure;
use Cake\Database\Expression\FunctionExpression;
use Cake\Database\Expression\QueryExpression;
use Cake\I18n\DateTime;
use Cake\Log\Log;
use Cake\ORM\TableRegistry;

class InactiveCustomerService
{

    public const DEFAULT_AFTER_MONTHS = 36;
    public const MIN_AFTER_MONTHS = 12;
    public const MAX_AFTER_MONTHS = 120;

    public const DEFAULT_NOTICE_DAYS = 28;
    public const MIN_NOTICE_DAYS = 14;
    public const MAX_NOTICE_DAYS = 365;

    // klein anfangen: zuerst wenige Konten je Lauf, bei Bedarf in den Einstellungen erhöhen
    public const DEFAULT_MAX_PER_RUN = 3;
    public const MIN_MAX_PER_RUN = 1;
    public const MAX_MAX_PER_RUN = 500;

    public const ELIGIBLE_GROUPS = [
        Customer::GROUP_SELF_SERVICE_CUSTOMER,
        Customer::GROUP_MEMBER,
    ];

    // Anmeldungen werden je Sitzung höchstens so oft geprüft (siehe registerLogin)
    public const LOGIN_CHECK_INTERVAL_SECONDS = 900;
    public const SESSION_KEY_LOGIN_CHECKED = 'InactiveCustomerLoginChecked';

    public const EXCLUDED_MANUFACTURER_LOGIN = 'manufacturerLogin';
    public const EXCLUDED_CONTACT_PERSON = 'contactPerson';
    public const EXCLUDED_OTHER_GROUP = 'otherGroup';
    public const EXCLUDED_OTHER = 'other';

    public const PLAN_CANDIDATE_KEYS = ['toNotify', 'waiting', 'toDelete', 'blocked'];

    protected DateTime $now;
    protected CustomerDeletionService $deletionService;

    /**
     * Zähler der zuletzt in getEligibleCustomers() ausgenommenen Konten.
     *
     * @var array<string, int>
     */
    protected array $excluded = [];

    public function __construct(?DateTime $now = null, ?CustomerDeletionService $deletionService = null)
    {
        $this->now = $now ?? DateTime::now();
        $this->deletionService = $deletionService ?? new CustomerDeletionService();
    }

    /**
     * Ankündigen und Löschen nur, wenn beide Schalter an sind: Hauptschalter der Löschfristen
     * (FCS_DATA_RETENTION_ENABLED) und eigener Schalter der Kontolöschung (FCS_INACTIVE_CUSTOMER_DELETION_ENABLED).
     */
    public static function isEnabled(): bool
    {
        return self::isAccountDeletionSwitchedOn() && DataRetentionSettings::isEnabled();
    }

    public static function isAccountDeletionSwitchedOn(): bool
    {
        return (bool)(int)MailTransportService::readSetting('FCS_INACTIVE_CUSTOMER_DELETION_ENABLED');
    }

    public static function getAfterMonths(): int
    {
        return self::readIntSetting('FCS_INACTIVE_CUSTOMER_AFTER_MONTHS', self::DEFAULT_AFTER_MONTHS, self::MIN_AFTER_MONTHS, self::MAX_AFTER_MONTHS);
    }

    public static function getNoticeDays(): int
    {
        return self::readIntSetting('FCS_INACTIVE_CUSTOMER_NOTICE_DAYS', self::DEFAULT_NOTICE_DAYS, self::MIN_NOTICE_DAYS, self::MAX_NOTICE_DAYS);
    }

    public static function getMaxPerRun(): int
    {
        return self::readIntSetting('FCS_INACTIVE_CUSTOMER_MAX_PER_RUN', self::DEFAULT_MAX_PER_RUN, self::MIN_MAX_PER_RUN, self::MAX_MAX_PER_RUN);
    }

    public static function readIntSetting(string $name, int $default, int $min, int $max): int
    {
        $value = MailTransportService::readSetting($name);
        if ($value === null || $value === '' || !is_numeric($value)) {
            return $default;
        }
        return min($max, max($min, (int)$value));
    }

    public function getInactivityCutoff(): DateTime
    {
        return $this->now->subMonths(self::getAfterMonths());
    }

    /**
     * Anmeldung (bzw. Seitenaufruf mit Anmeldung) einer Person mit offener Ankündigung: Löschung abbrechen.
     * Wird aus AppController aufgerufen, höchstens alle LOGIN_CHECK_INTERVAL_SECONDS je Sitzung.
     */
    public static function registerLogin(int $customerId): bool
    {
        $noticesTable = TableRegistry::getTableLocator()->get('InactiveCustomerNotices');
        $now = DateTime::now();
        $affected = $noticesTable->updateAll(
            ['reacted' => $now, 'reaction' => InactiveCustomerNotice::REACTION_LOGIN, 'modified' => $now],
            ['customer_id' => $customerId, 'notified IS NOT' => null, 'reacted IS' => null],
        );
        if ($affected > 0) {
            TableRegistry::getTableLocator()->get('ActionLogs')->customSave(
                'inactive_customer_reacted',
                $customerId,
                $customerId,
                'customers',
                __('Inactive_customers_action_log_reacted_by_login_{0}', [$customerId]),
            );
            return true;
        }
        return false;
    }

    /**
     * Ein Admin hat das Konto (wieder) aktiviert, während eine Ankündigung offen ist: Löschung abbrechen.
     * Für deaktivierte Konten der Weg, das Konto zu behalten (Anmelden geht ohne Aktivierung nicht).
     */
    public static function registerReactivation(int $customerId, int $adminCustomerId): bool
    {
        $noticesTable = TableRegistry::getTableLocator()->get('InactiveCustomerNotices');
        $now = DateTime::now();
        $affected = $noticesTable->updateAll(
            ['reacted' => $now, 'reaction' => InactiveCustomerNotice::REACTION_REACTIVATED, 'modified' => $now],
            ['customer_id' => $customerId, 'notified IS NOT' => null, 'reacted IS' => null],
        );
        if ($affected > 0) {
            TableRegistry::getTableLocator()->get('ActionLogs')->customSave(
                'inactive_customer_reacted',
                $adminCustomerId,
                $customerId,
                'customers',
                __('Inactive_customers_action_log_reacted_by_reactivation_{0}', [$customerId]),
            );
            return true;
        }
        return false;
    }

    /**
     * Zahl der Kandidaten (angekündigt oder anzukündigen: toNotify, waiting, toDelete, blocked) und wie viele
     * davon deaktiviert sind, gesamt und je Gruppe des Plans.
     *
     * @param array<string, mixed> $plan
     * @return array{candidates: int, disabled: int, byKey: array<string, int>}
     */
    public static function countDisabled(array $plan): array
    {
        $result = ['candidates' => 0, 'disabled' => 0, 'byKey' => []];
        foreach (self::PLAN_CANDIDATE_KEYS as $key) {
            $disabled = count(array_filter($plan[$key], fn(array $row): bool => !$row['active']));
            $result['byKey'][$key] = $disabled;
            $result['disabled'] += $disabled;
            $result['candidates'] += count($plan[$key]);
        }
        return $result;
    }

    /**
     * Vorschau: was ein Lauf jetzt tun würde. Ändert nichts.
     *
     * Jede Zeile: id, name, email, active, registered, lastOrder, reference (Beginn der Inaktivität),
     * notice (Entity oder null), deleteFrom (frühestes Löschdatum oder null), blockers (Gründe).
     *
     * @return array{
     *   toNotify: list<array<string, mixed>>,
     *   waiting: list<array<string, mixed>>,
     *   toDelete: list<array<string, mixed>>,
     *   blocked: list<array<string, mixed>>,
     *   reactions: list<array<string, mixed>>,
     *   cutoff: DateTime,
     *   afterMonths: int,
     *   noticeDays: int,
     *   maxPerRun: int,
     *   enabled: bool,
     *   excluded: array<string, int>
     * }
     */
    public function getPlan(): array
    {
        $cutoff = $this->getInactivityCutoff();
        $noticeDays = self::getNoticeDays();
        $plan = [
            'toNotify' => [],
            'waiting' => [],
            'toDelete' => [],
            'blocked' => [],
            'reactions' => [],
            'cutoff' => $cutoff,
            'afterMonths' => self::getAfterMonths(),
            'noticeDays' => $noticeDays,
            'maxPerRun' => self::getMaxPerRun(),
            'enabled' => self::isEnabled(),
            'excluded' => [],
        ];

        $customers = $this->getEligibleCustomers();
        $plan['excluded'] = $this->excluded;
        if ($customers === []) {
            return $plan;
        }
        $customerIds = array_keys($customers);
        $lastOrders = $this->getLastOrderDates($customerIds);
        $notices = $this->getNotices($customerIds);

        foreach ($customers as $customerId => $customer) {
            $notice = $notices[$customerId] ?? null;
            $lastOrder = $lastOrders[$customerId] ?? null;
            $row = [
                'id' => $customerId,
                'name' => trim($customer['firstname'] . ' ' . $customer['lastname']),
                'email' => (string)$customer['email'],
                'active' => (bool)$customer['active'],
                'registered' => $customer['date_add'],
                'lastOrder' => $lastOrder,
                'notice' => $notice,
                'deleteFrom' => null,
                'blockers' => [],
            ];

            if ($notice !== null && $notice->isPending()) {
                // Bestellung nach der Ankündigung = Reaktion
                if ($lastOrder !== null && $lastOrder->greaterThan($notice->notified)) {
                    $row['reference'] = $lastOrder;
                    $plan['reactions'][] = $row;
                    continue;
                }
                $row['reference'] = $this->getReferenceDate($customer['date_add'], $lastOrder, null);
                if ($notice->mail_sent !== null) {
                    $row['deleteFrom'] = $notice->mail_sent->addDays($noticeDays);
                }
                $row['blockers'] = $this->getBlockersSafe($customerId);
                if ($row['deleteFrom'] !== null && $row['deleteFrom']->lessThanOrEquals($this->now)) {
                    if ($row['blockers'] === []) {
                        $plan['toDelete'][] = $row;
                    } else {
                        $plan['blocked'][] = $row;
                    }
                } else {
                    $plan['waiting'][] = $row;
                }
                continue;
            }

            $reference = $this->getReferenceDate($customer['date_add'], $lastOrder, $notice?->reacted);
            $row['reference'] = $reference;
            if ($reference->greaterThanOrEquals($cutoff)) {
                continue;
            }
            $row['blockers'] = $this->getBlockersSafe($customerId);
            if ($row['blockers'] === []) {
                $plan['toNotify'][] = $row;
            } else {
                $plan['blocked'][] = $row;
            }
        }

        $byReference = fn(array $a, array $b): int => $a['reference'] <=> $b['reference'] ?: $a['id'] <=> $b['id'];
        usort($plan['toNotify'], $byReference);
        usort($plan['blocked'], $byReference);
        usort($plan['toDelete'], fn(array $a, array $b): int => $a['deleteFrom'] <=> $b['deleteFrom'] ?: $a['id'] <=> $b['id']);
        usort($plan['waiting'], fn(array $a, array $b): int => ($a['deleteFrom'] ?? $this->now->addYears(100)) <=> ($b['deleteFrom'] ?? $this->now->addYears(100)) ?: $a['id'] <=> $b['id']);

        return $plan;
    }

    /**
     * Ein Lauf (Cronjob bzw. Konsolenbefehl). Bei $dryRun wird nichts geändert und nichts verschickt.
     * Bei ausgeschalteter Funktion passiert ohne $dryRun nichts.
     *
     * @return array{enabled: bool, dryRun: bool, notified: int, deleted: int, blocked: int, newlyBlocked: int, reacted: int,
     *   waiting: int, dueNotifications: int, dueDeletions: int, limited: bool, maxPerRun: int,
     *   excluded: array<string, int>, candidates: int, disabled: int, disabledByKey: array<string, int>}
     */
    public function run(bool $dryRun = false): array
    {
        $enabled = self::isEnabled();
        $result = [
            'enabled' => $enabled,
            'dryRun' => $dryRun,
            'notified' => 0,
            'deleted' => 0,
            'blocked' => 0,
            'newlyBlocked' => 0,
            'reacted' => 0,
            'waiting' => 0,
            'dueNotifications' => 0,
            'dueDeletions' => 0,
            'limited' => false,
            'maxPerRun' => self::getMaxPerRun(),
            'excluded' => [],
            'candidates' => 0,
            'disabled' => 0,
            'disabledByKey' => [],
        ];
        if (!$enabled && !$dryRun) {
            return $result;
        }

        $plan = $this->getPlan();
        $maxPerRun = $plan['maxPerRun'];
        $result['dueNotifications'] = count($plan['toNotify']);
        $result['dueDeletions'] = count($plan['toDelete']);
        $result['excluded'] = $plan['excluded'];
        $disabled = self::countDisabled($plan);
        $result['candidates'] = $disabled['candidates'];
        $result['disabled'] = $disabled['disabled'];
        $result['disabledByKey'] = $disabled['byKey'];
        $result['blocked'] = count($plan['blocked']);
        $result['reacted'] = count($plan['reactions']);
        $result['waiting'] = count($plan['waiting']);
        $result['limited'] = $result['dueNotifications'] > $maxPerRun || $result['dueDeletions'] > $maxPerRun;
        $result['newlyBlocked'] = count(array_filter($plan['blocked'], fn(array $row): bool => $row['notice']?->blocked_reported === null));

        if ($dryRun) {
            $result['notified'] = min($maxPerRun, $result['dueNotifications']);
            $result['deleted'] = min($maxPerRun, $result['dueDeletions']);
            return $result;
        }

        /** @var InactiveCustomerNoticesTable $noticesTable */
        $noticesTable = TableRegistry::getTableLocator()->get('InactiveCustomerNotices');
        $actionLogsTable = TableRegistry::getTableLocator()->get('ActionLogs');

        foreach ($plan['reactions'] as $row) {
            $noticesTable->updateAll(
                ['reacted' => $row['lastOrder'], 'reaction' => InactiveCustomerNotice::REACTION_ORDER, 'modified' => $this->now],
                ['id' => $row['notice']->id, 'reacted IS' => null],
            );
            $actionLogsTable->customSave('inactive_customer_reacted', 0, $row['id'], 'customers',
                __('Inactive_customers_action_log_reacted_by_order_{0}', [$row['id']]));
        }

        foreach (array_slice($plan['toDelete'], 0, $maxPerRun) as $row) {
            if ($this->deleteCustomer($row)) {
                $result['deleted']++;
            }
        }

        foreach (array_slice($plan['toNotify'], 0, $maxPerRun) as $row) {
            try {
                $this->notifyCustomer($row);
                $result['notified']++;
            } catch (\Throwable $e) {
                Log::error('Inactive customer notice for ' . $row['id'] . ' failed: ' . $e->getMessage());
            }
        }

        $newlyBlocked = $this->saveBlocked($plan['blocked']);
        // nicht mehr gesperrt: Markierung aufheben, damit eine spätere Sperre wieder gemeldet wird
        $blockedIds = array_map(fn(array $row): int => $row['id'], $plan['blocked']);
        $staleConditions = ['blocked_since IS NOT' => null];
        if ($blockedIds !== []) {
            $staleConditions['customer_id NOT IN'] = $blockedIds;
        }
        $noticesTable->updateAll(
            ['blocked_reason' => null, 'blocked_since' => null, 'blocked_reported' => null, 'modified' => $this->now],
            $staleConditions,
        );

        if ($newlyBlocked !== [] || $result['limited']) {
            $this->sendAdminReport($newlyBlocked, $result);
            if ($newlyBlocked !== []) {
                $noticesTable->updateAll(
                    ['blocked_reported' => $this->now, 'modified' => $this->now],
                    ['customer_id IN' => array_map(fn(array $row): int => $row['id'], $newlyBlocked)],
                );
            }
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $row
     */
    protected function deleteCustomer(array $row): bool
    {
        // unmittelbar vor dem Löschen noch einmal prüfen
        if ($this->deletionService->getProtectionReason($row['id'], (string)$row['email']) !== null) {
            return false;
        }
        $blockers = $this->getBlockersSafe($row['id']);
        if ($blockers !== []) {
            $row['blockers'] = $blockers;
            $this->saveBlocked([$row]);
            return false;
        }
        $customer = TableRegistry::getTableLocator()->get('Customers')->find()
            ->where(['Customers.id_customer' => $row['id']])
            ->first();
        if ($customer === null) {
            return false;
        }
        try {
            $this->deletionService->delete($customer);
        } catch (\RuntimeException $e) {
            Log::error('Inactive customer ' . $row['id'] . ' not deleted: ' . $e->getMessage());
            return false;
        }
        TableRegistry::getTableLocator()->get('InactiveCustomerNotices')->deleteAll(['customer_id' => $row['id']]);

        /** @var InactiveCustomerNotice $notice */
        $notice = $row['notice'];
        $dateFormat = (string)Configure::read('DateFormat.DateLong2');
        TableRegistry::getTableLocator()->get('ActionLogs')->customSave(
            'inactive_customer_deleted',
            0,
            $row['id'],
            'customers',
            __('Inactive_customers_action_log_deleted_{0}_{1}_{2}', [
                $row['id'],
                $row['lastOrder'] !== null ? $row['lastOrder']->i18nFormat($dateFormat) : __('Inactive_customers_no_order'),
                ($notice->mail_sent ?? $notice->notified)->i18nFormat($dateFormat),
            ]),
        );
        return true;
    }

    /**
     * @param array<string, mixed> $row
     */
    protected function notifyCustomer(array $row): void
    {
        /** @var InactiveCustomerNoticesTable $noticesTable */
        $noticesTable = TableRegistry::getTableLocator()->get('InactiveCustomerNotices');
        $notice = $row['notice'] ?? $noticesTable->newEntity(['customer_id' => $row['id']]);
        $notice = $noticesTable->patchEntity($notice, [
            'notified' => $this->now,
            'mail_sent' => null,
            'reacted' => null,
            'reaction' => null,
            'blocked_reason' => null,
            'blocked_since' => null,
            'blocked_reported' => null,
        ]);
        $noticesTable->saveOrFail($notice);

        $customer = TableRegistry::getTableLocator()->get('Customers')->find()
            ->where(['Customers.id_customer' => $row['id']])
            ->first();

        $deleteFrom = $this->now->addDays(self::getNoticeDays());
        $email = new AppMailer();
        $email->viewBuilder()->setTemplate('inactive_customer_deletion_notice');
        $email->setTo($row['email'])
            ->setSubject(__('Inactive_customers_notice_subject_{0}', [Configure::read('appDb.FCS_APP_NAME')]))
            ->setViewVars([
                'data' => $customer,
                'lastOrder' => $row['lastOrder'],
                'registered' => $row['registered'],
                'deleteFrom' => $deleteFrom,
                'afterMonths' => self::getAfterMonths(),
                // deaktivierte Konten können sich nicht anmelden: Mail bittet um Antwort statt Anmeldung
                'accountDisabled' => !(bool)($customer->active ?? $row['active']),
                'hasNewsletterSubscription' => $this->hasActiveNewsletterSubscription($row['id'], (string)$row['email']),
            ]);
        $email->afterRunParams = [
            'inactiveCustomerNoticeId' => $notice->id,
        ];
        $email->addToQueue();

        TableRegistry::getTableLocator()->get('ActionLogs')->customSave(
            'inactive_customer_notice_sent',
            0,
            $row['id'],
            'customers',
            __('Inactive_customers_action_log_notice_sent_{0}_{1}', [
                h($row['name']),
                $deleteFrom->i18nFormat((string)Configure::read('DateFormat.DateLong2')),
            ]),
        );
    }

    /**
     * Aktive Newsletter-Anmeldung über die Kunden-ID oder die E-Mail-Adresse (Groß-/Kleinschreibung egal).
     * Bewusst ohne Join zwischen Kunden- und Newsletter-Tabelle, die Spalten haben unterschiedliche Kollationen.
     */
    public function hasActiveNewsletterSubscription(int $customerId, string $email): bool
    {
        $subscribersTable = TableRegistry::getTableLocator()->get('NewsletterSubscribers');
        $query = $subscribersTable->find();
        $normalizedEmail = NewsletterSubscriber::normalizeEmail($email);
        $query->where(['NewsletterSubscribers.status' => NewsletterSubscriber::STATUS_ACTIVE])
            ->where(function (QueryExpression $exp) use ($customerId, $normalizedEmail): QueryExpression {
                return $exp->or(function (QueryExpression $or) use ($customerId, $normalizedEmail): QueryExpression {
                    $or->eq('NewsletterSubscribers.id_customer', $customerId);
                    if ($normalizedEmail !== '') {
                        $or->eq(
                            new FunctionExpression('LOWER', ['NewsletterSubscribers.email' => 'identifier'], [], 'string'),
                            $normalizedEmail,
                            'string',
                        );
                    }
                    return $or;
                });
            });
        return $query->count() > 0;
    }

    /**
     * Speichert gesperrte Konten (Grund, seit wann) und hebt die Markierung bei allen anderen auf.
     *
     * @param list<array<string, mixed>> $blockedRows
     * @return list<array<string, mixed>> Konten, die noch nicht gemeldet wurden
     */
    protected function saveBlocked(array $blockedRows): array
    {
        /** @var InactiveCustomerNoticesTable $noticesTable */
        $noticesTable = TableRegistry::getTableLocator()->get('InactiveCustomerNotices');
        $newlyBlocked = [];
        foreach ($blockedRows as $row) {
            $notice = $noticesTable->find()->where(['customer_id' => $row['id']])->first()
                ?? $noticesTable->newEntity(['customer_id' => $row['id']]);
            $notice->blocked_reason = implode("\n", array_map(fn($reason) => strip_tags((string)$reason), $row['blockers']));
            if ($notice->blocked_since === null) {
                $notice->blocked_since = $this->now;
            }
            $noticesTable->saveOrFail($notice);
            if ($notice->blocked_reported === null) {
                $newlyBlocked[] = $row;
            }
        }
        return $newlyBlocked;
    }

    /**
     * @param list<array<string, mixed>> $newlyBlocked
     * @param array<string, mixed> $result
     */
    protected function sendAdminReport(array $newlyBlocked, array $result): void
    {
        $recipient = (string)Configure::read('appDb.FCS_APP_EMAIL');
        if ($recipient === '') {
            return;
        }
        try {
            $email = new AppMailer(false);
            $email->viewBuilder()->setTemplate('inactive_customer_admin_report');
            $email->setTo($recipient)
                ->setSubject(__('Inactive_customers_admin_report_subject_{0}', [Configure::read('appDb.FCS_APP_NAME')]))
                ->setViewVars([
                    'newlyBlocked' => $newlyBlocked,
                    'result' => $result,
                ]);
            $email->addToQueue();
        } catch (\Throwable $e) {
            Log::error('Inactive customer admin report failed: ' . $e->getMessage());
        }
    }

    /**
     * @return list<string>
     */
    protected function getBlockersSafe(int $customerId): array
    {
        try {
            return array_map(fn($reason) => strip_tags((string)$reason), $this->deletionService->getBlockers($customerId));
        } catch (\Throwable $e) {
            return [$e->getMessage()];
        }
    }

    protected function getReferenceDate(DateTime $registered, ?DateTime $lastOrder, ?DateTime $reacted): DateTime
    {
        $reference = $registered;
        foreach ([$lastOrder, $reacted] as $date) {
            if ($date !== null && $date->greaterThan($reference)) {
                $reference = $date;
            }
        }
        return $reference;
    }

    /**
     * Konten, die angekündigt bzw. gelöscht werden können. Nie dabei (in dieser Reihenfolge gezählt):
     * - Hersteller-Logins (CustomerDeletionService::isManufacturerLogin, FCS-Logik über die E-Mail der Herstelleradresse)
     * - Ansprechpersonen von Herstellern (fcs_manufacturer.id_customer)
     * - andere Gruppen als Selbstbedienung (2) und Mitglied/Kunde (3), also auch Admins und Superadmins
     * - sonstige: API-Benutzer und Konten ohne Kundenadresse (so blendet FCS Hersteller aus, dropManufacturersInNextFind)
     * Das Hosting-Konto wird gar nicht gelesen.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function getEligibleCustomers(): array
    {
        $customersTable = TableRegistry::getTableLocator()->get('Customers');
        $this->excluded = [
            self::EXCLUDED_MANUFACTURER_LOGIN => 0,
            self::EXCLUDED_CONTACT_PERSON => 0,
            self::EXCLUDED_OTHER_GROUP => 0,
            self::EXCLUDED_OTHER => 0,
        ];

        $contactPersons = TableRegistry::getTableLocator()->get('Manufacturers')->find()
            ->select(['id_customer'])
            ->where(['Manufacturers.id_customer >' => 0])
            ->disableHydration()
            ->all()
            ->extract('id_customer')
            ->map(fn($id): int => (int)$id)
            ->toList();
        $contactPersons = array_fill_keys($contactPersons, true);

        $rows = $customersTable->find()
            ->select([
                'Customers.id_customer', 'Customers.firstname', 'Customers.lastname', 'Customers.email',
                'Customers.active', 'Customers.date_add', 'Customers.id_default_group', 'Customers.is_api_user',
                'address_id' => 'AddressCustomers.id_address',
            ])
            ->leftJoinWith('AddressCustomers')
            ->where($customersTable->getConditionToExcludeHostingUser())
            ->disableHydration()
            ->all();

        $customers = [];
        $seen = [];
        foreach ($rows as $row) {
            $customerId = (int)$row['id_customer'];
            if (isset($seen[$customerId])) {
                continue;
            }
            $seen[$customerId] = true;
            $inEligibleGroup = in_array((int)$row['id_default_group'], self::ELIGIBLE_GROUPS, true);
            $email = (string)$row['email'];
            // genaue FCS-Abfrage nur für Konten der Kundengruppen, die anderen sind ohnehin ausgenommen
            $isManufacturerLogin = $inEligibleGroup
                ? $this->deletionService->isManufacturerLogin($email)
                : isset($this->deletionService->getNormalizedManufacturerEmails()[CustomerDeletionService::normalizeEmail($email)]);
            if ($isManufacturerLogin) {
                $this->excluded[self::EXCLUDED_MANUFACTURER_LOGIN]++;
                continue;
            }
            if (isset($contactPersons[$customerId])) {
                $this->excluded[self::EXCLUDED_CONTACT_PERSON]++;
                continue;
            }
            if (!$inEligibleGroup) {
                $this->excluded[self::EXCLUDED_OTHER_GROUP]++;
                continue;
            }
            if ((int)$row['is_api_user'] !== 0 || $row['address_id'] === null) {
                $this->excluded[self::EXCLUDED_OTHER]++;
                continue;
            }
            $row['date_add'] = $row['date_add'] instanceof DateTime ? $row['date_add'] : new DateTime((string)$row['date_add']);
            $customers[$customerId] = $row;
        }
        return $customers;
    }

    /**
     * @param list<int> $customerIds
     * @return array<int, DateTime>
     */
    protected function getLastOrderDates(array $customerIds): array
    {
        $orderDetailsTable = TableRegistry::getTableLocator()->get('OrderDetails');
        $result = [];
        foreach (array_chunk($customerIds, 500) as $chunk) {
            $query = $orderDetailsTable->find();
            $rows = $query
                ->select(['id_customer' => 'OrderDetails.id_customer', 'last_order' => $query->func()->max('OrderDetails.created')])
                ->where(['OrderDetails.id_customer IN' => $chunk])
                ->groupBy(['OrderDetails.id_customer'])
                ->disableHydration();
            $query->getSelectTypeMap()->addDefaults(['last_order' => 'datetime']);
            foreach ($rows->all() as $row) {
                if ($row['last_order'] instanceof DateTime) {
                    $result[(int)$row['id_customer']] = $row['last_order'];
                }
            }
        }
        return $result;
    }

    /**
     * @param list<int> $customerIds
     * @return array<int, InactiveCustomerNotice>
     */
    protected function getNotices(array $customerIds): array
    {
        $noticesTable = TableRegistry::getTableLocator()->get('InactiveCustomerNotices');
        $result = [];
        foreach (array_chunk($customerIds, 500) as $chunk) {
            foreach ($noticesTable->find()->where(['customer_id IN' => $chunk])->all() as $notice) {
                /** @var InactiveCustomerNotice $notice */
                $result[$notice->customer_id] = $notice;
            }
        }
        return $result;
    }

}
