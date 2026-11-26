<?php
declare(strict_types=1);

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under The MIT License
 * For full copyright and license information, please see the LICENSE.txt
 * Redistributions of files must retain the above copyright notice.
 *
 * @link          https://www.foodcoopshop.com
 */

use App\Model\Table\CustomerPermissionsTable as P;
use App\Test\Fixture\ProductsFixture;
use App\Test\TestCase\AppCakeTestCase;
use App\Test\TestCase\Traits\AppIntegrationTestTrait;
use Cake\Core\Configure;
use Cake\I18n\Date;

/**
 * PUT /api/v1/pickup-day-comment - comment of a member for a pickup day on which the member has an order.
 */
class ApiOrderCommentTest extends AppCakeTestCase
{
    use AppIntegrationTestTrait;

    private string $token;
    private int $apiUserId;
    private int $memberId;

    public function setUp(): void
    {
        parent::setUp();
        $this->apiUserId = (int) Configure::read('test.superadminId');
        $this->memberId = (int) Configure::read('test.customerId');
        $this->getTableLocator()->get('CustomerPermissions')
            ->setForCustomer($this->apiUserId, [P::API_ORDERS_WRITE, P::API_ORDERS_READ], null);
        $this->token = $this->getTableLocator()->get('ApiTokens')->generate($this->apiUserId, 'test', null);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function call(string $method, string $path, array $body = []): array
    {
        $this->_request = [];
        $this->configRequest([
            'headers' => ['Authorization' => 'Bearer ' . $this->token, 'Content-Type' => 'application/json'],
        ]);
        if ($method === 'PUT') {
            $this->put($path, (string) json_encode($body));
        } else {
            $this->post($path, (string) json_encode($body));
        }
        return (array) json_decode((string) $this->_response->getBody(), true);
    }

    private function nextFriday(): string
    {
        return (new Date())->modify('next friday')->format('Y-m-d');
    }

    private function placeOrderFor(string $day): void
    {
        $this->call('POST', '/api/v1/orders', [
            'customer_id' => $this->memberId, 'pickup_day' => $day,
            'items' => [['product_id' => ProductsFixture::ID_ARTICHOKE, 'amount' => 1]],
        ]);
        $this->assertResponseCode(201);
    }

    private function savedComment(string $day): ?string
    {
        $row = $this->getTableLocator()->get('PickupDays')->find('all', conditions: [
            'customer_id' => $this->memberId, 'pickup_day' => $day,
        ])->first();
        return $row === null ? null : (string) $row->comment;
    }

    public function testNeedsOrdersWritePermission(): void
    {
        $this->getTableLocator()->get('CustomerPermissions')->setForCustomer($this->apiUserId, [P::API_ORDERS_READ], null);
        $this->call('PUT', '/api/v1/pickup-day-comment', []);
        $this->assertResponseCode(403);
    }

    public function testRefusedWhileOrderCommentsAreSwitchedOff(): void
    {
        Configure::write('appDb.FCS_ORDER_COMMENT_ENABLED', false);
        $result = $this->call('PUT', '/api/v1/pickup-day-comment', [
            'customer_id' => $this->memberId, 'pickup_day' => $this->nextFriday(), 'comment' => 'x',
        ]);
        $this->assertResponseCode(409);
        $this->assertStringContainsString('switched off', (string) json_encode($result));
    }

    public function testValidationAndNeedsAnOrderOnThatDay(): void
    {
        $friday = $this->nextFriday();
        $this->call('PUT', '/api/v1/pickup-day-comment', ['customer_id' => $this->memberId, 'pickup_day' => $friday]);
        $this->assertResponseCode(422); // kein comment
        $this->call('PUT', '/api/v1/pickup-day-comment', [
            'customer_id' => $this->memberId, 'pickup_day' => $friday, 'comment' => str_repeat('a', 501),
        ]);
        $this->assertResponseCode(422);
        $this->call('PUT', '/api/v1/pickup-day-comment', [
            'customer_id' => $this->memberId, 'pickup_day' => '2001-01-05', 'comment' => 'x',
        ]);
        $this->assertResponseCode(422); // Vergangenheit
        $this->call('PUT', '/api/v1/pickup-day-comment', [
            'customer_id' => $this->memberId, 'pickup_day' => (new Date())->modify('+100 days')->format('Y-m-d'), 'comment' => 'x',
        ]);
        $this->assertResponseCode(404); // kein Auftrag an diesem Tag
    }

    public function testSavesCommentDryRunChangesNothingAndEmptyTextClears(): void
    {
        $friday = $this->nextFriday();
        $this->placeOrderFor($friday);

        $preview = $this->call('PUT', '/api/v1/pickup-day-comment?dry_run=1', [
            'customer_id' => $this->memberId, 'pickup_day' => $friday, 'comment' => 'Bitte Tasche mitbringen',
        ]);
        $this->assertResponseOk();
        $this->assertTrue($preview['dry_run']);
        $this->assertNull($this->savedComment($friday)); // Probelauf speichert nichts

        $saved = $this->call('PUT', '/api/v1/pickup-day-comment', [
            'customer_id' => $this->memberId, 'pickup_day' => $friday,
            'comment' => 'Bitte <b>Tasche</b> mitbringen<script>alert(1)</script>',
        ]);
        $this->assertResponseOk();
        $this->assertFalse($saved['dry_run']);
        $this->assertStringNotContainsString('<script', $saved['comment']); // HTML außer fett wird entfernt
        $this->assertStringContainsString('<b>Tasche</b>', $saved['comment']);
        $this->assertSame($saved['comment'], $this->savedComment($friday));

        $cleared = $this->call('PUT', '/api/v1/pickup-day-comment', [
            'customer_id' => $this->memberId, 'pickup_day' => $friday, 'comment' => '',
        ]);
        $this->assertResponseOk();
        $this->assertSame($saved['comment'], $cleared['previous_comment']);
        $this->assertSame('', $this->savedComment($friday));
    }
}
