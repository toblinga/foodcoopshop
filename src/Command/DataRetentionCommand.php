<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Löschfristen laut Datenschutzerklärung (FCS-Cronjob "DataRetention", täglich nachts):
 *
 * a) inaktive Kund:innen ankündigen bzw. löschen (nur wenn FCS_INACTIVE_CUSTOMER_DELETION_ENABLED an ist)
 * b) unbestätigte Newsletter-Anmeldungen (FCS_NEWSLETTER_PENDING_RETENTION_DAYS)
 * c) Zustellstatus je Empfänger:in einer Newsletter-Kampagne (FCS_NEWSLETTER_DELIVERY_STATUS_RETENTION_MONTHS)
 * d) Protokolldateien der Shop-Software (FCS_LOG_FILES_RETENTION_DAYS)
 * e) Datenbank-Sicherungen in files_private/db-backups (FCS_DB_BACKUP_RETENTION_DAYS, die jüngste bleibt immer)
 * f) Aktionsprotokoll (FCS_ACTION_LOG_RETENTION_MONTHS, in Stapeln)
 *
 * Hauptschalter FCS_DATA_RETENTION_ENABLED (Standard aus): Solange er aus ist, löscht der Cronjob nichts und verschickt
 * nichts; er läuft wie ein Trockenlauf durch und protokolliert, was beim Einschalten gelöscht würde.
 * Das Mail-Protokoll (Cronjob CleanupMailLogs) hängt nicht an diesem Schalter.
 *
 * Alle Teile arbeiten mit Stichtagen und holen damit auch nach, wenn der Cronjob länger nicht lief
 * (bei a) begrenzt durch FCS_INACTIVE_CUSTOMER_MAX_PER_RUN je Lauf).
 *
 * Trockenlauf: bin/cake data_retention --dry-run (ändert nichts, verschickt nichts, gibt nur Zahlen aus;
 * a) wird dabei auch bei ausgeschalteter Funktion berechnet).
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */

namespace App\Command;

use App\Model\Table\ActionLogsTable;
use App\Model\Table\NewsletterCampaignRecipientsTable;
use App\Services\DataRetention\DataRetentionSettings;
use App\Services\DataRetention\DbBackupRetentionService;
use App\Services\DataRetention\InactiveCustomerService;
use App\Services\DataRetention\LogFileRetentionService;
use App\Services\Newsletter\NewsletterSubscriberService;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;

class DataRetentionCommand extends AppCommand
{

    public static function defaultName(): string
    {
        return 'data_retention';
    }

