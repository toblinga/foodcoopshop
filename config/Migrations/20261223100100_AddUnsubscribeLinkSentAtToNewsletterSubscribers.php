<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Wann zuletzt ein Abmeldelink per E-Mail angefordert wurde (/newsletter/abmelden). Begrenzt, wie oft dieselbe
 * Adresse diese Mail bekommt. In der Datenbank, weil der Cache bei jeder Produktänderung geleert wird.
 */
class AddUnsubscribeLinkSentAtToNewsletterSubscribers extends BaseMigration
{
    public function change(): void
    {
        $this->table('fcs_newsletter_subscribers')
            ->addColumn('unsubscribe_link_sent_at', 'datetime', [
                'default' => null,
                'null' => true,
                'after' => 'confirmed_at',
            ])
            ->update();
    }
}
