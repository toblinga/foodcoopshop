<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\Core\Configure;
use App\Model\Traits\MultipleEmailsRuleTrait;
use App\Model\Traits\NoDeliveryDaysOrdersExistTrait;
use App\Model\Traits\ProductCacheClearAfterSaveAndDeleteTrait;
use Cake\Validation\Validator;
use App\Model\Traits\NumberRangeValidatorTrait;
use Cake\ORM\Query\SelectQuery;
use Cake\Event\EventInterface;
use ArrayObject;
use App\Controller\Component\StringComponent;
use Cake\Routing\Router;
use App\Services\PickupDayExceptionService;
use App\Services\MailTransportService;
use App\Services\DataRetention\DbBackupRetentionService;
use App\Services\DataRetention\InactiveCustomerService;
use App\Services\DataRetention\LogFileRetentionService;
use App\Services\Newsletter\NewsletterSubscriberService;

/**
 * FoodCoopShop - The open source software for your foodcoop
 *
 * Licensed under the GNU Affero General Public License version 3
 * For full copyright and license information, please see LICENSE
 * Redistributions of files must retain the above copyright notice.
 *
 * @since         FoodCoopShop 1.0.0
 * @license       https://opensource.org/licenses/AGPL-3.0
 * @author        Mario Rothauer <office@foodcoopshop.com>
 * @copyright     Copyright (c) Mario Rothauer, https://www.rothauer-it.com
 * @link          https://www.foodcoopshop.com
 *
 * @extends \App\Model\Table\AppTable<\App\Model\Entity\Configuration>
 */
class ConfigurationsTable extends AppTable
{

    use NumberRangeValidatorTrait;
    use MultipleEmailsRuleTrait;
    use NoDeliveryDaysOrdersExistTrait;
    use ProductCacheClearAfterSaveAndDeleteTrait;

    public function initialize(array $config): void
    {
        $this->setTable('configuration');
        parent::initialize($config);
        $this->setPrimaryKey('name');
    }

    /**
     * @param EventInterface<\App\Model\Table\ConfigurationsTable> $event
     * @param ArrayObject<string, mixed> $data
     * @param ArrayObject<string, mixed> $options
     */
    public function beforeMarshal(EventInterface $event, ArrayObject $data, ArrayObject $options): void
    {
        $request = Router::getRequest();
        $configurationName = $request?->getParam('pass')[0] ?? '';
        if (in_array($configurationName , ['FCS_REGISTRATION_NOTIFICATION_EMAILS', 'FCS_ACCOUNTING_EMAIL', 'FCS_BACKUP_EMAIL_ADDRESS_BCC',])) {
            $data['value'] = StringComponent::removeWhitespace($data['value']);
        }
    }

    public function getVersion(): string
    {
        $versionFileWithPath = ROOT . DS . 'VERSION.txt';
        if (!file_exists($versionFileWithPath)) {
            throw new \Exception('version file not found: ' . $versionFileWithPath);
        }
        $file = fopen($versionFileWithPath, "r");
        $version = fgets($file);
        return $version;
    }

    public function validationFcsFacebookUrl(Validator $validator): Validator
    {
        $validator->allowEmptyString('value');
        $validator->urlWithProtocol('value', __('Please_enter_a_valid_internet_address.'));
        return $validator;
    }

    public function validationFcsInstagramUrl(Validator $validator): Validator
    {
        $validator->allowEmptyString('value');
        $validator->urlWithProtocol('value', __('Please_enter_a_valid_internet_address.'));
        return $validator;
    }

    public function validationFcsAppEmail(Validator $validator): Validator
    {
        $validator->notEmptyString('value', __('Please_enter_an_email_address.'));
        $validator->email('value', true, __('The_email_address_is_not_valid.'));
        return $validator;
    }

    public function validationFcsAccountingEmail(Validator $validator): Validator
    {
        $validator->notEmptyString('value', __('Please_enter_an_email_address.'));
        $validator->add('value', 'multipleEmails', [
            'rule' => 'ruleMultipleEmails',
            'provider' => 'table',
            'message' => __('At_least_one_email_is_not_valid._Please_separate_multiple_with_comma.')
        ]);
        return $validator;
    }