    public function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        $parser->setDescription('Löschfristen laut Datenschutzerklärung (inaktive Kund:innen, Newsletter, Protokolldateien, Datenbank-Sicherungen, Aktionsprotokoll).');
        $parser->addOption('dry-run', [
            'boolean' => true,
            'help' => 'Nur zählen, nichts ändern und nichts verschicken.',
        ]);
        return $parser;
    }

    public function execute(Arguments $args, ConsoleIo $io): int
    {
        // der FCS-Cronjob übergibt leere Arguments ohne Optionen
        $dryRun = $args->hasOption('dry-run') && (bool)$args->getOption('dry-run');
        // Hauptschalter aus: nichts löschen, nichts verschicken, nur zählen (wie im Trockenlauf)
        $retentionEnabled = DataRetentionSettings::isEnabled();
        $countOnly = $dryRun || !$retentionEnabled;

        $this->startTimeLogging();
        $lines = [];
        if (!$retentionEnabled) {
            $lines[] = __('Data_retention_switched_off');
        }

        $inactive = (new InactiveCustomerService())->run($countOnly);
        if ($inactive['enabled'] || $countOnly) {
            $lines[] = __('Data_retention_inactive_customers_{0}_{1}_{2}_{3}_{4}', [
                $inactive['notified'],
                $inactive['deleted'],
                $inactive['blocked'],
                $inactive['waiting'],
                $inactive['reacted'],
            ]);
            $lines[] = __('Data_retention_inactive_customers_deactivated_{0}_{1}_{2}_{3}_{4}_{5}', [
                $inactive['disabled'],
                $inactive['candidates'],
                $inactive['disabledByKey']['toDelete'] ?? 0,
                $inactive['disabledByKey']['toNotify'] ?? 0,
                $inactive['disabledByKey']['blocked'] ?? 0,
                $inactive['disabledByKey']['waiting'] ?? 0,
            ]);
            if ($inactive['excluded'] !== []) {
                $lines[] = __('Data_retention_inactive_customers_excluded_{0}_{1}_{2}_{3}', [
                    $inactive['excluded'][InactiveCustomerService::EXCLUDED_MANUFACTURER_LOGIN],
                    $inactive['excluded'][InactiveCustomerService::EXCLUDED_CONTACT_PERSON],
                    $inactive['excluded'][InactiveCustomerService::EXCLUDED_OTHER_GROUP],
                    $inactive['excluded'][InactiveCustomerService::EXCLUDED_OTHER],
                ]);
            }
            if ($inactive['limited']) {
                $lines[] = __('Data_retention_inactive_customers_limited_{0}_{1}_{2}', [
                    $inactive['maxPerRun'],
                    $inactive['dueNotifications'],
                    $inactive['dueDeletions'],
                ]);
            }
            if (!$inactive['enabled']) {
                $lines[] = __('Data_retention_inactive_customers_disabled');
            }
        } else {
            $lines[] = __('Data_retention_inactive_customers_disabled');
        }

        $pending = (new NewsletterSubscriberService())->purgeExpiredPending(null, $countOnly);
        $lines[] = __('Data_retention_newsletter_pending_{0}_{1}', [$pending, NewsletterSubscriberService::getPendingRetentionDays()]);

        /** @var NewsletterCampaignRecipientsTable $recipientsTable */
        $recipientsTable = $this->getTableLocator()->get('NewsletterCampaignRecipients');
        $recipients = $recipientsTable->purgeExpired(null, $countOnly);
        $lines[] = __('Data_retention_newsletter_recipients_{0}_{1}', [$recipients, NewsletterCampaignRecipientsTable::getRetentionMonths()]);

        $logs = (new LogFileRetentionService())->purge(null, $countOnly);
        $lines[] = __('Data_retention_log_files_{0}_{1}_{2}', [$logs['entries'], $logs['files'], LogFileRetentionService::getRetentionDays()]);

        $backups = (new DbBackupRetentionService())->purge(null, $countOnly);
        $backupDays = DbBackupRetentionService::getRetentionDays();
        $lines[] = $backupDays > 0
            ? __('Data_retention_db_backups_{0}_{1}_{2}', [$backups['files'], $backups['total'], $backupDays])
            : __('Data_retention_db_backups_off');

        /** @var ActionLogsTable $actionLogsTable */
        $actionLogsTable = $this->getTableLocator()->get('ActionLogs');
        $actionLogMonths = ActionLogsTable::getRetentionMonths();
        // vor dem Eintrag dieses Laufs löschen, der eigene Eintrag ist ohnehin neu
        $actionLogs = $actionLogsTable->purgeExpired(null, $countOnly);
        $lines[] = $actionLogMonths > 0
            ? __('Data_retention_action_logs_{0}_{1}', [$actionLogs, $actionLogMonths])
            : __('Data_retention_action_logs_off');

        $this->stopTimeLogging();

        if ($dryRun) {
            $io->out(__('Data_retention_dry_run'));
        }
        foreach ($lines as $line) {
            $io->out($line);
        }
        $io->out($this->getRuntime());

        if (!$dryRun) {
            $this->getTableLocator()->get('ActionLogs')->customSave(
                'cronjob_data_retention',
                0,
                0,
                '',
                implode('<br />', $lines) . '<br />' . $this->getRuntime(),
            );
        }

        return static::CODE_SUCCESS;
    }

}
