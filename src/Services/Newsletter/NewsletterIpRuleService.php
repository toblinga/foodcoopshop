<?php
declare(strict_types=1);

namespace App\Services\Newsletter;

use Cake\Database\Connection;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * Pflege der IP-Sperrliste und der Ausnahmeliste (fcs_newsletter_ip_rules) für die Admin-Seite "Anmeldeschutz".
 *
 * @since         FoodCoopShop 4.3.1 (fork lieblingsspeis)
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @link          https://www.foodcoopshop.com
 */
class NewsletterIpRuleService
{

    public const LIST_LABELS = [
        NewsletterIpFilter::LIST_BLOCK => 'Sperrliste',
        NewsletterIpFilter::LIST_ALLOW => 'Ausnahme (erlaubt)',
    ];

    public const NOTE_MAX_LENGTH = 255;

    protected Connection $connection;

    public function __construct()
    {
        /** @var Connection $connection */
        $connection = TableRegistry::getTableLocator()->get('NewsletterSubscribers')->getConnection();
        $this->connection = $connection;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function findAll(?string $list = null): array
    {
        $sql = 'SELECT r.id, r.list, r.cidr, r.ip_version, r.note, r.created, r.modified, r.created_by, r.modified_by,
                    TRIM(CONCAT(IFNULL(c.firstname, \'\'), \' \', IFNULL(c.lastname, \'\'))) AS created_by_name
                FROM ' . NewsletterIpFilter::RULES_TABLE . ' r
                LEFT JOIN fcs_customer c ON c.id_customer = r.created_by';
        $params = [];
        if ($list !== null) {
            $sql .= ' WHERE r.list = ?';
            $params[] = $list;
        }
        $sql .= ' ORDER BY r.list, r.ip_version, r.range_start';
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->connection->execute($sql, $params)->fetchAll('assoc');
        return $rows;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function get(int $id): ?array
    {
        $row = $this->connection->execute(
            'SELECT id, list, cidr, ip_version, note FROM ' . NewsletterIpFilter::RULES_TABLE . ' WHERE id = ?',
            [$id],
        )->fetch('assoc');
        return is_array($row) ? $row : null;
    }

    /**
     * Prüft die Eingabe. Rückgabe: Fehlertexte je Feld (leer = in Ordnung) und der normalisierte Bereich.
     *
     * @return array{errors: array<string, string>, range: array{cidr: string, version: int, start: string, end: string, prefix: int}|null, note: string|null, list: string}
     */
    public function validate(string $list, string $cidrInput, string $note, ?int $ignoreId = null): array
    {
        $errors = [];
        if (!isset(self::LIST_LABELS[$list])) {
            $errors['list'] = 'Bitte Sperrliste oder Ausnahme wählen.';
        }
        $range = IpRange::parseCidr($cidrInput);
        if ($range === null) {
            $errors['cidr'] = 'Bitte einen gültigen Bereich angeben, z. B. 45.14.165.0/24, 2a01:e5c0:9000::/36 oder eine einzelne Adresse.';
        } elseif ($range['version'] === 4 && $range['prefix'] < 8 || $range['version'] === 6 && $range['prefix'] < 16) {
            $errors['cidr'] = 'Dieser Bereich ist zu groß (IPv4 mindestens /8, IPv6 mindestens /16).';
        }
        $note = trim(strip_tags($note));
        if (mb_strlen($note) > self::NOTE_MAX_LENGTH) {
            $errors['note'] = 'Bitte höchstens ' . self::NOTE_MAX_LENGTH . ' Zeichen.';
        }
        if ($range !== null && !isset($errors['list']) && !isset($errors['cidr'])) {
            $existing = $this->connection->execute(
                'SELECT id FROM ' . NewsletterIpFilter::RULES_TABLE . ' WHERE list = ? AND cidr = ? AND id <> ?',
                [$list, $range['cidr'], $ignoreId ?? 0],
            )->fetch('assoc');
            if (is_array($existing)) {
                $errors['cidr'] = 'Der Bereich ' . $range['cidr'] . ' steht schon in der Liste.';
            }
        }
        return ['errors' => $errors, 'range' => $range, 'note' => $note === '' ? null : $note, 'list' => $list];
    }

    /**
     * @return array{errors: array<string, string>, id: int|null, cidr: string|null}
     */
    public function add(string $list, string $cidrInput, string $note, ?int $userId): array
    {
        $checked = $this->validate($list, $cidrInput, $note);
        if ($checked['errors'] !== [] || $checked['range'] === null) {
            return ['errors' => $checked['errors'], 'id' => null, 'cidr' => null];
        }
        $range = $checked['range'];
        $now = DateTime::now()->format('Y-m-d H:i:s');
        $this->connection->execute(
            'INSERT INTO ' . NewsletterIpFilter::RULES_TABLE . '
                (list, cidr, ip_version, range_start, range_end, note, created_by, modified_by, created, modified)
             VALUES (?, ?, ?, UNHEX(?), UNHEX(?), ?, ?, ?, ?, ?)',
            [$list, $range['cidr'], $range['version'], bin2hex($range['start']), bin2hex($range['end']), $checked['note'], $userId, $userId, $now, $now],
        );
        $id = (int)$this->connection->getDriver()->lastInsertId();
        return ['errors' => [], 'id' => $id, 'cidr' => $range['cidr']];
    }

    /**
     * @return array{errors: array<string, string>, cidr: string|null}
     */
    public function update(int $id, string $list, string $cidrInput, string $note, ?int $userId): array
    {
        $checked = $this->validate($list, $cidrInput, $note, $id);
        if ($checked['errors'] !== [] || $checked['range'] === null) {
            return ['errors' => $checked['errors'], 'cidr' => null];
        }
        $range = $checked['range'];
        $this->connection->execute(
            'UPDATE ' . NewsletterIpFilter::RULES_TABLE . '
             SET list = ?, cidr = ?, ip_version = ?, range_start = UNHEX(?), range_end = UNHEX(?), note = ?, modified_by = ?, modified = ?
             WHERE id = ?',
            [$list, $range['cidr'], $range['version'], bin2hex($range['start']), bin2hex($range['end']), $checked['note'], $userId, DateTime::now()->format('Y-m-d H:i:s'), $id],
        );
        return ['errors' => [], 'cidr' => $range['cidr']];
    }

    public function delete(int $id): bool
    {
        return $this->connection->execute('DELETE FROM ' . NewsletterIpFilter::RULES_TABLE . ' WHERE id = ?', [$id])->rowCount() > 0;
    }

    /**
     * Gesperrte Bereiche, in denen die Adressen liegen (für die Markierung in der Abonnent:innen-Liste).
     *
     * @param list<string> $ips
     * @return array<string, string> Adresse => CIDR der Sperre
     */
    public function findBlockedForIps(array $ips): array
    {
        $rules = $this->connection->execute(
            'SELECT cidr, ip_version, HEX(range_start) AS range_start, HEX(range_end) AS range_end FROM '
            . NewsletterIpFilter::RULES_TABLE . ' WHERE list = ? ORDER BY id',
            [NewsletterIpFilter::LIST_BLOCK],
        )->fetchAll('assoc');
        $result = [];
        if ($rules === []) {
            return $result;
        }
        foreach (array_unique($ips) as $ip) {
            $parsed = IpRange::parseIp($ip);
            if ($parsed === null) {
                continue;
            }
            foreach ($rules as $rule) {
                if ((int)$rule['ip_version'] === $parsed['version']
                    && IpRange::contains((string)hex2bin((string)$rule['range_start']), (string)hex2bin((string)$rule['range_end']), $parsed['bin'])) {
                    $result[$ip] = (string)$rule['cidr'];
                    break;
                }
            }
        }
        return $result;
    }

}