    public function validationFcsRegistrationNotificationEmails(Validator $validator): Validator
    {
        $validator->allowEmptyString('value');
        $validator->add('value', 'multipleEmails', [
            'rule' => 'ruleMultipleEmails',
            'provider' => 'table',
            'message' => __('At_least_one_email_is_not_valid._Please_separate_multiple_with_comma.')
        ]);
        return $validator;
    }

    public function validationFcsBackupEmailAddressBcc(Validator $validator): Validator
    {
        $validator->allowEmptyString('value');
        $validator->add('value', 'multipleEmails', [
            'rule' => 'ruleMultipleEmails',
            'provider' => 'table',
            'message' => __('At_least_one_email_is_not_valid._Please_separate_multiple_with_comma.')
        ]);
        return $validator;
    }

    public function validationFcsMinimalCreditBalance(Validator $validator): Validator
    {
        $validator->numeric('value', __('Decimals_are_not_allowed.'));
        $validator = $this->getNumberRangeValidator($validator, 'value', -1000, 1000);
        return $validator;
    }

    public function validationFcsCheckCreditBalanceLimit(Validator $validator): Validator
    {
        $validator->numeric('value', __('Decimals_are_not_allowed.'));
        $validator = $this->getNumberRangeValidator($validator, 'value', -100, 500);
        return $validator;
    }

    public function validationFcsNoDeliveryDaysGlobal(Validator $validator): Validator
    {
        $validator->allowEmptyString('value');
        $validator->add('value', 'noDeliveryDaysOrdersExist', [
            'provider' => 'table',
            'rule' => 'noDeliveryDaysOrdersExist'
        ]);
        return $validator;
    }

    public function validationFcsPickupDayExceptions(Validator $validator): Validator
    {
        $validator->allowEmptyString('value');
        $validator->add('value', 'pickupDayExceptions', [
            'rule' => fn($value) => implode('<br />', (new PickupDayExceptionService())->validate((string) $value)) ?: true,
        ]);
        return $validator;
    }

    public function validationFcsNewsletterEnabled(Validator $validator): Validator
    {
        return $this->getNumberRangeValidator($validator, 'value', 0, 1);
    }

    public function validationFcsMailTransport(Validator $validator): Validator
    {
        $validator->inList('value', [MailTransportService::MODE_OWN_SMTP, MailTransportService::MODE_RELAY, MailTransportService::MODE_SES], __('Please_choose_one_of_the_available_options.'));
        return $validator;
    }

    public function validationFcsSesRegion(Validator $validator): Validator
    {
        $validator->allowEmptyString('value');
        $validator->regex('value', '/^[a-z]{2}(-[a-z]+)+-\d$/', __('Please_enter_a_valid_aws_region,_e.g._eu-central-1.'));
        return $validator;
    }

    public function validationFcsSesSmtpHost(Validator $validator): Validator
    {
        $validator->allowEmptyString('value');
        $validator->maxLength('value', 255);
        $validator->regex('value', '/^[a-zA-Z0-9.-]+$/', __('Please_enter_a_valid_host_name_without_protocol.'));
        return $validator;
    }

    public function validationFcsSesSmtpPort(Validator $validator): Validator
    {
        $validator->numeric('value', __('Decimals_are_not_allowed.'));
        return $this->getNumberRangeValidator($validator, 'value', 1, 65535);
    }

    public function validationFcsSesTls(Validator $validator): Validator
    {
        $validator->inList('value', [MailTransportService::SES_TLS_TLS, MailTransportService::SES_TLS_SSL, MailTransportService::SES_TLS_NONE], __('Please_choose_one_of_the_available_options.'));
        return $validator;
    }

    public function validationFcsSesSmtpUsername(Validator $validator): Validator
    {
        $validator->allowEmptyString('value');
        $validator->maxLength('value', 255);
        return $validator;
    }

    public function validationFcsSesSmtpPassword(Validator $validator): Validator
    {
        $validator->allowEmptyString('value');
        $validator->maxLength('value', 255);
        return $validator;
    }

