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

    public function initialize(array $config): void
    {
        $this->setTable('newsletter_suppressions');
        parent::initialize($config);
        $this->setPrimaryKey('id');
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

}
