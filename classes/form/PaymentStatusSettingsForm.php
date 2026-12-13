<?php

/**
 * @file plugins/generic/paymentStatus/classes/form/PaymentStatusSettingsForm.php
 *
 * Copyright (c) 2026
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * Per-journal settings form for configuring payment method details and workflow behavior.
 */

namespace APP\plugins\generic\paymentStatus\classes\form;

use APP\core\Application;
use APP\notification\NotificationManager;
use APP\plugins\generic\paymentStatus\classes\PaymentStatusService;
use APP\plugins\generic\paymentStatus\PaymentStatusPlugin;
use PKP\form\Form;
use PKP\form\validation\FormValidatorCSRF;
use PKP\form\validation\FormValidatorCustom;
use PKP\form\validation\FormValidatorPost;
use PKP\notification\Notification;

class PaymentStatusSettingsForm extends Form
{
    public const STRING_FIELDS = [
        'bankAccountName',
        'bankName',
        'bankBranchName',
        'bankAccountNumber',
        'bankSwiftCode',
        'bankAddress',
        'bankCountry',
        'paypalUrl',
        'intlName',
        'intlAddress',
        'intlContactNumber',
        'intlCountry',
        'intlProviders',
        'billingEmail',
    ];

    public function __construct(
        protected PaymentStatusPlugin $plugin,
        protected int $contextId
    ) {
        parent::__construct($plugin->getTemplateResource('settingsForm.tpl'));

        $this->addCheck(new FormValidatorPost($this));
        $this->addCheck(new FormValidatorCSRF($this));
        $this->addCheck(new FormValidatorCustom(
            $this,
            'paypalUrl',
            'optional',
            'plugins.generic.paymentStatus.settings.invalidPaypalUrl',
            function ($value) {
                $value = trim((string) $value);
                if ($value === '') {
                    return true;
                }
                if (!filter_var($value, FILTER_VALIDATE_URL)) {
                    return false;
                }
                $scheme = strtolower((string) parse_url($value, PHP_URL_SCHEME));
                return in_array($scheme, ['http', 'https'], true);
            }
        ));
        $this->addCheck(new FormValidatorCustom(
            $this,
            'billingEmail',
            'optional',
            'plugins.generic.paymentStatus.settings.invalidBillingEmail',
            function ($value) {
                $value = trim((string) $value);
                return $value === '' || filter_var($value, FILTER_VALIDATE_EMAIL) !== false;
            }
        ));
    }

    public function initData(): void
    {
        $methodSettings = PaymentStatusService::getMethodSettings($this->plugin, $this->contextId);
        foreach (self::STRING_FIELDS as $field) {
            $this->setData($field, $methodSettings[$field] ?? '');
        }

        $featureSettings = PaymentStatusService::getFeatureSettings($this->plugin, $this->contextId);
        $this->setData('overdueDays', $featureSettings['overdueDays']);
        $this->setData('enableWaiverRequests', $featureSettings['enableWaiverRequests']);
        $this->setData('allowSubEditorAccess', $featureSettings['allowSubEditorAccess']);
    }

    public function readInputData(): void
    {
        $this->readUserVars(array_merge(self::STRING_FIELDS, [
            'overdueDays',
            'enableWaiverRequests',
            'allowSubEditorAccess',
        ]));
    }

    public function execute(...$functionArgs)
    {
        parent::execute(...$functionArgs);

        foreach (self::STRING_FIELDS as $field) {
            $this->plugin->updateSetting($this->contextId, $field, trim((string) $this->getData($field)), 'string');
        }
        $overdueDays = max(1, min(365, (int) ($this->getData('overdueDays') ?: 14)));
        $this->plugin->updateSetting($this->contextId, 'overdueDays', $overdueDays, 'int');
        $this->plugin->updateSetting($this->contextId, 'enableWaiverRequests', (bool) $this->getData('enableWaiverRequests'), 'bool');
        $this->plugin->updateSetting($this->contextId, 'allowSubEditorAccess', (bool) $this->getData('allowSubEditorAccess'), 'bool');
        $this->plugin->updateSetting($this->contextId, 'settingsConfigured', true, 'bool');

        $request = Application::get()->getRequest();
        if ($user = $request->getUser()) {
            (new NotificationManager())->createTrivialNotification(
                $user->getId(),
                Notification::NOTIFICATION_TYPE_SUCCESS,
                ['contents' => __('common.changesSaved')]
            );
        }
    }
}
