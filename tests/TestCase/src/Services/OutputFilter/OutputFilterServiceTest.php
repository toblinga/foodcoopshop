<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * @since         FoodCoopShop 3.6.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @author        Mario Rothauer <office@foodcoopshop.com>
 * @copyright     Copyright (c) Mario Rothauer, https://www.rothauer-it.com
 * @link          https://www.foodcoopshop.com
 */

use App\Services\OutputFilter\OutputFilterService;
use App\Test\TestCase\AppCakeTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class OutputFilterServiceTest extends AppCakeTestCase
{

    public function testReplaceOnlyChangesVisibleText(): void
    {
        $replacements = ['Mitglied' => 'Kunde'];
        $cases = [
            'plain text' => ['Ein Mitglied', 'Ein Kunde'],
            'text in link keeps href' => ['<a href=/mitglied title=Mitglied>Mitglied</a>', '<a href=/mitglied title=Mitglied>Kunde</a>'],
            'input value stays' => ['<input type=text name=x value=Mitglied /> Mitglied', '<input type=text name=x value=Mitglied /> Kunde'],
            'textarea content stays' => ['<textarea name=t>Mitglied</textarea> Mitglied', '<textarea name=t>Mitglied</textarea> Kunde'],
            'option text is replaced, value stays' => ['<option value=Mitglied>ein Mitglied</option>', '<option value=Mitglied>ein Kunde</option>'],
            'lone angle bracket' => ['a < b Mitglied', 'a < b Kunde'],
        ];
        foreach ($cases as $name => [$input, $expected]) {
            $this->assertSame($expected, OutputFilterService::replace($input, $replacements), $name);
        }
    }

    public function testMemberToCustomerGrammar(): void
    {
        $replacements = include(APP . 'Services' . DS . 'OutputFilter' . DS . 'config' . DS . 'de_DE' . DS . 'memberClientConfig.php');
        $cases = [
            'einem Mitglied' => ['Hilfe für einem Mitglied', 'Hilfe für einem Kunden'],
            'eines Mitglieds' => ['Name eines Mitglieds', 'Name eines Kunden'],
            'des Mitglieds' => ['Daten des Mitglieds', 'Daten des Kunden'],
            'an das Mitglied' => ['Mail an das Mitglied', 'Mail an den Kunden'],
            'Mitgliedsbeitrag bleibt' => ['Der Mitgliedsbeitrag', 'Der Mitgliedsbeitrag'],
        ];
        foreach ($cases as $name => [$input, $expected]) {
            $this->assertSame($expected, OutputFilterService::replace($input, $replacements), $name);
        }
    }

    #[DataProvider('protectEmailAdressesDataProvider')]
    public function testProtectEmailAdresses(string $input, int $count): void
    {
        $result = OutputFilterService::protectEmailAdresses($input);
        preg_match_all('/javascript protected email address/', $result, $matches);
        $this->assertEquals(count($matches[0]), $count);
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function protectEmailAdressesDataProvider(): array
    {
        return [
            'two-equal-emails-separated-with-space' => [
                'test@test.com test@test.online',
                2,
            ],
            'two-different-emails-separated-with-slash' => [
                'test1@test.com/test2@test.com',
                2,
            ],
        ];
    }

}
