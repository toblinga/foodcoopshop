<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * SES-Rückmeldungen mit dem Mail-Protokoll verknüpfen.
 *
 * - ses_message_id: mail.messageId aus der SES-Meldung. Das ist dieselbe ID, die SES beim Versand per SMTP
 *   zurückgibt ("250 Ok <id>") und die im Mail-Protokoll als fcs_mail_logs.transport_message_id steht.
 * - event_at: Zeitpunkt des Ereignisses laut SES (created bleibt der Eingang beim Shop).
 * - sub_type: bounceSubType, complaintFeedbackType bzw. delayType.
 * - diagnostic: Diagnose des Empfangsservers (diagnosticCode), SMTP-Antwort bei Delivery, Grund bei Reject.
 *
 * Altdaten: SesEventProcessor hat den Payload bisher nicht gespeichert (nur SNS-MessageId, Typ und Adresse),
 * daher lassen sich die neuen Spalten für vorhandene Einträge nicht nachträglich befüllen. Sie bleiben leer.
 */
class AddSesMessageIdToSesEvents extends BaseMigration
{
    public function up(): void
    {
        $this->table('fcs_ses_events')
            ->addColumn('ses_message_id', 'string', ['limit' => 255, 'null' => true, 'default' => null])
            ->addColumn('event_at', 'datetime', ['null' => true, 'default' => null])
            ->addColumn('sub_type', 'string', ['limit' => 64, 'null' => true, 'default' => null])
            ->addColumn('diagnostic', 'text', ['null' => true, 'default' => null])
            ->addIndex(['ses_message_id'], ['name' => 'idx_ses_events_ses_message_id'])
            // Aufräumen nach Typ und Alter (SesEventsTable::purgeExpired)
            ->addIndex(['type', 'created'], ['name' => 'idx_ses_events_type_created'])
            ->update();
    }

    public function down(): void
    {
        $this->table('fcs_ses_events')
            ->removeIndexByName('idx_ses_events_type_created')
            ->removeIndexByName('idx_ses_events_ses_message_id')
            ->removeColumn('ses_message_id')
            ->removeColumn('event_at')
            ->removeColumn('sub_type')
            ->removeColumn('diagnostic')
            ->update();
    }
}
