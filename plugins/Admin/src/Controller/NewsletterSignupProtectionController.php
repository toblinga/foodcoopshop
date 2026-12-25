<?php
declare(strict_types=1);

namespace Admin\Controller;

use App\Services\Newsletter\IpRange;
use App\Services\Newsletter\NewsletterCaptchaService;
use App\Services\Newsletter\NewsletterCountryRangeImporter;
use App\Services\Newsletter\NewsletterIpFilter;
use App\Services\Newsletter\NewsletterIpRuleService;
use App\Services\Newsletter\NewsletterProtectionSettings;
use App\Services\Newsletter\NewsletterSignupGuard;
use Cake\Event\EventInterface;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Response;
use Cake\I18n\DateTime;
use Cake\Log\Log;
use Throwable;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Newsletter > Anmeldeschutz: Grenzwerte, ALTCHA, Länderfilter (nur DACH), IP-Sperrliste und Ausnahmeliste.
 * Nur Superadmin und Admin (NewsletterSignupProtectionPolicy).
 *
 * @since         FoodCoopShop 4.3.1 (fork lieblingsspeis)
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class NewsletterSignupProtectionController extends AdminAppController
{

    public const URL = '/admin/newsletter-signup-protection';

    // Länderdaten älter als so viele Tage => Hinweis (Cronjob läuft monatlich)
    public const COUNTRY_DATA_STALE_DAYS = 45;

    public function beforeFilter(EventInterface $event): void
    {
        parent::beforeFilter($event);
        NewsletterProtectionSettings::reset();
    }

    public function index(): void
    {
        $ruleService = new NewsletterIpRuleService();
        $filter = new NewsletterIpFilter();

        $settings = [];
        foreach (array_keys(NewsletterProtectionSettings::INT_SETTINGS) as $key) {
            $settings[$key] = NewsletterProtectionSettings::getInt($key);
        }
        foreach (array_keys(NewsletterProtectionSettings::BOOL_SETTINGS) as $key) {
            $settings[$key] = NewsletterProtectionSettings::getBool($key);
        }
        $settings['allowedCountries'] = implode(', ', NewsletterProtectionSettings::getAllowedCountries());

        $countryDataUpdatedAt = NewsletterProtectionSettings::getCountryDataUpdatedAt();
        $countryRows = $filter->countCountryRanges();
        $countryDataStale = $countryDataUpdatedAt === null
            || $countryDataUpdatedAt->lessThan(DateTime::now()->subDays(self::COUNTRY_DATA_STALE_DAYS));

        $checkIp = trim((string)$this->getRequest()->getQuery('checkIp'));
        $checkResult = null;
        if ($checkIp !== '') {
            $checkResult = $this->checkIp($checkIp, $filter);
        }

        $this->set([
            'settings' => $settings,
            'blockRules' => $ruleService->findAll(NewsletterIpFilter::LIST_BLOCK),
            'allowRules' => $ruleService->findAll(NewsletterIpFilter::LIST_ALLOW),
            'countryRows' => $countryRows,
            'countryDataUpdatedAt' => $countryDataUpdatedAt,
            'countryDataSource' => (string)NewsletterProtectionSettings::getRaw(NewsletterProtectionSettings::KEY_COUNTRY_DATA_SOURCE),
            'countryDataStale' => $countryDataStale,
            'checkIp' => $checkIp,
            'checkResult' => $checkResult,
            'difficultyOptions' => NewsletterCaptchaService::DIFFICULTY_OPTIONS,
            'listLabels' => NewsletterIpRuleService::LIST_LABELS,
            'formData' => (array)$this->getRequest()->getSession()->consume('NewsletterSignupProtection.formData'),
            'formErrors' => (array)$this->getRequest()->getSession()->consume('NewsletterSignupProtection.formErrors'),
            'title_for_layout' => 'Newsletter: Anmeldeschutz',
        ]);
    }

    /**
     * @return array{ip: string, valid: bool, country: string|null, verdict: string, rule: string|null}
     */
    private function checkIp(string $ip, NewsletterIpFilter $filter): array
    {
        $parsed = IpRange::parseIp($ip);
        if ($parsed === null) {
            return ['ip' => $ip, 'valid' => false, 'country' => null, 'verdict' => 'keine gültige IP-Adresse', 'rule' => null];
        }
        $allow = $filter->findRule(NewsletterIpFilter::LIST_ALLOW, $parsed['version'], $parsed['bin']);
        $block = $filter->findRule(NewsletterIpFilter::LIST_BLOCK, $parsed['version'], $parsed['bin']);
        $reason = $filter->getRejectReason($ip);
        $verdict = match ($reason) {
            NewsletterSignupGuard::REASON_IP_BLOCKED => 'abgelehnt (Sperrliste)',
            NewsletterSignupGuard::REASON_COUNTRY_NOT_ALLOWED => 'abgelehnt (Land nicht erlaubt)',
            default => $allow !== null ? 'erlaubt (Ausnahmeliste)' : 'erlaubt',
        };
        $rule = $allow['cidr'] ?? $block['cidr'] ?? null;
        return [
            'ip' => $ip,
            'valid' => true,
            'country' => $filter->getCountry($parsed['version'], $parsed['bin']),
            'verdict' => $verdict,
            'rule' => $rule !== null ? (string)$rule : null,
        ];
    }

    public function saveSettings(): ?Response
    {
        $this->getRequest()->allowMethod(['post']);
        $data = (array)$this->getRequest()->getData('Settings');
        $userId = $this->getUserId();
        $errors = [];

        foreach (NewsletterProtectionSettings::INT_SETTINGS as $key => [, $min, $max]) {
            if (!array_key_exists($key, $data)) {
                continue;
            }
            $value = trim((string)$data[$key]);
            if (!preg_match('/^\d+$/', $value) || (int)$value < $min || (int)$value > $max) {
                $errors[] = self::LABELS[$key] . ': bitte eine Zahl von ' . $min . ' bis ' . $max . '.';
                continue;
            }
            NewsletterProtectionSettings::set($key, (string)(int)$value, $userId);
        }
        if (isset($data['minSeconds'], $data['maxSeconds']) && (int)$data['minSeconds'] >= (int)$data['maxSeconds']) {
            $errors[] = 'Die Mindestzeit muss kleiner als die Höchstzeit sein.';
        }
        foreach (array_keys(NewsletterProtectionSettings::BOOL_SETTINGS) as $key) {
            if (array_key_exists($key, $data)) {
                NewsletterProtectionSettings::set($key, !empty($data[$key]) ? '1' : '0', $userId);
            }
        }
        if (array_key_exists('allowedCountries', $data)) {
            $countries = NewsletterProtectionSettings::parseCountries((string)$data['allowedCountries']);
            if ($countries === []) {
                $errors[] = 'Erlaubte Länder: bitte mindestens einen Ländercode (z. B. AT, DE, CH).';
            } else {
                NewsletterProtectionSettings::set(NewsletterProtectionSettings::KEY_ALLOWED_COUNTRIES, implode(',', $countries), $userId);
            }
        }

        if ($errors !== []) {
            $this->Flash->error(implode('<br />', array_map('h', $errors)));
        } else {
            $this->Flash->success('Die Einstellungen zum Anmeldeschutz wurden gespeichert.');
        }
        return $this->redirect(self::URL);
    }

    public const LABELS = [
        'maxConfirmationMailsPerIpPerHour' => 'Bestätigungsmails je IP-Adresse und Stunde',
        'maxConfirmationMailsPerDay' => 'Bestätigungsmails über die Website in 24 Stunden',
        'minSeconds' => 'Mindestzeit bis zum Absenden (Sekunden)',
        'maxSeconds' => 'Höchstzeit bis zum Absenden (Sekunden)',
        'captchaMaxNumber' => 'Schwierigkeit der ALTCHA-Prüfung',
    ];

    /**
     * Neuer Bereich, auch aus dem Dialog "IP-Adressbereich sperren" der Abonnent:innen-Liste (redirect zurück).
     */
    public function addRule(): ?Response
    {
        $this->getRequest()->allowMethod(['post']);
        $data = (array)$this->getRequest()->getData('Rule');
        $list = (string)($data['list'] ?? NewsletterIpFilter::LIST_BLOCK);
        $result = (new NewsletterIpRuleService())->add($list, (string)($data['cidr'] ?? ''), (string)($data['note'] ?? ''), $this->getUserId());
        $redirect = $this->getSafeRedirect((string)$this->getRequest()->getData('redirect'));
        if ($result['errors'] !== []) {
            $this->Flash->error(implode('<br />', array_map('h', $result['errors'])));
            if ($redirect === self::URL) {
                $this->getRequest()->getSession()->write('NewsletterSignupProtection.formData', $data);
                $this->getRequest()->getSession()->write('NewsletterSignupProtection.formErrors', $result['errors']);
            }
            return $this->redirect($redirect);
        }
        $label = $list === NewsletterIpFilter::LIST_ALLOW ? 'Ausnahmeliste' : 'Sperrliste';
        $this->Flash->success('Der Bereich ' . h((string)$result['cidr']) . ' steht jetzt auf der ' . $label . '.');
        Log::info('Newsletter-Anmeldeschutz: Bereich ' . $result['cidr'] . ' zur ' . $label . ' hinzugefügt (Admin ' . $this->getUserId() . ')');
        return $this->redirect($redirect);
    }

    public function editRule(int $id): ?Response
    {
        $service = new NewsletterIpRuleService();
        $rule = $service->get($id);
        if ($rule === null) {
            throw new NotFoundException();
        }
        $errors = [];
        if ($this->getRequest()->is(['post', 'put'])) {
            $data = (array)$this->getRequest()->getData('Rule');
            $result = $service->update($id, (string)($data['list'] ?? ''), (string)($data['cidr'] ?? ''), (string)($data['note'] ?? ''), $this->getUserId());
            if ($result['errors'] === []) {
                $this->Flash->success('Der Bereich ' . h((string)$result['cidr']) . ' wurde gespeichert.');
                return $this->redirect(self::URL);
            }
            $errors = $result['errors'];
            $rule = array_merge($rule, array_intersect_key($data, array_flip(['list', 'cidr', 'note'])));
        }
        $this->set([
            'rule' => $rule,
            'errors' => $errors,
            'listLabels' => NewsletterIpRuleService::LIST_LABELS,
            'title_for_layout' => 'Newsletter: IP-Bereich bearbeiten',
        ]);
        return null;
    }

    public function deleteRule(int $id): ?Response
    {
        $this->getRequest()->allowMethod(['post']);
        $service = new NewsletterIpRuleService();
        $rule = $service->get($id);
        if ($rule === null || !$service->delete($id)) {
            throw new NotFoundException();
        }
        $this->Flash->success('Der Bereich ' . h((string)$rule['cidr']) . ' wurde gelöscht.');
        return $this->redirect(self::URL);
    }

    public function updateCountryRanges(): ?Response
    {
        $this->getRequest()->allowMethod(['post']);
        set_time_limit(300);
        try {
            $result = (new NewsletterCountryRangeImporter())->import();
            $this->Flash->success('Länderdaten aktualisiert: ' . number_format($result['rows'], 0, ',', '.') . ' Bereiche aus ' . $result['countries'] . ' Ländern.');
        } catch (Throwable $e) {
            Log::error('Newsletter-Anmeldeschutz: Länderdaten konnten nicht aktualisiert werden: ' . $e->getMessage());
            $this->Flash->error('Die Länderdaten konnten nicht aktualisiert werden: ' . h($e->getMessage())
                . ' Die bisherigen Daten bleiben erhalten. Alternativ auf dem Server: bin/cake newsletter update_country_ranges');
        }
        return $this->redirect(self::URL);
    }

    private function getUserId(): ?int
    {
        $identity = $this->identity;
        return $identity !== null ? (int)$identity->getId() : null;
    }

    /**
     * Nur Rücksprung auf die beiden Newsletter-Seiten (mit Filter-Query der Abonnent:innen-Liste).
     */
    private function getSafeRedirect(string $redirect): string
    {
        if (preg_match('#^/admin/newsletter-subscribers(\?[^\s<>"]*)?$#', $redirect)) {
            return $redirect;
        }
        return self::URL;
    }

}