    public function validationFcsMailMaxPerMinute(Validator $validator): Validator
    {
        $validator->numeric('value', __('Decimals_are_not_allowed.'));
        return $this->getNumberRangeValidator($validator, 'value', 0, 10000);
    }

    public function validationFcsMailLogRetentionHours(Validator $validator): Validator
    {
        $validator->integer('value', __('Decimals_are_not_allowed.'));
        return $this->getNumberRangeValidator($validator, 'value', 0, \App\Model\Table\MailLogsTable::MAX_RETENTION_HOURS);
    }

    public function validationFcsSesFeedbackRetentionDays(Validator $validator): Validator
    {
        $validator->integer('value', __('Decimals_are_not_allowed.'));
        return $this->getNumberRangeValidator($validator, 'value', \App\Model\Table\SesEventsTable::MIN_FEEDBACK_RETENTION_DAYS, \App\Model\Table\SesEventsTable::MAX_FEEDBACK_RETENTION_DAYS);
    }

    public function validationFcsInactiveCustomerDeletionEnabled(Validator $validator): Validator
    {
        return $this->getNumberRangeValidator($validator, 'value', 0, 1);
    }

    public function validationFcsInactiveCustomerAfterMonths(Validator $validator): Validator
    {
        $validator->integer('value', __('Decimals_are_not_allowed.'));
        return $this->getNumberRangeValidator($validator, 'value', InactiveCustomerService::MIN_AFTER_MONTHS, InactiveCustomerService::MAX_AFTER_MONTHS);
    }

    public function validationFcsInactiveCustomerNoticeDays(Validator $validator): Validator
    {
        $validator->integer('value', __('Decimals_are_not_allowed.'));
        return $this->getNumberRangeValidator($validator, 'value', InactiveCustomerService::MIN_NOTICE_DAYS, InactiveCustomerService::MAX_NOTICE_DAYS);
    }

    public function validationFcsInactiveCustomerMaxPerRun(Validator $validator): Validator
    {
        $validator->integer('value', __('Decimals_are_not_allowed.'));
        return $this->getNumberRangeValidator($validator, 'value', InactiveCustomerService::MIN_MAX_PER_RUN, InactiveCustomerService::MAX_MAX_PER_RUN);
    }

    public function validationFcsNewsletterPendingRetentionDays(Validator $validator): Validator
    {
        $validator->integer('value', __('Decimals_are_not_allowed.'));
        return $this->getNumberRangeValidator($validator, 'value', NewsletterSubscriberService::CONFIRMATION_VALID_DAYS, NewsletterSubscriberService::MAX_PENDING_RETENTION_DAYS);
    }

    public function validationFcsNewsletterDeliveryStatusRetentionMonths(Validator $validator): Validator
    {
        $validator->integer('value', __('Decimals_are_not_allowed.'));
        return $this->getNumberRangeValidator($validator, 'value', NewsletterCampaignRecipientsTable::MIN_RETENTION_MONTHS, NewsletterCampaignRecipientsTable::MAX_RETENTION_MONTHS);
    }

    public function validationFcsLogFilesRetentionDays(Validator $validator): Validator
    {
        $validator->integer('value', __('Decimals_are_not_allowed.'));
        return $this->getNumberRangeValidator($validator, 'value', 0, LogFileRetentionService::MAX_RETENTION_DAYS);
    }

    public function validationFcsDbBackupRetentionDays(Validator $validator): Validator
    {
        $validator->integer('value', __('Decimals_are_not_allowed.'));
        return $this->getNumberRangeValidator($validator, 'value', 0, DbBackupRetentionService::MAX_RETENTION_DAYS);
    }

    public function validationFcsActionLogRetentionMonths(Validator $validator): Validator
    {
        $validator->integer('value', __('Decimals_are_not_allowed.'));
        return $this->getNumberRangeValidator($validator, 'value', 0, ActionLogsTable::MAX_RETENTION_MONTHS);
    }

