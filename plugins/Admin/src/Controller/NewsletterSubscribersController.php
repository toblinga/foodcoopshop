<?php
declare(strict_types=1);

namespace Admin\Controller;

use App\Model\Entity\NewsletterSubscriber;
use App\Services\Newsletter\IpRange;
use App\Services\Newsletter\NewsletterIpRuleService;
use App\Services\Newsletter\NewsletterSubscriberService;
use Cake\Http\Response;
use Cake\ORM\Query\SelectQuery;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Newsletter-Abonnent:innen: Liste mit Suche/Filter, manuell abmelden, CSV-Export.
 *
 * @since         FoodCoopShop 4.3.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class NewsletterSubscribersController extends AdminAppController
{

    public const STATUS_LABELS = [
        'active' => 'aktiv',
        'pending' => 'unbestätigt',
        'unsubscribed' => 'abgemeldet',
        'bounced' => 'unzustellbar',
    ];

    public const SOURCE_LABELS = [
        'startseite' => 'Website',
        'kundenkonto' => 'Kundenkonto',
        'import' => 'Import',
        'admin' => 'Admin',
    ];

    /**
     * @return SelectQuery<\App\Model\Entity\NewsletterSubscriber>
     */
    protected function filteredQuery(): SelectQuery
    {
        $request = $this->getRequest();
        $query = $this->getTableLocator()->get('NewsletterSubscribers')->find();
        $q = trim((string)$request->getQuery('q'));
        if ($q !== '') {
            $like = '%' . $q . '%';
            $query->where(['OR' => [
                'NewsletterSubscribers.email LIKE' => $like,
                'NewsletterSubscribers.first_name LIKE' => $like,
                'NewsletterSubscribers.last_name LIKE' => $like,
            ]]);
        }
        $status = (string)$request->getQuery('status');
        if (isset(self::STATUS_LABELS[$status])) {
            $query->where(['NewsletterSubscribers.status' => $status]);
        }
        $source = (string)$request->getQuery('source');
        if (isset(self::SOURCE_LABELS[$source])) {
            $query->where(['NewsletterSubscribers.source' => $source]);
        }
        return $query;
    }

    public function index(): void
    {
        $subscribers = $this->paginate($this->filteredQuery(), [
            'limit' => 500,
            'maxLimit' => 1000,
            'sortableFields' => ['NewsletterSubscribers.email', 'NewsletterSubscribers.first_name', 'NewsletterSubscribers.status', 'NewsletterSubscribers.source', 'NewsletterSubscribers.consent_at', 'NewsletterSubscribers.created'],
            'order' => ['NewsletterSubscribers.created' => 'DESC'],
        ]);
        $counts = [];
        $rows = $this->getTableLocator()->get('NewsletterSubscribers')->find()
            ->select(['status', 'n' => 'COUNT(*)'])->groupBy(['status'])->disableHydration()->all();
        foreach ($rows as $row) {
            $counts[$row['status']] = (int)$row['n'];
        }
        // Sperrliste der angezeigten Seite (SES-Bounce/Complaint), damit die Sperre direkt in der Liste steht
        $pageEmails = [];
        foreach ($subscribers as $subscriber) {
            $pageEmails[] = (string)$subscriber->email;
        }
        $suppressions = $this->getTableLocator()->get('NewsletterSuppressions')->findForEmails($pageEmails);
        // IP-Sperren (Anmeldeschutz): schon gesperrte Adressen markieren, sonst Knopf "IP-Adressbereich sperren"
        $pageIps = [];
        $suggestedRanges = [];
        foreach ($subscribers as $subscriber) {
            $ip = (string)$subscriber->consent_ip;
            if ($ip !== '' && !isset($suggestedRanges[$ip])) {
                $pageIps[] = $ip;
                $suggestedRanges[$ip] = (string)IpRange::suggestCidr($ip);
            }
        }
        $blockedIps = (new NewsletterIpRuleService())->findBlockedForIps($pageIps);
        $this->set(compact('subscribers', 'counts', 'suppressions', 'blockedIps', 'suggestedRanges'));
        $this->set('q', (string)$this->getRequest()->getQuery('q'));
        $this->set('status', (string)$this->getRequest()->getQuery('status'));
        $this->set('source', (string)$this->getRequest()->getQuery('source'));
        $this->set('statusLabels', self::STATUS_LABELS);
        $this->set('sourceLabels', self::SOURCE_LABELS);
        $this->set('title_for_layout', 'Newsletter: Abonnent:innen');
    }

    public function unsubscribe(int $id): ?Response
    {
        $this->getRequest()->allowMethod(['post']);
        /** @var NewsletterSubscriber $subscriber */
        $subscriber = $this->getTableLocator()->get('NewsletterSubscribers')->get($id);
        (new NewsletterSubscriberService())->unsubscribe($subscriber);
        $this->Flash->success(h($subscriber->email) . ' wurde abgemeldet.');
        return $this->redirect($this->referer('/admin/newsletter-subscribers'));
    }

    public function unsuppress(int $id): ?Response
    {
        $this->getRequest()->allowMethod(['post']);
        /** @var NewsletterSubscriber $subscriber */
        $subscriber = $this->getTableLocator()->get('NewsletterSubscribers')->get($id);
        $removed = $this->getTableLocator()->get('NewsletterSuppressions')->remove((string)$subscriber->email);
        if ($removed) {
            $reset = $this->resetBouncedStatusIfFromSes($subscriber);
            $this->Flash->success(h($subscriber->email) . ' ist wieder für den Newsletter freigegeben.'
                . ($reset ? ' Status wurde auf aktiv zurückgesetzt.' : ''));
        } else {
            $this->Flash->error(h($subscriber->email) . ' stand nicht auf der Sperrliste.');
        }
        return $this->redirect($this->referer('/admin/newsletter-subscribers'));
    }

    /**
     * Setzt den Status "unzustellbar" nur dann auf aktiv zurueck, wenn es eine SES-Meldung zu dieser Adresse gibt.
     * Ein von Hand gesetzter Status ohne SES-Meldung bleibt unangetastet.
     */
    private function resetBouncedStatusIfFromSes(NewsletterSubscriber $subscriber): bool
    {
        if ($subscriber->status !== NewsletterSubscriber::STATUS_BOUNCED) {
            return false;
        }
        $hasSesEvent = $this->getTableLocator()->get('SesEvents')->exists([
            'email' => mb_strtolower((string)$subscriber->email),
            // nur Bounce/Complaint; Zustellmeldungen (Delivery usw.) begruenden keinen Status "unzustellbar"
            'type IN' => \App\Model\Table\SesEventsTable::FEEDBACK_TYPES,
        ]);
        if (!$hasSesEvent) {
            return false;
        }
        $subscriber->status = NewsletterSubscriber::STATUS_ACTIVE;
        $this->getTableLocator()->get('NewsletterSubscribers')->saveOrFail($subscriber);
        return true;
    }

    public function export(): Response
    {
        $out = fopen('php://temp', 'w+');
        if ($out === false) {
            throw new \RuntimeException('temp stream');
        }
        // BOM, damit Excel Umlaute richtig liest
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['E-Mail', 'Vorname', 'Nachname', 'Status', 'Quelle', 'Einwilligung am', 'Einwilligung IP', 'Bestätigt am', 'Abgemeldet am', 'Kundennummer', 'Angelegt'], ';', '"', '');
        $fmt = fn($d) => $d ? $d->format('Y-m-d H:i:s') : '';
        foreach ($this->filteredQuery()->orderBy(['NewsletterSubscribers.email' => 'ASC'])->all() as $s) {
            // Namen kommen aus dem oeffentlichen Formular: Formel-Injektion in Excel verhindern
            $safe = fn($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v;
            fputcsv($out, [
                $safe($s->email), $safe($s->first_name), $safe($s->last_name),
                self::STATUS_LABELS[$s->status] ?? $s->status,
                self::SOURCE_LABELS[$s->source] ?? $s->source,
                $fmt($s->consent_at), $s->consent_ip, $fmt($s->confirmed_at), $fmt($s->unsubscribed_at),
                $s->id_customer, $fmt($s->created),
            ], ';', '"', '');
        }
        rewind($out);
        $csv = (string)stream_get_contents($out);
        fclose($out);
        return $this->response
            ->withType('text/csv')
            ->withCharset('UTF-8')
            ->withDownload('newsletter-abonnenten-' . date('Y-m-d') . '.csv')
            ->withStringBody($csv);
    }

}
