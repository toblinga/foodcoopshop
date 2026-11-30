<?php
declare(strict_types=1);

namespace App\Model\Table;

/**
 * Sperrliste fuer Newsletter-Adressen (nur Newsletter, Transaktionsmails sind nicht betroffen).
 *
 * @extends \App\Model\Table\AppTable<\Cake\ORM\Entity>
 */
class NewsletterSuppressionsTable extends AppTable
{

    public const REASON_BOUNCE = 'bounce';
    public const REASON_COMPLAINT = 'complaint';
    public const REASON_TRANSIENT_SERIES = 'transient_series';

    public const REASON_LABELS = [
        self::REASON_BOUNCE => 'Bounce permanent',
        self::REASON_COMPLAINT => 'Complaint',
        self::REASON_TRANSIENT_SERIES => 'Transient-Serie',
    ];

    public function initialize(array $config): void
    {
        $this->setTable('newsletter_suppressions');
        parent::initialize($config);
        $this->setPrimaryKey('id');
    }

    public static function reasonLabel(string $reason): string
    {
        return self::REASON_LABELS[$reason] ?? $reason;
    }

    /**
     * Sperrt eine Adresse. Mehrfaches Sperren ist unproblematisch (erste Begruendung bleibt erhalten).
     */
    public function suppress(string $email, string $reason): void
    {
        $this->getConnection()->execute(
            'INSERT IGNORE INTO ' . $this->getTable() . ' (email, reason, created) VALUES (?, ?, NOW())',
            [mb_strtolower(trim($email)), $reason],
        );
    }

    public function isSuppressed(string $email): bool
    {
        return $this->exists(['email' => mb_strtolower(trim($email))]);
    }

    /**
     * Hebt die Sperre einer Adresse auf. Gibt zurueck, ob ein Eintrag entfernt wurde.
     */
    public function remove(string $email): bool
    {
        return $this->deleteAll(['email' => mb_strtolower(trim($email))]) > 0;
    }

    /**
     * Sperren zu einer Liste von Adressen. Schluessel ist die kleingeschriebene Adresse.
     *
     * @param list<string> $emails
     * @return array<string, \Cake\Datasource\EntityInterface>
     */
    public function findForEmails(array $emails): array
    {
        $normalized = array_values(array_unique(array_map(fn (string $e): string => mb_strtolower(trim($e)), $emails)));
        if ($normalized === []) {
            return [];
        }
        $result = [];
        foreach ($this->find()->where(['email IN' => $normalized])->all() as $row) {
            $result[(string)$row->email] = $row;
        }
        return $result;
    }

}