    public function validationFcsNewsletterSendsPerMinute(Validator $validator): Validator
    {
        $validator->numeric('value', __('Decimals_are_not_allowed.'));
        return $this->getNumberRangeValidator($validator, 'value', 1, 1000);
    }

    /**
     * Warnung und Stopp sind ganze Zahlen >= 0; Stopp darf nicht kleiner als die Warnung sein.
     * Der jeweils andere Wert wird aus der Datenbank gelesen (eine Zeile wird einzeln gespeichert).
     */
    public function validationFcsNewsletterSizeWarningKb(Validator $validator): Validator
    {
        $validator->integer('value', __('Decimals_are_not_allowed.'));
        $validator = $this->getNumberRangeValidator($validator, 'value', 0, 100000);
        $validator->add('value', 'notAboveStop', [
            'rule' => fn($value) => (int)$value <= $this->getStoredSizeValue('FCS_NEWSLETTER_SIZE_STOP_KB', 100000),
            'message' => __('The_size_warning_must_not_be_above_the_stop_limit.'),
        ]);
        return $validator;
    }

    public function validationFcsNewsletterSizeStopKb(Validator $validator): Validator
    {
        $validator->integer('value', __('Decimals_are_not_allowed.'));
        $validator = $this->getNumberRangeValidator($validator, 'value', 0, 100000);
        $validator->add('value', 'notBelowWarning', [
            'rule' => fn($value) => (int)$value >= $this->getStoredSizeValue('FCS_NEWSLETTER_SIZE_WARNING_KB', 0),
            'message' => __('The_stop_limit_must_not_be_below_the_size_warning.'),
        ]);
        return $validator;
    }

    private function getStoredSizeValue(string $name, int $default): int
    {
        $row = $this->find()->select(['value'])->where(['name' => $name])->disableHydration()->first();
        return is_array($row) && is_numeric($row['value']) ? (int)$row['value'] : $default;
    }

    public function validationFcsNewsletterSenderEmail(Validator $validator): Validator
    {
        $validator->allowEmptyString('value');
        $validator->email('value', false, __('The_email_address_is_not_valid.'));
        return $validator;
    }

    public function validationFcsNewsletterSenderName(Validator $validator): Validator
    {
        $validator->allowEmptyString('value');
        $validator->maxLength('value', 255);
        return $validator;
    }

    public function validationFcsNewsletterConsentText(Validator $validator): Validator
    {
        $validator->notEmptyString('value');
        return $validator;
    }

    public function validationFcsProductRecommendationEnabled(Validator $validator): Validator
    {
        return $this->getNumberRangeValidator($validator, 'value', 0, 1);
    }

    public function validationFcsProductRecommendationCopurchaseMonths(Validator $validator): Validator
    {
        $validator->integer('value', __('Decimals_are_not_allowed.'));
        return $this->getNumberRangeValidator($validator, 'value', 1, 24);
    }

    public function validationFcsProductRecommendationPopularWeeks(Validator $validator): Validator
    {
        $validator->integer('value', __('Decimals_are_not_allowed.'));
        return $this->getNumberRangeValidator($validator, 'value', 1, 52);
    }

    public function validationFcsProductRecommendationMinCustomers(Validator $validator): Validator
    {
        $validator->integer('value', __('Decimals_are_not_allowed.'));
        return $this->getNumberRangeValidator($validator, 'value', 1, 1000);
    }

    public function validationFcsProductRecommendationMinSuggestions(Validator $validator): Validator
    {
        $validator->integer('value', __('Decimals_are_not_allowed.'));
        return $this->getNumberRangeValidator($validator, 'value', 1, \App\Services\ProductRecommendation\ProductRecommendationService::MAX_SUGGESTIONS);
    }

    public function validationFcsShowProductsForGuests(Validator $validator): Validator
    {
        return $this->getNumberRangeValidator($validator, 'value', 0, 1);
    }

    public function validationFcsSaveStorageLocationForProducts(Validator $validator): Validator
    {
        return $this->getNumberRangeValidator($validator, 'value', 0, 1);
    }

    public function validationFcsUserFeedbackEnabled(Validator $validator): Validator
    {
        return $this->getNumberRangeValidator($validator, 'value', 0, 1);
    }

