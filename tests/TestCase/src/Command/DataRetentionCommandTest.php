<?php
declare(strict_types=1);

use App\Model\Entity\InactiveCustomerNotice;
use App\Model\Entity\NewsletterCampaign;
use App\Model\Entity\NewsletterCampaignRecipient;
use App\Model\Entity\NewsletterSubscriber;
use App\Services\DataRetention\DataRetentionSettings;
use App\Services\DataRetention\DbBackupRetentionService;
use App\Services\DataRetention\InactiveCustomerService;
use App\Services\DataRetention\LogFileRetentionService;
use App\Services\Newsletter\NewsletterCampaignService;
use App\Test\TestCase\AppCakeTestCase;
use App\Test\TestCase\Traits\AppIntegrationTestTrait;
use App\Test\TestCase\Traits\LoginTrait;
use Cake\Core\Configure;
use Cake\I18n\DateTime;
use Cake\TestSuite\EmailTrait;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Löschfristen laut Datenschutzerklärung (Cronjob DataRetention, bin/cake data_retention).
 *
 * Fixture: 87 Mitglied (registriert 2014, keine Bestellung, Guthaben 100000 durch Zahlung 2), 88 Admin,
 * 89–91 Hersteller-Logins (Gruppe Mitglied, E-Mail eines Herstellers), 92 Superadmin (Bestellungen 2018),
 * 93 Selbstbedienungs-Kunde (deaktiviert, registriert 2016, keine Bestellung).
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class DataRetentionCommandTest extends AppCakeTestCase
{

    use AppIntegrationTestTrait;
    use EmailTrait;
    use LoginTrait;

    private const MEMBER = 87;
    private const ADMIN = 88;
    private const SUPERADMIN = 92;
    private const SELF_SERVICE = 93;
    private const MANUFACTURER_LOGINS = [89, 90, 91];

    public function setUp(): void
    {
        parent::setUp();
        $connection = $this->getTableLocator()->get('Customers')->getConnection();
        $connection->execute('DELETE FROM fcs_newsletter_suppressions');
        // Hauptschalter der Löschfristen (Standard aus); die Tests unten prüfen das Verhalten mit eingeschalteten Fristen,
        // testRetentionSwitchedOff* das Verhalten mit ausgeschaltetem Hauptschalter
        $this->changeConfiguration('FCS_DATA_RETENTION_ENABLED', 1);
    }

    private function enable(): void
    {
        $this->changeConfiguration('FCS_INACTIVE_CUSTOMER_DELETION_ENABLED', 1);
    }

    private function getNotice(int $customerId): ?InactiveCustomerNotice
    {
        return $this->getTableLocator()->get('InactiveCustomerNotices')->find()->where(['customer_id' => $customerId])->first();
    }

    private function customerExists(int $customerId): bool
    {
        return $this->getTableLocator()->get('Customers')->exists(['id_customer' => $customerId]);
    }

    private function setNoticeDates(int $customerId, DateTime $notified, ?DateTime $mailSent): void
    {
        $this->getTableLocator()->get('InactiveCustomerNotices')->updateAll(
            ['notified' => $notified, 'mail_sent' => $mailSent],
            ['customer_id' => $customerId],
        );
    }

    private function addOrderDetail(int $customerId, DateTime $created, int $orderState = 12): void
    {
        // Kopie einer vorhandenen Bestellposition, ohne Preis (das Guthaben bleibt 0)
        $table = $this->getTableLocator()->get('OrderDetails');
        $row = $table->find()->where(['id_order_detail' => 1])->disableHydration()->firstOrFail();
        unset($row['id_order_detail']);
        $row['id_customer'] = $customerId;
        $row['created'] = $created->format('Y-m-d H:i:s');
        $row['modified'] = $created->format('Y-m-d H:i:s');
        $row['order_state'] = $orderState;
        foreach (['total_price_tax_incl', 'total_price_tax_excl', 'tax_unit_amount', 'tax_total_amount', 'deposit'] as $priceField) {
            if (array_key_exists($priceField, $row)) {
                $row[$priceField] = 0;
            }
        }
        foreach ($row as $key => $value) {
            if ($value instanceof \DateTimeInterface) {
                $row[$key] = $value->format('Y-m-d H:i:s');
            }
        }
        $table->getConnection()->insertQuery($table->getTable(), $row)->execute();
    }

    private function countActionLogs(string $type): int
    {
        return $this->getTableLocator()->get('ActionLogs')->find()->where(['type' => $type])->count();
    }

    /**
     * @return list<string>
     */
    private function getMailRecipients(): array
    {
        $recipients = [];
        foreach (\Cake\TestSuite\TestEmailTransport::getMessages() as $message) {
            $recipients = array_merge($recipients, array_keys($message->getTo()));
        }
        sort($recipients);
        return $recipients;
    }

    public function testDisabledDoesNothing(): void
    {
        $this->resetCustomerCreditBalance();
        $this->exec('data_retention');
        $this->assertExitSuccess();
        $this->assertOutputContains('ausgeschaltet');
        $this->runAndAssertQueue();
        $this->assertMailCount(0);
        $this->assertSame(0, $this->getTableLocator()->get('InactiveCustomerNotices')->find()->count());
        $this->assertTrue($this->customerExists(self::MEMBER));
        $this->assertSame(1, $this->countActionLogs('cronjob_data_retention'));
    }

    public function testDisabledDoesNotDeleteEvenWithDueNotice(): void
    {
        $this->enable();
        $this->resetCustomerCreditBalance();
        $this->exec('data_retention');
        $this->runAndAssertQueue();
        $this->setNoticeDates(self::MEMBER, DateTime::now()->subDays(60), DateTime::now()->subDays(60));
        $this->changeConfiguration('FCS_INACTIVE_CUSTOMER_DELETION_ENABLED', 0);
        $this->exec('data_retention');
        $this->assertTrue($this->customerExists(self::MEMBER));
    }

    public function testDryRunChangesNothing(): void
    {
        $this->enable();
        $this->resetCustomerCreditBalance();
        $this->exec('data_retention --dry-run');
        $this->assertExitSuccess();
        $this->assertOutputContains('Trockenlauf');
        $this->assertOutputContains('Inaktive Kund:innen: 2 Ankündigungen, 0 Löschungen, 0 gesperrt');
        $this->runAndAssertQueue();
        $this->assertMailCount(0);
        $this->assertSame(0, $this->getTableLocator()->get('InactiveCustomerNotices')->find()->count());
        $this->assertSame(0, $this->countActionLogs('cronjob_data_retention'));

        // auch eine fällige Löschung bleibt im Trockenlauf aus
        $this->exec('data_retention');
        $this->runAndAssertQueue();
        $this->setNoticeDates(self::MEMBER, DateTime::now()->subDays(60), DateTime::now()->subDays(60));
        $this->exec('data_retention --dry-run');
        $this->assertOutputContains('1 Löschungen');
        $this->assertTrue($this->customerExists(self::MEMBER));
    }

    public function testDryRunWorksWhileDisabled(): void
    {
        $this->resetCustomerCreditBalance();
        $this->exec('data_retention --dry-run');
        $this->assertOutputContains('Inaktive Kund:innen: 2 Ankündigungen');
        $this->assertOutputContains('ausgeschaltet');
        $this->assertSame(0, $this->getTableLocator()->get('InactiveCustomerNotices')->find()->count());
    }

    public function testNoticeOnlyForCustomersAndOnlyOnce(): void
    {
        $this->enable();
        $this->resetCustomerCreditBalance();
        $this->exec('data_retention');
        $this->assertExitSuccess();
        $this->runAndAssertQueue();

        $this->assertMailCount(2);
        $this->assertSame([
            'fcs-demo-mitglied@mailinator.com',
            'fcs-demo-sb-kunde@mailinator.com',
        ], $this->getMailRecipients());
        $this->assertMailSubjectContainsAt(0, 'wird gelöscht');
        $this->assertMailContainsHtmlAt(0, 'seitdem nichts bestellt');
        $this->assertMailContainsHtmlAt(0, Configure::read('App.fullBaseUrl') . '/anmelden');

        $notice = $this->getNotice(self::MEMBER);
        $this->assertNotNull($notice);
        $this->assertNotNull($notice->notified);
        $this->assertNotNull($notice->mail_sent);
        $this->assertNotNull($this->getNotice(self::SELF_SERVICE));
        foreach (array_merge([self::ADMIN, self::SUPERADMIN], self::MANUFACTURER_LOGINS) as $customerId) {
            $this->assertNull($this->getNotice($customerId), 'customer ' . $customerId);
        }
        $this->assertSame(2, $this->countActionLogs('inactive_customer_notice_sent'));

        // zweiter Lauf: keine zweite Ankündigung, noch keine Löschung
        $this->exec('data_retention');
        $this->runAndAssertQueue();
        $this->assertMailCount(2);
        $this->assertSame(2, $this->countActionLogs('inactive_customer_notice_sent'));
        $this->assertTrue($this->customerExists(self::MEMBER));
    }

    private function getMailHtmlTo(string $email): string
    {
        foreach (\Cake\TestSuite\TestEmailTransport::getMessages() as $message) {
            if (array_key_exists($email, $message->getTo())) {
                return $message->getBodyHtml();
            }
        }
        $this->fail('no mail to ' . $email);
    }

    public function testNoticeMentionsNewsletterOnlyWithActiveSubscription(): void
    {
        $hint = 'Deine Newsletter-Anmeldung ist davon nicht betroffen.';
        $table = $this->getTableLocator()->get('NewsletterSubscribers');
        // Anmeldung nur über die E-Mail-Adresse, absichtlich in anderer Schreibweise und ohne Kunden-ID
        $table->getConnection()->insertQuery('fcs_newsletter_subscribers', [
            'email' => 'FCS-Demo-Mitglied@Mailinator.com',
            'status' => NewsletterSubscriber::STATUS_ACTIVE,
            'token' => NewsletterSubscriber::generateToken(),
            'source' => NewsletterSubscriber::SOURCE_IMPORT,
            'created' => '2026-01-01 00:00:00',
            'modified' => '2026-01-01 00:00:00',
        ])->execute();
        // abgemeldet zählt nicht
        $table->saveOrFail($table->newEntity([
            'email' => 'anders@example.test',
            'id_customer' => self::SELF_SERVICE,
            'status' => NewsletterSubscriber::STATUS_UNSUBSCRIBED,
            'token' => NewsletterSubscriber::generateToken(),
            'source' => NewsletterSubscriber::SOURCE_IMPORT,
        ]));

        $service = new InactiveCustomerService();
        $this->assertTrue($service->hasActiveNewsletterSubscription(self::MEMBER, 'fcs-demo-mitglied@mailinator.com'));
        $this->assertFalse($service->hasActiveNewsletterSubscription(self::SELF_SERVICE, 'fcs-demo-sb-kunde@mailinator.com'));

        $this->enable();
        $this->resetCustomerCreditBalance();
        $this->exec('data_retention');
        $this->assertExitSuccess();
        $this->runAndAssertQueue();
        $this->assertMailCount(2);
        $this->assertStringContainsString($hint, $this->getMailHtmlTo('fcs-demo-mitglied@mailinator.com'));
        $this->assertStringNotContainsString($hint, $this->getMailHtmlTo('fcs-demo-sb-kunde@mailinator.com'));

        // Anmeldung über die Kunden-ID (andere Adresse) zählt ebenfalls
        $table->updateAll(['status' => NewsletterSubscriber::STATUS_ACTIVE], ['email' => 'anders@example.test']);
        $this->assertTrue($service->hasActiveNewsletterSubscription(self::SELF_SERVICE, 'fcs-demo-sb-kunde@mailinator.com'));
    }

    public function testInactivityBoundary(): void
    {
        $this->enable();
        $this->resetCustomerCreditBalance();
        $customersTable = $this->getTableLocator()->get('Customers');
        // Selbstbedienungs-Kunde aus dem Spiel nehmen
        $customersTable->updateAll(['date_add' => DateTime::now()], ['id_customer' => self::SELF_SERVICE]);

        $customersTable->updateAll(['date_add' => DateTime::now()->subMonths(36)->addDays(1)], ['id_customer' => self::MEMBER]);
        $plan = (new InactiveCustomerService())->getPlan();
        $this->assertCount(0, $plan['toNotify']);

        $customersTable->updateAll(['date_add' => DateTime::now()->subMonths(36)->subDays(1)], ['id_customer' => self::MEMBER]);
        $plan = (new InactiveCustomerService())->getPlan();
        $this->assertCount(1, $plan['toNotify']);
        $this->assertSame(self::MEMBER, $plan['toNotify'][0]['id']);

        // eine Bestellung innerhalb der Frist zählt (auch bei alter Registrierung)
        $this->addOrderDetail(self::MEMBER, DateTime::now()->subMonths(35));
        $plan = (new InactiveCustomerService())->getPlan();
        $this->assertCount(0, $plan['toNotify']);

        // Frist einstellbar
        $this->changeConfiguration('FCS_INACTIVE_CUSTOMER_AFTER_MONTHS', 24);
        $plan = (new InactiveCustomerService())->getPlan();
        $this->assertCount(1, $plan['toNotify']);
    }

    public function testDeletionAfterNoticePeriod(): void
    {
        $this->enable();
        $this->resetCustomerCreditBalance();
        $this->exec('data_retention');
        $this->runAndAssertQueue();

        // 27 Tage nach dem Versand: noch nicht
        $this->setNoticeDates(self::MEMBER, DateTime::now()->subDays(27), DateTime::now()->subDays(27));
        $this->exec('data_retention');
        $this->assertTrue($this->customerExists(self::MEMBER));

        // 28 Tage (plus eine Minute): gelöscht
        $this->setNoticeDates(self::MEMBER, DateTime::now()->subDays(28)->subMinutes(1), DateTime::now()->subDays(28)->subMinutes(1));
        $this->exec('data_retention');
        $this->assertExitSuccess();
        $this->assertFalse($this->customerExists(self::MEMBER));
        $this->assertFalse($this->getTableLocator()->get('AddressCustomers')->exists(['id_customer' => self::MEMBER]));
        $this->assertNull($this->getNotice(self::MEMBER));
        $this->assertSame(1, $this->countActionLogs('inactive_customer_deleted'));
        $actionLog = $this->getTableLocator()->get('ActionLogs')->find()->where(['type' => 'inactive_customer_deleted'])->first();
        $this->assertSame(self::MEMBER, $actionLog->object_id);
        $this->assertStringNotContainsString('Demo', $actionLog->text);

        // Admin, Superadmin und Hersteller bleiben
        foreach (array_merge([self::ADMIN, self::SUPERADMIN], self::MANUFACTURER_LOGINS) as $customerId) {
            $this->assertTrue($this->customerExists($customerId), 'customer ' . $customerId);
        }
    }

    public function testNoDeletionWithoutSentMail(): void
    {
        $this->enable();
        $this->resetCustomerCreditBalance();
        $this->exec('data_retention');
        // Queue läuft nicht: Mail nicht verschickt
        $this->setNoticeDates(self::MEMBER, DateTime::now()->subDays(60), null);
        $this->exec('data_retention');
        $this->assertTrue($this->customerExists(self::MEMBER));
        $plan = (new InactiveCustomerService())->getPlan();
        $this->assertSame([self::MEMBER, self::SELF_SERVICE], array_column($plan['waiting'], 'id'));
    }

    public function testLoginAfterNoticeResets(): void
    {
        $this->enable();
        $this->resetCustomerCreditBalance();
        $this->exec('data_retention');
        $this->runAndAssertQueue();
        $this->setNoticeDates(self::MEMBER, DateTime::now()->subDays(60), DateTime::now()->subDays(60));

        $this->loginAsCustomer();
        $this->get($this->Slug->getHome());
        $this->assertResponseOk();

        $notice = $this->getNotice(self::MEMBER);
        $this->assertNotNull($notice->reacted);
        $this->assertSame(InactiveCustomerNotice::REACTION_LOGIN, $notice->reaction);
        $this->assertSame(1, $this->countActionLogs('inactive_customer_reacted'));

        $this->exec('data_retention');
        $this->runAndAssertQueue();
        $this->assertTrue($this->customerExists(self::MEMBER));
        // keine neue Ankündigung: die Frist beginnt ab der Anmeldung neu
        $this->assertMailCount(2);
    }

    public function testLoginWithoutNoticeChangesNothing(): void
    {
        $this->enable();
        $this->loginAsCustomer();
        $this->get($this->Slug->getHome());
        $this->assertSame(0, $this->getTableLocator()->get('InactiveCustomerNotices')->find()->count());
        $this->assertSame(0, $this->countActionLogs('inactive_customer_reacted'));
    }

    public function testOrderAfterNoticeResets(): void
    {
        $this->enable();
        $this->resetCustomerCreditBalance();
        $this->exec('data_retention');
        $this->runAndAssertQueue();
        $this->setNoticeDates(self::MEMBER, DateTime::now()->subDays(60), DateTime::now()->subDays(60));
        // bestellt und verrechnet (sonst würde die offene Bestellung die Löschung sperren)
        $this->addOrderDetail(self::MEMBER, DateTime::now()->subDays(10));

        $this->exec('data_retention');
        $this->assertTrue($this->customerExists(self::MEMBER));
        $notice = $this->getNotice(self::MEMBER);
        $this->assertSame(InactiveCustomerNotice::REACTION_ORDER, $notice->reaction);

        $this->exec('data_retention');
        $this->assertTrue($this->customerExists(self::MEMBER));
    }

    public function testBlockedCustomerIsNotNotifiedButReportedOnce(): void
    {
        $this->enable();
        // Mitglied 87 hat Guthaben (Zahlung 2): Löschen gesperrt
        $this->exec('data_retention');
        $this->assertOutputContains('1 Ankündigungen, 0 Löschungen, 1 gesperrt');
        $this->runAndAssertQueue();

        $this->assertNull($this->getNotice(self::MEMBER)?->notified);
        $this->assertNotNull($this->getNotice(self::MEMBER)->blocked_reported);
        $this->assertStringContainsString('Guthaben', (string)$this->getNotice(self::MEMBER)->blocked_reason);
        $this->assertMailCount(2);
        $this->assertMailSentToAt(0, 'fcs-demo-sb-kunde@mailinator.com');
        $this->assertMailSentToAt(1, Configure::read('appDb.FCS_APP_EMAIL'));
        $this->assertMailContainsHtmlAt(1, 'Guthaben');
        $this->assertMailContainsHtmlAt(1, '/admin/inactive-customers');

        // nur einmal melden
        $this->exec('data_retention');
        $this->runAndAssertQueue();
        $this->assertMailCount(2);

        // Grund behoben: jetzt Ankündigung
        $this->resetCustomerCreditBalance();
        $this->exec('data_retention');
        $this->runAndAssertQueue();
        $this->assertMailCount(3);
        $this->assertMailSentToAt(2, 'fcs-demo-mitglied@mailinator.com');
        $this->assertNull($this->getNotice(self::MEMBER)->blocked_reason);
    }

    public function testBlockAtDeletionTimePreventsDeletion(): void
    {
        $this->enable();
        $this->resetCustomerCreditBalance();
        $this->exec('data_retention');
        $this->runAndAssertQueue();
        $this->setNoticeDates(self::MEMBER, DateTime::now()->subDays(60), DateTime::now()->subDays(60));
        // offene (nicht verrechnete) Bestellung von vor der Ankündigung
        $this->addOrderDetail(self::MEMBER, DateTime::now()->subYears(4), 3);

        $this->exec('data_retention');
        $this->assertOutputContains('0 Löschungen, 1 gesperrt');
        $this->runAndAssertQueue();
        $this->assertTrue($this->customerExists(self::MEMBER));
        $this->assertNotNull($this->getNotice(self::MEMBER)->blocked_reported);
        $this->assertMailCount(3);
        $this->assertMailSentToAt(2, Configure::read('appDb.FCS_APP_EMAIL'));
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<int>
     */
    private function ids(array $rows): array
    {
        return array_map(fn(array $row): int => $row['id'], $rows);
    }

    /**
     * @param array<string, mixed> $plan
     * @return list<int>
     */
    private function allPlannedIds(array $plan): array
    {
        return array_merge(
            $this->ids($plan['toNotify']),
            $this->ids($plan['waiting']),
            $this->ids($plan['toDelete']),
            $this->ids($plan['blocked']),
            $this->ids($plan['reactions']),
        );
    }

    private function addManufacturerAddress(string $email): void
    {
        $table = $this->getTableLocator()->get('AddressManufacturers');
        /** @var array<string, mixed> $row */
        $row = $table->find()->where(['id_manufacturer >' => 0])->disableHydration()->firstOrFail();
        unset($row['id_address']);
        $row['id_manufacturer'] = 999;
        $row['email'] = $email;
        foreach ($row as $key => $value) {
            if ($value instanceof \DateTimeInterface) {
                $row[$key] = $value->format('Y-m-d H:i:s');
            }
        }
        $table->getConnection()->insertQuery($table->getTable(), $row)->execute();
    }

    public function testManufacturerLoginIsExcluded(): void
    {
        $this->resetCustomerCreditBalance();
        $before = (new InactiveCustomerService())->getPlan();
        $this->assertContains(self::MEMBER, $this->ids($before['toNotify']));
        foreach (self::MANUFACTURER_LOGINS as $customerId) {
            $this->assertNotContains($customerId, $this->allPlannedIds($before));
        }

        // zusätzliche Herstelleradresse mit der E-Mail des Mitglieds, andere Schreibweise und Leerzeichen
        $this->addManufacturerAddress(' FCS-Demo-Mitglied@Mailinator.COM ');
        $after = (new InactiveCustomerService())->getPlan();
        $this->assertNotContains(self::MEMBER, $this->allPlannedIds($after));
        $this->assertContains(self::SELF_SERVICE, $this->ids($after['toNotify']));
        $this->assertSame(
            $before['excluded']['manufacturerLogin'] + 1,
            $after['excluded']['manufacturerLogin'],
        );
        $this->exec('data_retention --dry-run');
        $this->assertOutputContains('Inaktive Kund:innen ausgenommen: ' . $after['excluded']['manufacturerLogin'] . ' Hersteller-Login');
    }

    public function testManufacturerContactPersonIsExcluded(): void
    {
        $this->enable();
        $this->resetCustomerCreditBalance();
        $before = (new InactiveCustomerService())->getPlan();
        $this->getTableLocator()->get('Manufacturers')->updateAll(['id_customer' => self::MEMBER], ['id_manufacturer' => 4]);
        $plan = (new InactiveCustomerService())->getPlan();
        $this->assertNotContains(self::MEMBER, $this->allPlannedIds($plan));
        $this->assertSame([], $plan['blocked']);
        $this->assertContains(self::SELF_SERVICE, $this->ids($plan['toNotify']));
        $this->assertSame($before['excluded']['contactPerson'] + 1, $plan['excluded']['contactPerson']);

        $this->exec('data_retention');
        $this->runAndAssertQueue();
        $this->assertNull($this->getNotice(self::MEMBER));
        $this->assertNotNull($this->getNotice(self::SELF_SERVICE));
    }

    public function testOtherGroupIsExcluded(): void
    {
        $this->resetCustomerCreditBalance();
        $before = (new InactiveCustomerService())->getPlan();
        foreach ([self::ADMIN, self::SUPERADMIN] as $customerId) {
            $this->assertNotContains($customerId, $this->allPlannedIds($before));
        }
        $this->getTableLocator()->get('Customers')->updateAll(['id_default_group' => 1], ['id_customer' => self::MEMBER]);
        $plan = (new InactiveCustomerService())->getPlan();
        $this->assertNotContains(self::MEMBER, $this->allPlannedIds($plan));
        $this->assertContains(self::SELF_SERVICE, $this->ids($plan['toNotify']));
        $this->assertSame($before['excluded']['otherGroup'] + 1, $plan['excluded']['otherGroup']);

        $this->loginAsSuperadmin();
        $this->get($this->Slug->getInactiveCustomers());
        $this->assertResponseOk();
        $this->assertResponseContains('id="ic-excluded"');
        $this->assertResponseContains('<b>' . $plan['excluded']['otherGroup'] . '</b> andere Gruppe');
    }

    public function testDeletionServiceRefusesManufacturerLoginAndContactPerson(): void
    {
        $this->resetCustomerCreditBalance();
        $service = new \App\Services\CustomerDeletionService();
        $customersTable = $this->getTableLocator()->get('Customers');

        // Hersteller-Login aus den Fixtures
        $manufacturerLogin = $customersTable->get(self::MANUFACTURER_LOGINS[0]);
        $this->assertTrue($service->isManufacturerLogin(' ' . mb_strtoupper($manufacturerLogin->email) . ' '));
        try {
            $service->delete($manufacturerLogin);
            $this->fail('manufacturer login must not be deleted');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('manufacturer_login', $e->getMessage());
        }
        $this->assertTrue($this->customerExists(self::MANUFACTURER_LOGINS[0]));

        // Ansprechperson
        $originalContact = $this->getTableLocator()->get('Manufacturers')->get(4)->id_customer;
        $this->getTableLocator()->get('Manufacturers')->updateAll(['id_customer' => self::MEMBER], ['id_manufacturer' => 4]);
        try {
            $service->delete($customersTable->get(self::MEMBER));
            $this->fail('contact person must not be deleted');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('contact_person', $e->getMessage());
        }
        $this->assertTrue($this->customerExists(self::MEMBER));

        // auch während eines Laufs: Ankündigung fällig, dann Ansprechperson -> nicht gelöscht
        $this->getTableLocator()->get('Manufacturers')->updateAll(['id_customer' => $originalContact], ['id_manufacturer' => 4]);
        $this->enable();
        $this->exec('data_retention');
        $this->runAndAssertQueue();
        $this->setNoticeDates(self::MEMBER, DateTime::now()->subDays(40), DateTime::now()->subDays(40));
        $this->setNoticeDates(self::SELF_SERVICE, DateTime::now()->subDays(40), DateTime::now()->subDays(40));
        $this->addManufacturerAddress('FCS-DEMO-MITGLIED@mailinator.com');
        $this->exec('data_retention');
        $this->assertTrue($this->customerExists(self::MEMBER));

        // normaler Kunde ohne Verknüpfung wird weiterhin gelöscht
        $this->assertFalse($this->customerExists(self::SELF_SERVICE));
        $this->assertSame(1, $this->countActionLogs('inactive_customer_deleted'));
    }

    public function testLimitPerRun(): void
    {
        $this->enable();
        $this->resetCustomerCreditBalance();
        $this->changeConfiguration('FCS_INACTIVE_CUSTOMER_MAX_PER_RUN', 1);
        $this->exec('data_retention');
        $this->assertOutputContains('Begrenzt auf 1 je Lauf (fällig: 2 Ankündigungen, 0 Löschungen)');
        $this->runAndAssertQueue();
        // eine Ankündigung plus Meldung an die Shop-Adresse
        $this->assertMailCount(2);
        $this->assertMailSentToAt(1, Configure::read('appDb.FCS_APP_EMAIL'));
        $this->assertMailContainsHtmlAt(1, 'mehr fällig als erlaubt');
        $this->assertSame(1, $this->getTableLocator()->get('InactiveCustomerNotices')->find()->where(['notified IS NOT' => null])->count());

        $this->exec('data_retention');
        $this->runAndAssertQueue();
        $this->assertSame(2, $this->getTableLocator()->get('InactiveCustomerNotices')->find()->where(['notified IS NOT' => null])->count());

        // Löschungen ebenso begrenzt
        $this->setNoticeDates(self::MEMBER, DateTime::now()->subDays(60), DateTime::now()->subDays(60));
        $this->setNoticeDates(self::SELF_SERVICE, DateTime::now()->subDays(60), DateTime::now()->subDays(60));
        $this->exec('data_retention');
        $this->assertOutputContains('1 Löschungen');
        $this->assertSame(1, (int)$this->customerExists(self::MEMBER) + (int)$this->customerExists(self::SELF_SERVICE));
    }

    public function testRetentionSwitchIsOffByDefault(): void
    {
        $fixture = new \App\Test\Fixture\ConfigurationsFixture();
        $row = array_values(array_filter($fixture->records, fn(array $r): bool => $r['name'] === 'FCS_DATA_RETENTION_ENABLED'));
        $this->assertSame('0', $row[0]['value']);
        $this->assertStringContainsString("'FCS_DATA_RETENTION_ENABLED', '0', 'boolean'", (string)file_get_contents(
            ROOT . DS . 'config' . DS . 'Migrations' . DS . '20261220100400_AddConfigurationDataRetentionEnabled.php',
        ));
        $this->changeConfiguration('FCS_DATA_RETENTION_ENABLED', 0);
        $this->assertFalse(DataRetentionSettings::isEnabled());
        // die Kontolöschung braucht beide Schalter
        $this->enable();
        $this->assertFalse(InactiveCustomerService::isEnabled());
        $this->changeConfiguration('FCS_DATA_RETENTION_ENABLED', 1);
        $this->assertTrue(InactiveCustomerService::isEnabled());
    }

    public function testRetentionSwitchedOffDeletesNothing(): void
    {
        $this->changeConfiguration('FCS_DATA_RETENTION_ENABLED', 0);
        $this->enable();
        $this->resetCustomerCreditBalance();

        /** @var \App\Model\Table\ActionLogsTable $actionLogs */
        $actionLogs = $this->getTableLocator()->get('ActionLogs');
        $actionLogs->deleteAll([]);
        $actionLogs->getConnection()->insertQuery('fcs_action_logs', [
            'type' => 'test_retention', 'customer_id' => 0, 'object_id' => 77, 'object_type' => '', 'text' => 'alt',
            'date' => DateTime::now()->subMonths(30)->format('Y-m-d H:i:s'),
        ])->execute();

        $subscribers = $this->getTableLocator()->get('NewsletterSubscribers');
        $subscribers->saveOrFail($subscribers->newEntity([
            'email' => 'alt-pending@example.test',
            'status' => NewsletterSubscriber::STATUS_PENDING,
            'token' => NewsletterSubscriber::generateToken(),
            'source' => NewsletterSubscriber::SOURCE_IMPORT,
            'confirmation_sent_at' => DateTime::now()->subDays(60),
        ]));

        $this->exec('data_retention');
        $this->assertExitSuccess();
        $this->assertOutputContains('Löschfristen sind ausgeschaltet');
        $this->assertOutputContains('Aktionsprotokoll: 1 Einträge gelöscht');
        $this->assertOutputContains('Newsletter: 1 unbestätigte Anmeldungen');
        $this->assertOutputContains('Inaktive Kund:innen: 2 Ankündigungen');
        $this->runAndAssertQueue();

        // nichts gelöscht, nichts angekündigt, keine Mail
        $this->assertTrue($actionLogs->exists(['object_id' => 77, 'type' => 'test_retention']));
        $this->assertTrue($subscribers->exists(['email' => 'alt-pending@example.test']));
        $this->assertSame(0, $this->getTableLocator()->get('InactiveCustomerNotices')->find()->count());
        $this->assertMailCount(0);
        $this->assertTrue($this->customerExists(self::MEMBER));
        // der Lauf wird protokolliert
        $this->assertSame(1, $this->countActionLogs('cronjob_data_retention'));
        $log = $actionLogs->find()->where(['type' => 'cronjob_data_retention'])->firstOrFail();
        $this->assertStringContainsString('Löschfristen sind ausgeschaltet', $log->text);

        // auch eine fällige Kontolöschung bleibt aus
        $this->changeConfiguration('FCS_DATA_RETENTION_ENABLED', 1);
        $this->exec('data_retention');
        $this->runAndAssertQueue();
        $this->setNoticeDates(self::MEMBER, DateTime::now()->subDays(60), DateTime::now()->subDays(60));
        $this->changeConfiguration('FCS_DATA_RETENTION_ENABLED', 0);
        $this->exec('data_retention');
        $this->assertOutputContains('1 Löschungen');
        $this->assertTrue($this->customerExists(self::MEMBER));

        // eingeschaltet: wie bisher
        $this->changeConfiguration('FCS_DATA_RETENTION_ENABLED', 1);
        $this->exec('data_retention');
        $this->assertOutputNotContains('Löschfristen sind ausgeschaltet');
        $this->assertFalse($actionLogs->exists(['object_id' => 77, 'type' => 'test_retention']));
        $this->assertFalse($subscribers->exists(['email' => 'alt-pending@example.test']));
        $this->assertFalse($this->customerExists(self::MEMBER));
    }

    public function testRetentionSwitchedOffDryRunAndPreview(): void
    {
        $this->changeConfiguration('FCS_DATA_RETENTION_ENABLED', 0);
        $this->resetCustomerCreditBalance();
        $this->exec('data_retention --dry-run');
        $this->assertExitSuccess();
        $this->assertOutputContains('Trockenlauf');
        $this->assertOutputContains('Löschfristen sind ausgeschaltet');
        $this->assertOutputContains('Inaktive Kund:innen: 2 Ankündigungen');
        $this->assertSame(0, $this->countActionLogs('cronjob_data_retention'));

        $this->loginAsSuperadmin();
        $this->get($this->Slug->getInactiveCustomers());
        $this->assertResponseOk();
        $this->assertResponseContains('Löschfristen ausgeschaltet.');
        $this->assertResponseContains($this->Slug->getConfigurationEdit('FCS_DATA_RETENTION_ENABLED'));
        $this->assertResponseContains('Ankündigung fällig');

        $this->changeConfiguration('FCS_DATA_RETENTION_ENABLED', 1);
        $this->get($this->Slug->getInactiveCustomers());
        $this->assertResponseNotContains('Löschfristen ausgeschaltet.');
    }

    public function testCronjobIsRegistered(): void
    {
        $this->assertSame(\App\Command\DataRetentionCommand::class, \App\Command\CronCommandFactory::get('DataRetention'));
    }

    public function testPreviewPageForSuperadminOnly(): void
    {
        $this->resetCustomerCreditBalance();
        $this->loginAsSuperadmin();
        $this->get($this->Slug->getInactiveCustomers());
        $this->assertResponseOk();
        $this->assertResponseContains('Ankündigung fällig');
        $this->assertResponseContains('ausgeschaltet');
        $this->assertResponseContains('(ID ' . self::MEMBER . ')');
        $this->assertResponseNotContains('(ID ' . self::ADMIN . ')');
        $this->assertSame(0, $this->getTableLocator()->get('InactiveCustomerNotices')->find()->count());

        $this->loginAsAdmin();
        $this->get($this->Slug->getInactiveCustomers());
        $this->assertRedirectContains($this->Slug->getLogin());
    }

    public function testSettingsValidation(): void
    {
        $this->loginAsSuperadmin();
        $this->post($this->Slug->getConfigurationEdit('FCS_INACTIVE_CUSTOMER_AFTER_MONTHS'), [
            'Configurations' => ['value' => '6'],
            'referer' => '/',
        ]);
        $this->assertEquals('36', $this->getTableLocator()->get('Configurations')->get('FCS_INACTIVE_CUSTOMER_AFTER_MONTHS')->value);
        $this->post($this->Slug->getConfigurationEdit('FCS_INACTIVE_CUSTOMER_AFTER_MONTHS'), [
            'Configurations' => ['value' => '48'],
            'referer' => '/',
        ]);
        $this->assertEquals('48', $this->getTableLocator()->get('Configurations')->get('FCS_INACTIVE_CUSTOMER_AFTER_MONTHS')->value);
        $this->get($this->Slug->getConfigurationEdit('FCS_INACTIVE_CUSTOMER_DELETION_ENABLED'));
        $this->assertResponseContains('<option value="0" selected="selected">nein</option>');
        $this->post($this->Slug->getConfigurationEdit('FCS_INACTIVE_CUSTOMER_DELETION_ENABLED'), [
            'Configurations' => ['value' => '1'],
            'referer' => '/',
        ]);
        $this->assertTrue(InactiveCustomerService::isEnabled());
        $this->post($this->Slug->getConfigurationEdit('FCS_NEWSLETTER_PENDING_RETENTION_DAYS'), [
            'Configurations' => ['value' => '3'],
            'referer' => '/',
        ]);
        $this->assertEquals('30', $this->getTableLocator()->get('Configurations')->get('FCS_NEWSLETTER_PENDING_RETENTION_DAYS')->value);
    }

    public function testUnconfirmedNewsletterSignupsAfterRetention(): void
    {
        $table = $this->getTableLocator()->get('NewsletterSubscribers');
        $create = function (string $email, string $status, DateTime $sentAt) use ($table): void {
            $table->saveOrFail($table->newEntity([
                'email' => $email,
                'status' => $status,
                'token' => NewsletterSubscriber::generateToken(),
                'source' => NewsletterSubscriber::SOURCE_IMPORT,
                'confirmation_sent_at' => $sentAt,
            ]));
        };
        $create('alt@example.test', NewsletterSubscriber::STATUS_PENDING, DateTime::now()->subDays(31));
        $create('neu@example.test', NewsletterSubscriber::STATUS_PENDING, DateTime::now()->subDays(29));
        $create('abgemeldet@example.test', NewsletterSubscriber::STATUS_UNSUBSCRIBED, DateTime::now()->subDays(400));
        $create('gesperrt@example.test', NewsletterSubscriber::STATUS_BOUNCED, DateTime::now()->subDays(400));
        $this->getTableLocator()->get('NewsletterSuppressions')->suppress('gesperrt@example.test', 'bounce');

        $this->exec('data_retention --dry-run');
        $this->assertOutputContains('Newsletter: 1 unbestätigte Anmeldungen');
        $this->assertTrue($table->exists(['email' => 'alt@example.test']));

        $this->exec('data_retention');
        $this->assertFalse($table->exists(['email' => 'alt@example.test']));
        $this->assertTrue($table->exists(['email' => 'neu@example.test']));
        $this->assertTrue($table->exists(['email' => 'abgemeldet@example.test']));
        $this->assertTrue($table->exists(['email' => 'gesperrt@example.test']));
        $this->assertTrue($this->getTableLocator()->get('NewsletterSuppressions')->isSuppressed('gesperrt@example.test'));

        $this->changeConfiguration('FCS_NEWSLETTER_PENDING_RETENTION_DAYS', 7);
        $this->exec('data_retention');
        $this->assertFalse($table->exists(['email' => 'neu@example.test']));
    }

    public function testNewsletterDeliveryStatusAfterRetention(): void
    {
        $campaigns = $this->getTableLocator()->get('NewsletterCampaigns');
        $campaign = $campaigns->newEntity([
            'subject' => 'Alt',
            'status' => NewsletterCampaign::STATUS_SENT,
            'count_total' => 0,
            'count_sent' => 0,
            'count_failed' => 0,
        ]);
        $campaigns->saveOrFail($campaign);
        $recent = $campaigns->newEntity(['subject' => 'Neu', 'status' => NewsletterCampaign::STATUS_SENT]);
        $campaigns->saveOrFail($recent);

        $subscribers = $this->getTableLocator()->get('NewsletterSubscribers');
        $recipients = $this->getTableLocator()->get('NewsletterCampaignRecipients');
        $i = 0;
        foreach ([
            [$campaign->id, NewsletterCampaignRecipient::STATUS_SENT, 13],
            [$campaign->id, NewsletterCampaignRecipient::STATUS_SENT, 13],
            [$campaign->id, NewsletterCampaignRecipient::STATUS_FAILED, 13],
            [$recent->id, NewsletterCampaignRecipient::STATUS_SENT, 11],
        ] as [$campaignId, $status, $months]) {
            $i++;
            $subscriber = $subscribers->newEntity([
                'email' => 'empf' . $i . '@example.test',
                'status' => NewsletterSubscriber::STATUS_ACTIVE,
                'token' => NewsletterSubscriber::generateToken(),
                'source' => NewsletterSubscriber::SOURCE_IMPORT,
            ]);
            $subscribers->saveOrFail($subscriber);
            $date = DateTime::now()->subMonths($months);
            $recipient = $recipients->newEntity([
                'campaign_id' => $campaignId,
                'subscriber_id' => $subscriber->id,
                'email' => $subscriber->email,
                'status' => $status,
                'sent_at' => $date,
            ]);
            $recipients->saveOrFail($recipient);
            $recipients->updateAll(['created' => $date], ['id' => $recipient->id]);
        }

        $this->exec('data_retention');
        $this->assertOutputContains('Zustellstatus von 3 Empfänger:innen gelöscht');
        $this->assertSame(0, $recipients->find()->where(['campaign_id' => $campaign->id])->count());
        $this->assertSame(1, $recipients->find()->where(['campaign_id' => $recent->id])->count());

        // Kampagne und Summen bleiben
        $campaign = $campaigns->get($campaign->id);
        $this->assertSame(3, (int)$campaign->count_total);
        $this->assertSame(2, (int)$campaign->count_sent);
        $this->assertSame(1, (int)$campaign->count_failed);
        $progress = (new NewsletterCampaignService())->getProgress($campaign);
        $this->assertSame(3, $progress['total']);
        $this->assertSame(2, $progress['sent']);
        // Abonnent:innen selbst bleiben
        $this->assertSame(4, $subscribers->find()->count());
    }

    public function testDefaultLimitPerRunIsSmall(): void
    {
        $this->assertSame(3, InactiveCustomerService::DEFAULT_MAX_PER_RUN);
        $this->assertSame(3, InactiveCustomerService::getMaxPerRun());
        $this->changeConfiguration('FCS_INACTIVE_CUSTOMER_MAX_PER_RUN', '');
        $this->assertSame(3, InactiveCustomerService::getMaxPerRun());
    }

    public function testDeactivatedAccountIsNotifiedWithReplyInsteadOfLogin(): void
    {
        $this->enable();
        $this->resetCustomerCreditBalance();
        $this->assertFalse((bool)$this->getTableLocator()->get('Customers')->get(self::SELF_SERVICE)->active);

        $this->exec('data_retention --dry-run');
        $this->assertOutputContains('Inaktive Kund:innen deaktiviert: 1 von 2 Konten (zu löschen 0, anzukündigen 1, gesperrt 0, Frist läuft 0)');

        $this->exec('data_retention');
        $this->runAndAssertQueue();
        $this->assertMailCount(2);
        $loginUrl = Configure::read('App.fullBaseUrl') . '/anmelden';

        $disabledMail = $this->getMailHtmlTo('fcs-demo-sb-kunde@mailinator.com');
        $this->assertStringContainsString('derzeit deaktiviert', $disabledMail);
        $this->assertStringContainsString('Antwort auf diese E-Mail', $disabledMail);
        $this->assertStringNotContainsString($loginUrl, $disabledMail);
        $this->assertStringNotContainsString('melde dich bis dahin einfach einmal an', $disabledMail);

        $activeMail = $this->getMailHtmlTo('fcs-demo-mitglied@mailinator.com');
        $this->assertStringContainsString($loginUrl, $activeMail);
        $this->assertStringNotContainsString('derzeit deaktiviert', $activeMail);

        // gleiche Frist wie aktive Konten: nach Ablauf gelöscht
        $this->setNoticeDates(self::SELF_SERVICE, DateTime::now()->subDays(60), DateTime::now()->subDays(60));
        $this->exec('data_retention --dry-run');
        $this->assertOutputContains('(zu löschen 1, anzukündigen 0, gesperrt 0, Frist läuft 0)');
        $this->exec('data_retention');
        $this->assertFalse($this->customerExists(self::SELF_SERVICE));
    }

    public function testDeactivatedAccountKeptWhenAdminActivatesIt(): void
    {
        $this->enable();
        $this->resetCustomerCreditBalance();
        $this->exec('data_retention');
        $this->runAndAssertQueue();
        $this->setNoticeDates(self::SELF_SERVICE, DateTime::now()->subDays(60), DateTime::now()->subDays(60));

        $this->loginAsSuperadmin();
        $this->post('/admin/customers/changeStatus/' . self::SELF_SERVICE . '/1/0');
        $this->assertTrue((bool)$this->getTableLocator()->get('Customers')->get(self::SELF_SERVICE)->active);

        $notice = $this->getNotice(self::SELF_SERVICE);
        $this->assertNotNull($notice->reacted);
        $this->assertSame(InactiveCustomerNotice::REACTION_REACTIVATED, $notice->reaction);
        $this->assertSame(1, $this->countActionLogs('inactive_customer_reacted'));

        $this->exec('data_retention');
        $this->assertTrue($this->customerExists(self::SELF_SERVICE));

        // Deaktivieren ist keine Reaktion
        $this->post('/admin/customers/changeStatus/' . self::SELF_SERVICE . '/0/0');
        $this->assertSame(1, $this->countActionLogs('inactive_customer_reacted'));
    }

    public function testPreviewShowsDeactivatedAndOtherRetention(): void
    {
        $this->resetCustomerCreditBalance();
        $this->loginAsSuperadmin();
        $this->get($this->Slug->getInactiveCustomers());
        $this->assertResponseOk();
        $this->assertResponseContains('Davon deaktiviert: <b>1</b> von <b>2</b> Konten');
        $this->assertResponseContains('Datenbank-Sicherungen:');
        $this->assertResponseContains('Aktionsprotokoll:');
    }

    public function testDbBackupRetention(): void
    {
        $dir = TMP . 'db-backup-retention-test';
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        $name = fn(DateTime $date): string => $dir . DS . 'example-com-' . $date->format('Y-m-d_H-i-s') . '.bz2';
        $now = DateTime::now();
        $old1 = $name($now->subDays(40));
        $old2 = $name($now->subDays(31));
        $recent = $name($now->subDays(29));
        foreach ([$old1, $old2, $recent] as $file) {
            file_put_contents($file, 'x');
        }
        // andere Dateien bleiben, auch wenn sie alt sind
        file_put_contents($dir . DS . 'handarbeit.sql.bz2', 'x');
        touch($dir . DS . 'handarbeit.sql.bz2', $now->subDays(400)->getTimestamp());

        $service = new DbBackupRetentionService($dir);
        $this->assertSame(['files' => 2, 'bytes' => 2, 'total' => 3], $service->purge(30, true));
        $this->assertFileExists($old1);

        $this->assertSame(['files' => 2, 'bytes' => 2, 'total' => 3], $service->purge(30));
        $this->assertFileDoesNotExist($old1);
        $this->assertFileDoesNotExist($old2);
        $this->assertFileExists($recent);
        $this->assertFileExists($dir . DS . 'handarbeit.sql.bz2');

        // die jüngste Sicherung bleibt immer, auch wenn sie älter als die Frist ist
        $this->assertSame(['files' => 0, 'bytes' => 0, 'total' => 1], $service->purge(1, false, $now->addDays(100)));
        $this->assertFileExists($recent);
        $older = $name($now->subDays(35));
        file_put_contents($older, 'x');
        $this->assertSame(['files' => 1, 'bytes' => 1, 'total' => 2], $service->purge(1, false, $now->addDays(100)));
        $this->assertFileDoesNotExist($older);
        $this->assertFileExists($recent);

        // 0 = aus
        file_put_contents($older, 'x');
        $this->assertSame(['files' => 0, 'bytes' => 0, 'total' => 2], $service->purge(0));
        $this->assertFileExists($older);

        foreach (glob($dir . DS . '*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($dir);

        // Einstellung
        $this->assertSame(14, DbBackupRetentionService::getRetentionDays());
        $this->changeConfiguration('FCS_DB_BACKUP_RETENTION_DAYS', 0);
        $this->assertSame(0, DbBackupRetentionService::getRetentionDays());
        $this->exec('data_retention --dry-run');
        $this->assertOutputContains('Datenbank-Sicherungen: Löschfrist ist ausgeschaltet.');
    }

    public function testActionLogRetentionInBatches(): void
    {
        /** @var \App\Model\Table\ActionLogsTable $table */
        $table = $this->getTableLocator()->get('ActionLogs');
        $table->deleteAll([]);
        $now = DateTime::now();
        foreach ([25, 25, 25, 26, 30, 23, 1] as $i => $months) {
            $table->getConnection()->insertQuery('fcs_action_logs', [
                'type' => 'test_retention',
                'customer_id' => 0,
                'object_id' => $i,
                'object_type' => '',
                'text' => 'Eintrag ' . $i,
                'date' => $now->subMonths($months)->format('Y-m-d H:i:s'),
            ])->execute();
        }

        $this->assertSame(24, \App\Model\Table\ActionLogsTable::getRetentionMonths());
        $this->assertSame(5, $table->purgeExpired(null, true));
        $this->assertSame(7, $table->find()->count());

        // Stapel von 2: alle 5 alten Einträge in mehreren Durchgängen
        $this->assertSame(5, $table->purgeExpired(null, false, null, 2));
        $this->assertSame([5, 6], $table->find()->orderBy(['object_id' => 'ASC'])->all()->extract('object_id')->toList());

        // 0 = aus
        $this->assertSame(0, $table->purgeExpired(0, false, $now->addYears(10)));
        $this->assertSame(2, $table->find()->count());

        // Cronjob: löscht und protokolliert
        $table->getConnection()->insertQuery('fcs_action_logs', [
            'type' => 'test_retention', 'customer_id' => 0, 'object_id' => 99, 'object_type' => '', 'text' => 'alt',
            'date' => $now->subMonths(30)->format('Y-m-d H:i:s'),
        ])->execute();
        $this->exec('data_retention --dry-run');
        $this->assertOutputContains('Aktionsprotokoll: 1 Einträge gelöscht (älter als 24 Monate).');
        $this->assertSame(3, $table->find()->count());
        $this->exec('data_retention');
        $this->assertOutputContains('Aktionsprotokoll: 1 Einträge gelöscht (älter als 24 Monate).');
        $this->assertFalse($table->exists(['object_id' => 99, 'type' => 'test_retention']));
        $this->assertSame(1, $this->countActionLogs('cronjob_data_retention'));
    }

    public function testRetentionSettingsValidation(): void
    {
        $this->loginAsSuperadmin();
        foreach ([
            ['FCS_DB_BACKUP_RETENTION_DAYS', '-1', '14'],
            ['FCS_DB_BACKUP_RETENTION_DAYS', '21', '21'],
            ['FCS_ACTION_LOG_RETENTION_MONTHS', '241', '24'],
            ['FCS_ACTION_LOG_RETENTION_MONTHS', '36', '36'],
            ['FCS_INACTIVE_CUSTOMER_MAX_PER_RUN', '0', '3'],
        ] as [$name, $value, $expected]) {
            $this->post($this->Slug->getConfigurationEdit($name), [
                'Configurations' => ['value' => $value],
                'referer' => '/',
            ]);
            $this->assertEquals($expected, $this->getTableLocator()->get('Configurations')->get($name)->value, $name . ' ' . $value);
        }
    }

    public function testLogFilesRetention(): void
    {
        $dir = TMP . 'log-retention-test';
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        $old = DateTime::now()->subDays(31)->format('Y-m-d H:i:s');
        $new = DateTime::now()->subDays(29)->format('Y-m-d H:i:s');
        file_put_contents($dir . DS . 'error.log', $old . " Error: alt\nStack trace\n#0 foo\n" . $new . " Error: neu\n#0 bar\n");
        file_put_contents($dir . DS . 'debug.log', $new . " Debug: neu\n");
        file_put_contents($dir . DS . 'error.log.1', 'rotiert');
        touch($dir . DS . 'error.log.1', DateTime::now()->subDays(40)->getTimestamp());
        file_put_contents($dir . DS . 'cli-error.log.2', 'rotiert neu');

        $service = new LogFileRetentionService($dir);
        $this->assertSame(['files' => 1, 'entries' => 1], $service->purge(30, true));
        $this->assertStringContainsString('alt', (string)file_get_contents($dir . DS . 'error.log'));

        $this->assertSame(['files' => 1, 'entries' => 1], $service->purge(30));
        $this->assertSame($new . " Error: neu\n#0 bar\n", file_get_contents($dir . DS . 'error.log'));
        $this->assertSame($new . " Debug: neu\n", file_get_contents($dir . DS . 'debug.log'));
        $this->assertFileDoesNotExist($dir . DS . 'error.log.1');
        $this->assertFileExists($dir . DS . 'cli-error.log.2');

        // 0 = aus
        file_put_contents($dir . DS . 'error.log', $old . " Error: alt\n");
        $this->assertSame(['files' => 0, 'entries' => 0], $service->purge(0));

        foreach (glob($dir . DS . '*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($dir);
    }

}