    public function validationFcsShowProductPriceForGuests(Validator $validator): Validator
    {
        return $this->getNumberRangeValidator($validator, 'value', 0, 1);
    }

    public function validationFcsDefaultNewMemberActive(Validator $validator): Validator
    {
        return $this->getNumberRangeValidator($validator, 'value', 0, 1);
    }

    public function validationFcsShowFoodcoopshopBacklink(Validator $validator): Validator
    {
        return $this->getNumberRangeValidator($validator, 'value', 0, 1);
    }

    public function validationFcsFeedbackToProductsEnabled(Validator $validator): Validator
    {
        return $this->getNumberRangeValidator($validator, 'value', 0, 1);
    }

    public function validationFcsFeedbackToProductsRecipient(Validator $validator): Validator
    {
        $validator->inList('value', ['manufacturer', 'shop']);
        return $validator;
    }

    public function validationFcsOrderCommentEnabled(Validator $validator): Validator
    {
        return $this->getNumberRangeValidator($validator, 'value', 0, 1);
    }

    public function validationFcsAllowOrdersForDeliveryRhythmOneOrTwoWeeksOnlyInWeekBeforeDelivery(Validator $validator): Validator
    {
        return $this->getNumberRangeValidator($validator, 'value', 0, 1);
    }

    public function validationFcsProductAvailabilityLow(Validator $validator): Validator
    {
        $validator->numeric('value', __('Decimals_are_not_allowed.'));
        return $this->getNumberRangeValidator($validator, 'value', 0, 50);
    }

    public function validationFcsDaysShowProductAsNew(Validator $validator): Validator
    {
        $validator->numeric('value', __('Decimals_are_not_allowed.'));
        return $this->getNumberRangeValidator($validator, 'value', 0, 60);
    }

    public function validationFcsCashlessPaymentAddType(Validator $validator): Validator
    {
        $values = array_keys(Configure::read('app.configurationHelper')->getCashlessPaymentAddTypeOptions());
        return $validator->inList('value', $values, __('The_following_values_are_valid:') . ' ' . implode(', ', $values));
    }

    public function validationFcsFontHeaderPromoTitle(Validator $validator): Validator
    {
        $values = array_keys(Configure::read('app.configurationHelper')->getFontDropdownOptions());
        return $validator->inList('value', $values, __('The_following_values_are_valid:') . ' ' . implode(', ', $values));
    }

    public function validationFcsFontBlockHeading(Validator $validator): Validator
    {
        $values = array_keys(Configure::read('app.configurationHelper')->getFontDropdownOptions());
        return $validator->inList('value', $values, __('The_following_values_are_valid:') . ' ' . implode(', ', $values));
    }

    public function validationFcsAppName(Validator $validator): Validator
    {
        $validator->notEmptyString('value', __('Please_enter_the_name_of_the_foodcoop.'));
        $validator = $this->getLengthBetweenValidator($validator, 'value', 5, 255);
        return $validator;
    }

    private function getLengthBetweenValidator(Validator $validator, string $field, int $min, int $max): Validator
    {
        $message = __('The_amount_of_characters_needs_to_be_between_{0}_and_{1}.', [$min, $max]);
        $validator->lengthBetween($field, [$min, $max], $message);
        return $validator;
    }

    /**
     * @param array<int|string, mixed> $customConditions
     * @return SelectQuery<\App\Model\Entity\Configuration>
     */
    public function getConfigurations(array $customConditions = []): SelectQuery
    {
        $conditions = array_merge([
            $this->aliasField('active') => APP_ON,
        ], $customConditions);

        $configurations = $this->find('all',
            conditions: $conditions,
            order: [
                $this->aliasField('position') => 'ASC',
            ],
        );
        /** @var SelectQuery<\App\Model\Entity\Configuration> $configurations */
        return $configurations;
    }

    public function loadConfigurations(): void
    {
        $configurations = $this->getConfigurations();
        foreach ($configurations as $configuration) {
            Configure::write('appDb.' . $configuration->name, $configuration->value);
        }
    }
}
