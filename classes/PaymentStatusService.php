<?php

/**
 * @file plugins/generic/paymentStatus/classes/PaymentStatusService.php
 *
 * Copyright (c) 2026
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * Shared service for resolving payment records, analytics, proof storage & review,
 * manager payment reconciliation, waivers, and per-journal settings.
 */

namespace APP\plugins\generic\paymentStatus\classes;

use APP\core\Application;
use APP\payment\ojs\OJSPaymentManager;
use APP\plugins\generic\paymentStatus\PaymentStatusPlugin;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PKP\config\Config;
use PKP\context\Context;
use PKP\core\PKPString;
use PKP\db\DAORegistry;
use PKP\facades\Locale;
use PKP\payment\PaymentManager;
use PKP\payment\QueuedPayment;
use PKP\security\Role;

class PaymentStatusService
{
    public const PROOF_SETTING_PREFIX = 'paymentStatusProof_';
    public const PROOF_STATUS_PENDING = 'pending_review';
    public const PROOF_STATUS_VERIFIED = 'verified';
    public const PROOF_STATUS_REJECTED = 'rejected';

    /**
     * Supported submission-scoped fee types mapped to waiver setting suffix and locale key.
     *
     * @return array<int, array{waiverIndex:int, labelKey:string}>
     */
    public static function getFeeTypes(): array
    {
        return [
            OJSPaymentManager::PAYMENT_TYPE_SUBMISSION => [
                'waiverIndex' => 1,
                'labelKey' => 'plugins.generic.paymentStatus.feeType.submission',
            ],
            PaymentManager::PAYMENT_TYPE_PUBLICATION => [
                'waiverIndex' => 2,
                'labelKey' => 'plugins.generic.paymentStatus.feeType.publication',
            ],
            OJSPaymentManager::PAYMENT_TYPE_FASTTRACK => [
                'waiverIndex' => 3,
                'labelKey' => 'plugins.generic.paymentStatus.feeType.fastTrack',
            ],
        ];
    }

    /**
     * Default payment method settings used when a journal has not saved custom plugin settings.
     *
     * @return array<string, string>
     */
    public static function getDefaultMethodSettings(): array
    {
        return [
            'bankAccountName' => 'Shubash Kumar Biswas',
            'bankName' => 'Dutch-Bangla Bank Plc',
            'bankBranchName' => 'Jhenaidah Branch',
            'bankAccountNumber' => '2281510209229',
            'bankSwiftCode' => 'DBBLBDDH',
            'bankAddress' => 'M. N. Super Market, House No-19, Road No-02, Sher-e-Bangla Road, Jhenaidah Sadar, Bangladesh',
            'bankCountry' => 'Bangladesh',
            'paypalUrl' => 'https://www.paypal.com/ncp/payment/ERAPSAJHXJU5U',
            'intlName' => 'Shubash Kumar Biswas',
            'intlAddress' => 'Nosti, Shoshtar Bazar, Maheshpur, Jhenaidah - 7340',
            'intlContactNumber' => '+8801308058580',
            'intlCountry' => 'Bangladesh',
            'intlProviders' => 'Western Union, MoneyGram, Ria',
            'billingEmail' => '',
        ];
    }

    /**
     * Retrieve payment method settings for a journal.
     *
     * @return array<string, string>
     */
    public static function getMethodSettings(PaymentStatusPlugin $plugin, int $contextId): array
    {
        $defaults = self::getDefaultMethodSettings();
        $configured = $plugin->getSetting($contextId, 'settingsConfigured');
        $result = [];

        foreach ($defaults as $key => $defaultValue) {
            $value = $plugin->getSetting($contextId, $key);
            if ($configured) {
                $result[$key] = trim((string) ($value ?? ''));
            } else {
                $result[$key] = ($value !== null && $value !== '') ? trim((string) $value) : $defaultValue;
            }
        }

        return $result;
    }

    /**
     * Return configured dynamic payment method cards for the journal.
     * Falls back to migrating legacy methodSettings when custom methods have not been saved yet.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function getPaymentMethods(PaymentStatusPlugin $plugin, int $contextId): array
    {
        $raw = $plugin->getSetting($contextId, 'paymentMethods');
        if ($raw !== null && $raw !== '') {
            $decoded = is_string($raw) ? json_decode($raw, true) : $raw;
            if (is_array($decoded)) {
                $clean = [];
                foreach ($decoded as $item) {
                    if (is_array($item)) {
                        $normalized = self::sanitizePaymentMethod($item);
                        if ($normalized['title'] !== '') {
                            $clean[] = $normalized;
                        }
                    }
                }
                return array_values($clean);
            }
        }

        return self::buildLegacyPaymentMethods(self::getMethodSettings($plugin, $contextId));
    }

    /**
     * Save (create or update) a payment method card for the journal.
     *
     * @param array<string, mixed> $input
     * @return array<int, array<string, mixed>>
     */
    public static function savePaymentMethod(PaymentStatusPlugin $plugin, int $contextId, array $input): array
    {
        $methods = self::getPaymentMethods($plugin, $contextId);
        $method = self::sanitizePaymentMethod($input);
        $isNew = $method['id'] === '';
        if ($isNew) {
            $method['id'] = 'pm_' . bin2hex(random_bytes(5));
        }

        $replaced = false;
        if (!$isNew) {
            foreach ($methods as $idx => $existing) {
                if (($existing['id'] ?? '') === $method['id']) {
                    $methods[$idx] = $method;
                    $replaced = true;
                    break;
                }
            }
        }

        if (!$replaced) {
            $methods[] = $method;
        }

        $methods = array_values($methods);
        $plugin->updateSetting($contextId, 'paymentMethods', json_encode($methods, JSON_UNESCAPED_UNICODE), 'string');
        return $methods;
    }

    /**
     * Delete a payment method card by ID for the journal.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function deletePaymentMethod(PaymentStatusPlugin $plugin, int $contextId, string $id): array
    {
        $methods = array_values(array_filter(
            self::getPaymentMethods($plugin, $contextId),
            fn (array $m) => ($m['id'] ?? '') !== $id
        ));
        $plugin->updateSetting($contextId, 'paymentMethods', json_encode($methods, JSON_UNESCAPED_UNICODE), 'string');
        return $methods;
    }

    /**
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    public static function sanitizePaymentMethod(array $raw): array
    {
        $allowedTypes = ['bank', 'online', 'international', 'custom'];
        $type = (string) ($raw['type'] ?? 'custom');
        if (!in_array($type, $allowedTypes, true)) {
            $type = 'custom';
        }

        $id = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($raw['id'] ?? ''));
        $title = mb_substr(trim((string) ($raw['title'] ?? '')), 0, 120);
        $subtitle = mb_substr(trim((string) ($raw['subtitle'] ?? '')), 0, 500);
        $badge = mb_substr(trim((string) ($raw['badge'] ?? '')), 0, 120);
        $actionUrl = trim((string) ($raw['actionUrl'] ?? ''));
        $actionLabel = mb_substr(trim((string) ($raw['actionLabel'] ?? '')), 0, 80);

        $fields = [];
        foreach ((array) ($raw['fields'] ?? []) as $field) {
            if (!is_array($field)) {
                continue;
            }
            $label = mb_substr(trim((string) ($field['label'] ?? '')), 0, 80);
            $value = mb_substr(trim((string) ($field['value'] ?? '')), 0, 500);
            if ($label === '' || $value === '') {
                continue;
            }
            $fields[] = [
                'label' => $label,
                'value' => $value,
                'copyable' => !empty($field['copyable']),
                'mono' => !empty($field['mono']),
            ];
            if (count($fields) >= 20) {
                break;
            }
        }

        return [
            'id' => $id,
            'type' => $type,
            'title' => $title,
            'subtitle' => $subtitle,
            'badge' => $badge,
            'actionUrl' => $actionUrl,
            'actionLabel' => $actionLabel,
            'fields' => $fields,
        ];
    }

    /**
     * Convert legacy key/value method settings into structured payment method cards.
     *
     * @param array<string, string> $ms
     * @return array<int, array<string, mixed>>
     */
    protected static function buildLegacyPaymentMethods(array $ms): array
    {
        $methods = [];

        $bankDefs = [
            ['k' => 'bankAccountName', 'labelKey' => 'plugins.generic.paymentStatus.accountName', 'copyable' => true, 'mono' => false],
            ['k' => 'bankName', 'labelKey' => 'plugins.generic.paymentStatus.bankName', 'copyable' => false, 'mono' => false],
            ['k' => 'bankBranchName', 'labelKey' => 'plugins.generic.paymentStatus.branchName', 'copyable' => false, 'mono' => false],
            ['k' => 'bankAccountNumber', 'labelKey' => 'plugins.generic.paymentStatus.accountNumber', 'copyable' => true, 'mono' => true],
            ['k' => 'bankSwiftCode', 'labelKey' => 'plugins.generic.paymentStatus.swiftCode', 'copyable' => true, 'mono' => true],
            ['k' => 'bankAddress', 'labelKey' => 'plugins.generic.paymentStatus.address', 'copyable' => false, 'mono' => false],
            ['k' => 'bankCountry', 'labelKey' => 'plugins.generic.paymentStatus.country', 'copyable' => false, 'mono' => false],
        ];
        $bankFields = [];
        foreach ($bankDefs as $def) {
            if (!empty($ms[$def['k']])) {
                $bankFields[] = [
                    'label' => __($def['labelKey']),
                    'value' => $ms[$def['k']],
                    'copyable' => $def['copyable'],
                    'mono' => $def['mono'],
                ];
            }
        }
        if ($bankFields) {
            $methods[] = [
                'id' => 'default-bank',
                'type' => 'bank',
                'title' => __('plugins.generic.paymentStatus.bankTransfer'),
                'subtitle' => __('plugins.generic.paymentStatus.bankTransferDetails'),
                'badge' => '',
                'actionUrl' => '',
                'actionLabel' => '',
                'fields' => $bankFields,
            ];
        }

        if (!empty($ms['paypalUrl'])) {
            $methods[] = [
                'id' => 'default-online',
                'type' => 'online',
                'title' => __('plugins.generic.paymentStatus.onlinePayment'),
                'subtitle' => __('plugins.generic.paymentStatus.onlinePaymentDetails'),
                'badge' => 'PayPal',
                'actionUrl' => $ms['paypalUrl'],
                'actionLabel' => __('plugins.generic.paymentStatus.openPayPal'),
                'fields' => [],
            ];
        }

        $intlDefs = [
            ['k' => 'intlName', 'labelKey' => 'plugins.generic.paymentStatus.name', 'copyable' => true, 'mono' => false],
            ['k' => 'intlAddress', 'labelKey' => 'plugins.generic.paymentStatus.address', 'copyable' => false, 'mono' => false],
            ['k' => 'intlContactNumber', 'labelKey' => 'plugins.generic.paymentStatus.contactNumber', 'copyable' => true, 'mono' => true],
            ['k' => 'intlCountry', 'labelKey' => 'plugins.generic.paymentStatus.country', 'copyable' => false, 'mono' => false],
        ];
        $intlFields = [];
        foreach ($intlDefs as $def) {
            if (!empty($ms[$def['k']])) {
                $intlFields[] = [
                    'label' => __($def['labelKey']),
                    'value' => $ms[$def['k']],
                    'copyable' => $def['copyable'],
                    'mono' => $def['mono'],
                ];
            }
        }
        if ($intlFields) {
            $methods[] = [
                'id' => 'default-international',
                'type' => 'international',
                'title' => __('plugins.generic.paymentStatus.internationalTransfer'),
                'subtitle' => __('plugins.generic.paymentStatus.internationalTransferDetails'),
                'badge' => !empty($ms['intlProviders']) ? $ms['intlProviders'] : __('plugins.generic.paymentStatus.internationalProviders'),
                'actionUrl' => '',
                'actionLabel' => '',
                'fields' => $intlFields,
            ];
        }

        return $methods;
    }

    /**
     * Retrieve workflow & feature behavior settings for a journal.
     *
     * @return array{overdueDays:int, enableWaiverRequests:bool, allowSubEditorAccess:bool}
     */
    public static function getFeatureSettings(PaymentStatusPlugin $plugin, int $contextId): array
    {
        $overdueDays = $plugin->getSetting($contextId, 'overdueDays');
        $enableWaiver = $plugin->getSetting($contextId, 'enableWaiverRequests');
        $allowSubEditor = $plugin->getSetting($contextId, 'allowSubEditorAccess');

        return [
            'overdueDays' => ($overdueDays !== null && (int) $overdueDays > 0) ? (int) $overdueDays : 14,
            'enableWaiverRequests' => $enableWaiver === null ? true : (bool) $enableWaiver,
            'allowSubEditorAccess' => (bool) $allowSubEditor,
        ];
    }

    /**
     * Count pending fees for the logged-in user's author submissions (matches table precedence).
     */
    public function getPendingCountForUser(Context $context, int $userId): int
    {
        $contextId = (int) $context->getId();
        $submissionIds = $this->getAuthorSubmissionIds($contextId, $userId);
        if (!$submissionIds) {
            return 0;
        }

        $completedMap = $this->loadCompletedPaymentMap($contextId, $submissionIds);
        $waivedMap = $this->loadWaivedFeeMap($contextId, $submissionIds);
        $queuedMap = $this->loadQueuedPaymentMap($contextId, $submissionIds);

        $count = 0;
        $feeTypes = self::getFeeTypes();
        foreach ($submissionIds as $subId) {
            foreach ($feeTypes as $feeTypeId => $meta) {
                $key = $feeTypeId . ':' . $subId;
                $waivedKey = $meta['waiverIndex'] . ':' . $subId;
                if (isset($completedMap[$key]) || isset($waivedMap[$waivedKey])) {
                    continue;
                }
                if (isset($queuedMap[$key])) {
                    $count++;
                }
            }
        }

        return $count;
    }

    /**
     * Gather payment records, stats, analytics, and filter facets for 'mine' or 'journal' scope.
     *
     * @return array{
     *   records: array<int, array<string, mixed>>,
     *   stats: array<string, mixed>,
     *   analytics: array<string, mixed>,
     *   facets: array<string, array<int, string>>
     * }
     */
    public function getPaymentData(Context $context, int $userId, string $scope = 'mine', $request = null, int $overdueDays = 14): array
    {
        $contextId = (int) $context->getId();
        $currency = $context->getData('currency') ?: 'USD';
        $dateFormat = PKPString::convertStrftimeFormat((string) $context->getLocalizedDateFormatShort()) ?: 'Y-m-d';

        $stats = [
            'total_all' => 0,
            'total_pending' => 0,
            'total_overdue' => 0,
            'total_paid' => 0,
            'total_waived' => 0,
            'total_amount_paid' => '0.00',
            'paid_totals_by_currency' => [],
            'currency' => $currency,
        ];

        $emptyAnalytics = [
            'collectionRate' => null,
            'waiverRate' => null,
            'averageDaysToPay' => null,
            'pendingAmountByCurrency' => [],
            'byFeeType' => [],
            'byMethod' => [],
            'byMonth' => [],
        ];

        // Determine scoped submission IDs first before touching metadata tables.
        $scopedIds = null;
        if ($scope !== 'journal') {
            $scopedIds = $this->getAuthorSubmissionIds($contextId, $userId);
            if (!$scopedIds) {
                return [
                    'records' => [],
                    'stats' => $stats,
                    'analytics' => $emptyAnalytics,
                    'facets' => ['methods' => [], 'currencies' => []],
                ];
            }
        }

        // Load payment maps once; for journal scope we only hydrate submissions that have at least one payment/waiver record.
        $completedMap = $this->loadCompletedPaymentMap($contextId, $scopedIds);
        $waivedMap = $this->loadWaivedFeeMap($contextId, $scopedIds);
        $queuedMap = $this->loadQueuedPaymentMap($contextId, $scopedIds);

        $activeSubIdsMap = [];
        foreach ($completedMap as $row) {
            $activeSubIdsMap[(int) $row->assoc_id] = true;
        }
        foreach (array_keys($waivedMap) as $waivedKey) {
            [, $subId] = explode(':', $waivedKey, 2);
            $activeSubIdsMap[(int) $subId] = true;
        }
        foreach (array_keys($queuedMap) as $queuedKey) {
            [, $subId] = explode(':', $queuedKey, 2);
            $activeSubIdsMap[(int) $subId] = true;
        }

        $activeSubIds = array_keys($activeSubIdsMap);
        if (!$activeSubIds) {
            return [
                'records' => [],
                'stats' => $stats,
                'analytics' => $emptyAnalytics,
                'facets' => ['methods' => [], 'currencies' => []],
            ];
        }

        $submissions = $this->loadSubmissionSummariesBatch($context, $activeSubIds);
        $proofMap = $this->loadProofSubmissionMap($contextId, $activeSubIds);

        $dispatcher = $request ? Application::get()->getDispatcher() : null;
        $workflowOp = $scope === 'journal' ? 'editorial' : 'mySubmissions';
        $feeTypes = self::getFeeTypes();

        $records = [];
        $paidByCurrency = [];
        $pendingByCurrency = [];
        $methodsSet = [];
        $currenciesSet = [];
        $byFeeType = [];
        $byMethod = [];
        $byMonth = [];
        $payDaysTotal = 0.0;
        $payDaysCount = 0;

        foreach ($feeTypes as $feeTypeId => $meta) {
            $byFeeType[$feeTypeId] = [
                'id' => $feeTypeId,
                'label' => __($meta['labelKey']),
                'pending' => 0,
                'paid' => 0,
                'waived' => 0,
                'totalPaid' => 0.0,
            ];
        }

        foreach ($submissions as $subId => $sub) {
            $subId = (int) $subId;
            $workflowUrl = ($dispatcher && $request)
                ? $dispatcher->url($request, Application::ROUTE_PAGE, $context->getPath(), 'dashboard', $workflowOp, null, ['workflowSubmissionId' => $subId])
                : '';

            foreach ($feeTypes as $feeTypeId => $meta) {
                $key = $feeTypeId . ':' . $subId;
                $waivedKey = $meta['waiverIndex'] . ':' . $subId;
                $feeLabel = $byFeeType[$feeTypeId]['label'];

                $record = null;
                if (isset($completedMap[$key])) {
                    $completed = $completedMap[$key];
                    $amountVal = (float) $completed->amount;
                    $rowCurrency = $completed->currency_code_alpha ?: $currency;
                    $rawDate = $completed->timestamp ?: $sub['date_submitted'];
                    $methodName = trim((string) ($completed->payment_method_plugin_name ?? ''));
                    if ($methodName !== '') {
                        $methodsSet[$methodName] = true;
                    }

                    $paidByCurrency[$rowCurrency] = ($paidByCurrency[$rowCurrency] ?? 0.0) + $amountVal;
                    $stats['total_paid']++;
                    $byFeeType[$feeTypeId]['paid']++;
                    $byFeeType[$feeTypeId]['totalPaid'] += $amountVal;

                    $methodKey = $methodName !== '' ? $methodName : 'Unknown';
                    if (!isset($byMethod[$methodKey])) {
                        $byMethod[$methodKey] = ['method' => $methodKey, 'count' => 0, 'total' => 0.0, 'currency' => $rowCurrency];
                    }
                    $byMethod[$methodKey]['count']++;
                    $byMethod[$methodKey]['total'] += $amountVal;

                    $paidTs = $rawDate ? strtotime((string) $rawDate) : false;
                    $subTs = !empty($sub['date_submitted']) ? strtotime((string) $sub['date_submitted']) : false;
                    if ($paidTs && $subTs && $paidTs >= $subTs) {
                        $payDaysTotal += ($paidTs - $subTs) / 86400;
                        $payDaysCount++;
                    }
                    if ($paidTs) {
                        $monthKey = date('Y-m', $paidTs);
                        if (!isset($byMonth[$monthKey])) {
                            $byMonth[$monthKey] = ['month' => $monthKey, 'count' => 0, 'total' => 0.0, 'currency' => $rowCurrency];
                        }
                        $byMonth[$monthKey]['count']++;
                        $byMonth[$monthKey]['total'] += $amountVal;
                    }

                    $record = [
                        'status' => 'PAID',
                        'amount_numeric' => $amountVal,
                        'amount' => number_format($amountVal, 2),
                        'currency' => $rowCurrency,
                        'date' => (string) ($rawDate ?? ''),
                        'queued_payment_id' => null,
                        'payment_method' => $methodName,
                        'pending_days' => 0,
                        'is_overdue' => false,
                    ];
                } elseif (isset($waivedMap[$waivedKey])) {
                    $stats['total_waived']++;
                    $byFeeType[$feeTypeId]['waived']++;
                    $record = [
                        'status' => 'WAIVED',
                        'amount_numeric' => 0.0,
                        'amount' => '0.00',
                        'currency' => $currency,
                        'date' => (string) ($sub['date_submitted'] ?? ''),
                        'queued_payment_id' => null,
                        'payment_method' => '',
                        'pending_days' => 0,
                        'is_overdue' => false,
                    ];
                } elseif (isset($queuedMap[$key])) {
                    $queued = $queuedMap[$key];
                    $amountVal = (float) $queued['amount'];
                    $rowCurrency = $queued['currency'] ?: $currency;
                    $queuedDate = $queued['date_created'] ?: (string) ($sub['date_submitted'] ?? '');
                    $queuedTs = $queuedDate !== '' ? strtotime($queuedDate) : false;
                    $pendingDays = $queuedTs ? max(0, (int) floor((time() - $queuedTs) / 86400)) : 0;
                    $isOverdue = $pendingDays >= $overdueDays;

                    $stats['total_pending']++;
                    if ($isOverdue) {
                        $stats['total_overdue']++;
                    }
                    $pendingByCurrency[$rowCurrency] = ($pendingByCurrency[$rowCurrency] ?? 0.0) + $amountVal;
                    $byFeeType[$feeTypeId]['pending']++;

                    $record = [
                        'status' => 'PENDING',
                        'amount_numeric' => $amountVal,
                        'amount' => number_format($amountVal, 2),
                        'currency' => $rowCurrency,
                        'date' => $queuedDate,
                        'queued_payment_id' => $queued['id'],
                        'payment_method' => '',
                        'pending_days' => $pendingDays,
                        'is_overdue' => $isOverdue,
                    ];
                }

                if ($record === null) {
                    continue;
                }

                $currenciesSet[$record['currency']] = true;
                $ts = $record['date'] !== '' ? strtotime($record['date']) : false;
                $proofLookupId = $record['queued_payment_id'] ?: null;
                $proofInfo = ($proofLookupId && isset($proofMap['q:' . $proofLookupId]))
                    ? $proofMap['q:' . $proofLookupId]
                    : ($proofMap['s:' . $subId] ?? null);

                $records[] = [
                    'key' => $subId . '-' . $feeTypeId,
                    'submission_id' => $subId,
                    'title' => $sub['title'],
                    'author_name' => $sub['author_name'],
                    'workflow_url' => $workflowUrl,
                    'fee_type' => $feeLabel,
                    'fee_type_id' => $feeTypeId,
                    'waiver_index' => $meta['waiverIndex'],
                    'amount' => $record['amount'],
                    'amount_numeric' => $record['amount_numeric'],
                    'currency' => $record['currency'],
                    'status' => $record['status'],
                    'date' => $record['date'],
                    'date_iso' => $ts ? date('Y-m-d', $ts) : '',
                    'date_formatted' => $ts ? date($dateFormat, $ts) : ($record['date'] !== '' ? $record['date'] : '–'),
                    'queued_payment_id' => $record['queued_payment_id'],
                    'payment_method' => $record['payment_method'],
                    'pending_days' => $record['pending_days'],
                    'is_overdue' => $record['is_overdue'],
                    'proof_id' => $proofInfo['proof_id'] ?? null,
                    'proof_status' => $proofInfo['status'] ?? '',
                    'proof_submitted_at' => $proofInfo['submitted_at_formatted'] ?? '',
                    'proof_file_name' => $proofInfo['file_name'] ?? '',
                    'proof_transaction_ref' => $proofInfo['transaction_ref'] ?? '',
                    'proof_payer_name' => $proofInfo['payer_name'] ?? '',
                    'proof_payment_date' => $proofInfo['payment_date'] ?? '',
                    'proof_reviewer_note' => $proofInfo['reviewer_note'] ?? '',
                ];
            }
        }

        $stats['total_all'] = count($records);
        $stats['total_amount_paid'] = number_format((float) ($paidByCurrency[$currency] ?? array_sum($paidByCurrency)), 2);
        foreach ($paidByCurrency as $curr => $sum) {
            $stats['paid_totals_by_currency'][] = [
                'currency' => $curr,
                'amount' => number_format((float) $sum, 2),
            ];
        }

        $totalNonWaived = $stats['total_paid'] + $stats['total_pending'];
        $collectionRate = $totalNonWaived > 0 ? round(($stats['total_paid'] / $totalNonWaived) * 100, 1) : null;
        $waiverRate = $stats['total_all'] > 0 ? round(($stats['total_waived'] / $stats['total_all']) * 100, 1) : null;
        $avgDaysToPay = $payDaysCount > 0 ? round($payDaysTotal / $payDaysCount, 1) : null;

        $pendingTotalsFormatted = [];
        foreach ($pendingByCurrency as $curr => $sum) {
            $pendingTotalsFormatted[] = ['currency' => $curr, 'amount' => number_format((float) $sum, 2)];
        }

        $feeBreakdown = array_values(array_map(function ($row) use ($currency) {
            $row['totalPaidFormatted'] = $currency . ' ' . number_format((float) $row['totalPaid'], 2);
            return $row;
        }, $byFeeType));

        usort($byMethod, fn ($a, $b) => $b['count'] <=> $a['count']);
        $methodBreakdown = array_map(function ($row) {
            $row['totalFormatted'] = $row['currency'] . ' ' . number_format((float) $row['total'], 2);
            return $row;
        }, $byMethod);

        krsort($byMonth);
        $monthBreakdown = array_values(array_map(function ($row) {
            $row['totalFormatted'] = $row['currency'] . ' ' . number_format((float) $row['total'], 2);
            return $row;
        }, array_slice($byMonth, 0, 12, true)));

        $methodList = array_keys($methodsSet);
        sort($methodList);
        $currencyList = array_keys($currenciesSet);
        sort($currencyList);

        return [
            'records' => $records,
            'stats' => $stats,
            'analytics' => [
                'collectionRate' => $collectionRate,
                'waiverRate' => $waiverRate,
                'averageDaysToPay' => $avgDaysToPay,
                'pendingAmountByCurrency' => $pendingTotalsFormatted,
                'byFeeType' => $feeBreakdown,
                'byMethod' => $methodBreakdown,
                'byMonth' => $monthBreakdown,
            ],
            'facets' => [
                'methods' => $methodList,
                'currencies' => $currencyList,
            ],
        ];
    }

    /**
     * Filter and sort records uniformly for both data() JSON responses and export().
     *
     * @param array<int, array<string, mixed>> $records
     * @param array<string, mixed> $filters
     * @return array<int, array<string, mixed>>
     */
    public function filterAndSort(array $records, array $filters): array
    {
        $status = (string) ($filters['status'] ?? '');
        $feeType = (int) ($filters['feeType'] ?? 0);
        $method = trim((string) ($filters['paymentMethod'] ?? ''));
        $currency = trim((string) ($filters['currency'] ?? ''));
        $dateFrom = self::sanitizeDate($filters['dateFrom'] ?? '');
        $dateTo = self::sanitizeDate($filters['dateTo'] ?? '');
        $overdueOnly = !empty($filters['overdueOnly']) && $filters['overdueOnly'] !== '0' && $filters['overdueOnly'] !== 'false';
        $q = mb_strtolower(trim((string) ($filters['searchPhrase'] ?? '')));

        $filtered = array_values(array_filter($records, function ($row) use ($status, $feeType, $method, $currency, $dateFrom, $dateTo, $overdueOnly, $q) {
            if ($status !== '' && $row['status'] !== $status) {
                return false;
            }
            if ($feeType > 0 && (int) $row['fee_type_id'] !== $feeType) {
                return false;
            }
            if ($method !== '' && $row['payment_method'] !== $method) {
                return false;
            }
            if ($currency !== '' && $row['currency'] !== $currency) {
                return false;
            }
            if ($overdueOnly && empty($row['is_overdue'])) {
                return false;
            }
            if ($dateFrom !== '' && ($row['date_iso'] === '' || $row['date_iso'] < $dateFrom)) {
                return false;
            }
            if ($dateTo !== '' && ($row['date_iso'] === '' || $row['date_iso'] > $dateTo)) {
                return false;
            }
            if ($q !== '') {
                $haystack = mb_strtolower(implode(' ', [
                    '#' . $row['submission_id'],
                    (string) $row['submission_id'],
                    (string) $row['title'],
                    (string) $row['author_name'],
                    (string) $row['fee_type'],
                    (string) $row['status'],
                    (string) $row['currency'],
                    (string) $row['payment_method'],
                    (string) $row['proof_transaction_ref'],
                ]));
                if (!str_contains($haystack, $q)) {
                    return false;
                }
            }
            return true;
        }));

        $orderBy = (string) ($filters['orderBy'] ?? 'submission_id');
        $dir = strtoupper((string) ($filters['orderDirection'] ?? 'DESC')) === 'ASC' ? 1 : -1;

        usort($filtered, function ($a, $b) use ($orderBy, $dir) {
            return match ($orderBy) {
                'submission_id' => ((int) $a['submission_id'] <=> (int) $b['submission_id']) * $dir,
                'amount' => ((float) $a['amount_numeric'] <=> (float) $b['amount_numeric']) * $dir,
                'date' => strcmp((string) $a['date'], (string) $b['date']) * $dir,
                'pending_days' => ((int) $a['pending_days'] <=> (int) $b['pending_days']) * $dir,
                default => strcasecmp((string) ($a[$orderBy] ?? ''), (string) ($b[$orderBy] ?? '')) * $dir,
            };
        });

        return $filtered;
    }

    /**
     * Check whether a submission belongs to the user as an author.
     */
    public function isAuthorOfSubmission(int $contextId, int $userId, int $submissionId): bool
    {
        $ids = $this->getAuthorSubmissionIds($contextId, $userId);
        return in_array($submissionId, $ids, true);
    }

    /**
     * Find an existing queued payment for a submission and fee type in the context.
     *
     * @return array{id:int, amount:float, currency:string, date_created:string}|null
     */
    public function findQueuedPayment(int $contextId, int $feeTypeId, int $submissionId): ?array
    {
        $map = $this->loadQueuedPaymentMap($contextId, [$submissionId]);
        return $map[$feeTypeId . ':' . $submissionId] ?? null;
    }

    public function hasCompletedPayment(int $contextId, int $feeTypeId, int $submissionId): bool
    {
        $map = $this->loadCompletedPaymentMap($contextId, [$submissionId]);
        return isset($map[$feeTypeId . ':' . $submissionId]);
    }

    public function isFeeWaived(int $waiverIndex, int $submissionId): bool
    {
        $rows = DB::table('submission_settings')
            ->where('submission_id', $submissionId)
            ->where('setting_name', 'fee_waived_' . $waiverIndex)
            ->where('setting_value', '1')
            ->exists();
        return (bool) $rows;
    }

    /**
     * Store a proof-of-payment file permanently in OJS files_dir and record its metadata.
     */
    public function storeProofFile(
        int $contextId,
        int $submissionId,
        int $queuedPaymentId,
        int $userId,
        string $sourcePath,
        string $originalFileName,
        string $mimeType,
        int $fileSize,
        string $payerName = '',
        string $transactionRef = '',
        string $paymentDate = ''
    ): ?int {
        $filesDir = rtrim((string) Config::getVar('files', 'files_dir'), "/\\");
        if ($filesDir !== '' && !preg_match('#^(?:[a-zA-Z]:[/\\\\]|/)#', $filesDir)) {
            $filesDir = rtrim(BASE_SYS_DIR, "/\\") . DIRECTORY_SEPARATOR . $filesDir;
        }

        $relDir = 'journals/' . $contextId . '/paymentStatusProofs/' . $submissionId;
        $absDir = $filesDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relDir);
        if (!is_dir($absDir) && !@mkdir($absDir, 0775, true) && !is_dir($absDir)) {
            return null;
        }

        $ext = match ($mimeType) {
            'application/pdf' => 'pdf',
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            default => 'bin',
        };
        $safeBase = preg_replace('/[^A-Za-z0-9_-]+/', '-', pathinfo($originalFileName, PATHINFO_FILENAME));
        $safeBase = trim((string) $safeBase, '-') ?: 'proof';
        $storedName = $queuedPaymentId . '-' . date('YmdHis') . '-' . bin2hex(random_bytes(4)) . '-' . mb_substr($safeBase, 0, 60) . '.' . $ext;
        $relPath = $relDir . '/' . $storedName;
        $absPath = $absDir . DIRECTORY_SEPARATOR . $storedName;

        if (!@copy($sourcePath, $absPath)) {
            return null;
        }

        DB::table('submission_settings')->updateOrInsert(
            [
                'submission_id' => $submissionId,
                'locale' => '',
                'setting_name' => self::PROOF_SETTING_PREFIX . $queuedPaymentId,
            ],
            [
                'setting_value' => json_encode([
                    'submittedAt' => gmdate('Y-m-d H:i:s'),
                    'fileName' => mb_substr($originalFileName, 0, 180),
                ]),
            ]
        );

        if (!Schema::hasTable('payment_status_proofs')) {
            return null;
        }

        return (int) DB::table('payment_status_proofs')->insertGetId([
            'context_id' => $contextId,
            'submission_id' => $submissionId,
            'queued_payment_id' => $queuedPaymentId,
            'user_id' => $userId,
            'payer_name' => mb_substr(trim($payerName), 0, 255) ?: null,
            'transaction_ref' => mb_substr(trim($transactionRef), 0, 255) ?: null,
            'payment_date' => self::sanitizeDate($paymentDate) ?: null,
            'file_name' => mb_substr($originalFileName, 0, 255),
            'stored_path' => $relPath,
            'mime_type' => $mimeType,
            'file_size' => $fileSize,
            'status' => self::PROOF_STATUS_PENDING,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    public function getProofRecord(int $contextId, int $proofId): ?object
    {
        if (!Schema::hasTable('payment_status_proofs')) {
            return null;
        }
        return DB::table('payment_status_proofs')
            ->where('proof_id', $proofId)
            ->where('context_id', $contextId)
            ->first();
    }

    public function resolveProofAbsolutePath(string $storedPath): ?string
    {
        if ($storedPath === '' || str_contains($storedPath, '..')) {
            return null;
        }
        $filesDir = rtrim((string) Config::getVar('files', 'files_dir'), "/\\");
        if ($filesDir !== '' && !preg_match('#^(?:[a-zA-Z]:[/\\\\]|/)#', $filesDir)) {
            $filesDir = rtrim(BASE_SYS_DIR, "/\\") . DIRECTORY_SEPARATOR . $filesDir;
        }
        $absPath = $filesDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $storedPath);
        $realFilesDir = realpath($filesDir);
        $realFile = realpath($absPath);
        if (!$realFilesDir || !$realFile || !str_starts_with($realFile, $realFilesDir . DIRECTORY_SEPARATOR) || !is_file($realFile)) {
            return null;
        }
        return $realFile;
    }

    public function reviewProof(int $contextId, int $proofId, string $decision, string $note, int $reviewerId): bool
    {
        if (!Schema::hasTable('payment_status_proofs')) {
            return false;
        }
        if (!in_array($decision, [self::PROOF_STATUS_VERIFIED, self::PROOF_STATUS_REJECTED], true)) {
            return false;
        }
        $updated = DB::table('payment_status_proofs')
            ->where('proof_id', $proofId)
            ->where('context_id', $contextId)
            ->update([
                'status' => $decision,
                'reviewer_note' => trim($note) !== '' ? trim($note) : null,
                'reviewed_by' => $reviewerId,
                'reviewed_at' => gmdate('Y-m-d H:i:s'),
            ]);
        return $updated > 0;
    }

    public function confirmQueuedPayment($request, Context $context, int $queuedPaymentId, int $managerUserId, string $methodName = 'ManualPayment'): bool
    {
        $queuedPaymentDao = DAORegistry::getDAO('QueuedPaymentDAO');
        $queuedPayment = $queuedPaymentDao->getById($queuedPaymentId);
        if (!$queuedPayment || (int) $queuedPayment->getContextId() !== (int) $context->getId()) {
            return false;
        }

        $paymentManager = Application::get()->getPaymentManager($context);
        $type = (int) $queuedPayment->getType();
        if (in_array($type, [OJSPaymentManager::PAYMENT_TYPE_SUBMISSION, PaymentManager::PAYMENT_TYPE_PUBLICATION], true)) {
            $fulfilled = $paymentManager->fulfillQueuedPayment($request, $queuedPayment, $methodName);
        } else {
            $completedDao = DAORegistry::getDAO('OJSCompletedPaymentDAO');
            $completed = $paymentManager->createCompletedPayment($queuedPayment, $methodName, $queuedPayment->getUserId());
            $completedDao->insertObject($completed);
            $queuedPaymentDao->deleteById($queuedPayment->getId());
            $fulfilled = true;
        }

        if ($fulfilled && Schema::hasTable('payment_status_proofs')) {
            DB::table('payment_status_proofs')
                ->where('context_id', (int) $context->getId())
                ->where('queued_payment_id', $queuedPaymentId)
                ->where('status', self::PROOF_STATUS_PENDING)
                ->update([
                    'status' => self::PROOF_STATUS_VERIFIED,
                    'reviewed_by' => $managerUserId,
                    'reviewed_at' => gmdate('Y-m-d H:i:s'),
                ]);
        }

        return (bool) $fulfilled;
    }

    public function setFeeWaiver(int $submissionId, int $feeTypeId, bool $waive): bool
    {
        $feeTypes = self::getFeeTypes();
        if (!isset($feeTypes[$feeTypeId])) {
            return false;
        }
        $settingName = 'fee_waived_' . $feeTypes[$feeTypeId]['waiverIndex'];

        if ($waive) {
            DB::table('submission_settings')->updateOrInsert(
                [
                    'submission_id' => $submissionId,
                    'locale' => '',
                    'setting_name' => $settingName,
                ],
                [
                    'setting_value' => '1',
                ]
            );
        } else {
            DB::table('submission_settings')
                ->where('submission_id', $submissionId)
                ->where('setting_name', $settingName)
                ->delete();
        }

        return true;
    }

    /**
     * Get submission IDs where the user holds the Author role in the given context.
     *
     * @return int[]
     */
    public function getAuthorSubmissionIds(int $contextId, int $userId): array
    {
        return DB::table('submissions as s')
            ->join('stage_assignments as sa', 's.submission_id', '=', 'sa.submission_id')
            ->join('user_groups as ug', 'sa.user_group_id', '=', 'ug.user_group_id')
            ->where('s.context_id', $contextId)
            ->where('sa.user_id', $userId)
            ->where('ug.role_id', Role::ROLE_ID_AUTHOR)
            ->distinct()
            ->pluck('s.submission_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    public static function sanitizeDate($value): string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)
            && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))
            ? $value
            : '';
    }

    /**
     * Batch-load submission metadata (title + short author string) using 3 flat SQL queries
     * instead of hydrating thousands of Submission/Publication/Author ORM entities.
     *
     * @param int[] $submissionIds
     * @return array<int, array{id:int, title:string, author_name:string, date_submitted:?string, status:int}>
     */
    protected function loadSubmissionSummariesBatch(Context $context, array $submissionIds): array
    {
        $submissions = [];
        if (!$submissionIds) {
            return $submissions;
        }

        $primaryLocale = (string) ($context->getPrimaryLocale() ?: 'en');
        $uiLocale = (string) (Locale::getLocale() ?: $primaryLocale);
        $localeOrder = array_values(array_unique([$uiLocale, $primaryLocale, 'en']));

        $pubIds = [];
        $subRows = [];

        foreach (array_chunk($submissionIds, 800) as $chunk) {
            $rows = DB::table('submissions')
                ->where('context_id', (int) $context->getId())
                ->whereIn('submission_id', $chunk)
                ->get(['submission_id', 'current_publication_id', 'date_submitted', 'status', 'locale']);

            foreach ($rows as $row) {
                $subId = (int) $row->submission_id;
                $pubId = (int) ($row->current_publication_id ?? 0);
                $subRows[$subId] = [
                    'pub_id' => $pubId,
                    'date_submitted' => $row->date_submitted,
                    'status' => (int) $row->status,
                    'locale' => (string) ($row->locale ?: $primaryLocale),
                ];
                if ($pubId > 0) {
                    $pubIds[$pubId] = true;
                }
            }
        }

        $pubIdList = array_keys($pubIds);
        $titlesByPub = [];
        $authorsByPub = [];

        if ($pubIdList) {
            foreach (array_chunk($pubIdList, 800) as $pubChunk) {
                $titleRows = DB::table('publication_settings')
                    ->whereIn('publication_id', $pubChunk)
                    ->whereIn('setting_name', ['title', 'subtitle'])
                    ->get(['publication_id', 'locale', 'setting_name', 'setting_value']);

                foreach ($titleRows as $tr) {
                    $pid = (int) $tr->publication_id;
                    $loc = (string) $tr->locale;
                    $titlesByPub[$pid][$tr->setting_name][$loc] = trim(strip_tags((string) $tr->setting_value));
                }

                $authorRows = DB::table('authors as a')
                    ->join('author_settings as aus', 'a.author_id', '=', 'aus.author_id')
                    ->whereIn('a.publication_id', $pubChunk)
                    ->whereIn('aus.setting_name', ['givenName', 'familyName'])
                    ->orderBy('a.seq')
                    ->orderBy('a.author_id')
                    ->get(['a.publication_id', 'a.author_id', 'a.seq', 'aus.locale', 'aus.setting_name', 'aus.setting_value']);

                foreach ($authorRows as $ar) {
                    $pid = (int) $ar->publication_id;
                    $aid = (int) $ar->author_id;
                    $authorsByPub[$pid][$aid]['seq'] = (int) $ar->seq;
                    $authorsByPub[$pid][$aid][$ar->setting_name][(string) $ar->locale] = trim((string) $ar->setting_value);
                }
            }
        }

        foreach ($subRows as $subId => $meta) {
            $pubId = $meta['pub_id'];
            $subLocales = array_values(array_unique(array_merge($localeOrder, [$meta['locale']])));

            $title = $this->pickLocalizedValue($titlesByPub[$pubId]['title'] ?? [], $subLocales);
            $subtitle = $this->pickLocalizedValue($titlesByPub[$pubId]['subtitle'] ?? [], $subLocales);
            $fullTitle = $title !== '' && $subtitle !== '' ? ($title . ': ' . $subtitle) : $title;

            $authorString = '';
            if (!empty($authorsByPub[$pubId])) {
                $authorList = $authorsByPub[$pubId];
                uasort($authorList, fn ($a, $b) => ($a['seq'] ?? 0) <=> ($b['seq'] ?? 0));
                $names = [];
                foreach ($authorList as $a) {
                    $given = $this->pickLocalizedValue($a['givenName'] ?? [], $subLocales);
                    $family = $this->pickLocalizedValue($a['familyName'] ?? [], $subLocales);
                    $full = trim($given . ' ' . $family);
                    if ($full !== '') {
                        $names[] = $full;
                    }
                }
                if (count($names) > 2) {
                    $authorString = $names[0] . ' et al.';
                } elseif ($names) {
                    $authorString = implode(', ', $names);
                }
            }

            $submissions[$subId] = [
                'id' => $subId,
                'title' => $fullTitle !== '' ? $fullTitle : ('Submission #' . $subId),
                'author_name' => $authorString,
                'date_submitted' => $meta['date_submitted'],
                'status' => $meta['status'],
            ];
        }

        return $submissions;
    }

    /**
     * @param array<string, string> $valuesByLocale
     * @param string[] $preferredLocales
     */
    protected function pickLocalizedValue(array $valuesByLocale, array $preferredLocales): string
    {
        foreach ($preferredLocales as $loc) {
            if (!empty($valuesByLocale[$loc])) {
                return $valuesByLocale[$loc];
            }
        }
        foreach ($valuesByLocale as $val) {
            if ($val !== '') {
                return $val;
            }
        }
        return '';
    }

    /**
     * @param int[]|null $submissionIds
     * @return array<string, object>
     */
    protected function loadCompletedPaymentMap(int $contextId, ?array $submissionIds): array
    {
        $map = [];
        if ($submissionIds !== null && !$submissionIds) {
            return $map;
        }

        $feeTypeIds = array_keys(self::getFeeTypes());
        $query = DB::table('completed_payments')
            ->where('context_id', $contextId)
            ->whereIn('payment_type', $feeTypeIds)
            ->orderByDesc('completed_payment_id');

        if ($submissionIds !== null) {
            $query->whereIn('assoc_id', $submissionIds);
        }

        foreach ($query->get() as $row) {
            $key = (int) $row->payment_type . ':' . (int) $row->assoc_id;
            if (!isset($map[$key])) {
                $map[$key] = $row;
            }
        }

        return $map;
    }

    /**
     * @param int[]|null $submissionIds
     * @return array<string, bool>
     */
    protected function loadWaivedFeeMap(int $contextId, ?array $submissionIds): array
    {
        $map = [];
        if ($submissionIds !== null && !$submissionIds) {
            return $map;
        }

        $query = DB::table('submission_settings as ss')
            ->join('submissions as s', 'ss.submission_id', '=', 's.submission_id')
            ->where('s.context_id', $contextId)
            ->whereIn('ss.setting_name', ['fee_waived_1', 'fee_waived_2', 'fee_waived_3'])
            ->where('ss.setting_value', '1');

        if ($submissionIds !== null) {
            $query->whereIn('ss.submission_id', $submissionIds);
        }

        foreach ($query->get(['ss.submission_id', 'ss.setting_name']) as $row) {
            $waiverIndex = (int) substr((string) $row->setting_name, strlen('fee_waived_'));
            $map[$waiverIndex . ':' . (int) $row->submission_id] = true;
        }

        return $map;
    }

    /**
     * @param int[]|null $submissionIds
     * @return array<string, array{id:int, amount:float, currency:string, date_created:string}>
     */
    protected function loadQueuedPaymentMap(int $contextId, ?array $submissionIds): array
    {
        $map = [];
        if ($submissionIds !== null && !$submissionIds) {
            return $map;
        }

        $submissionLookup = $submissionIds !== null ? array_flip($submissionIds) : null;
        $feeTypeIds = array_keys(self::getFeeTypes());
        $allowedClasses = [QueuedPayment::class];
        if (class_exists(\APP\payment\ojs\OJSQueuedPayment::class)) {
            $allowedClasses[] = \APP\payment\ojs\OJSQueuedPayment::class;
        }

        $rows = DB::table('queued_payments')
            ->whereNotNull('payment_data')
            ->orderByDesc('queued_payment_id')
            ->get(['queued_payment_id', 'date_created', 'payment_data']);

        foreach ($rows as $row) {
            if (empty($row->payment_data)) {
                continue;
            }
            try {
                $rawBlob = str_replace('s:9:"paymentId";N;', 's:9:"paymentId";i:0;', $row->payment_data);
                $payment = @unserialize($rawBlob, ['allowed_classes' => $allowedClasses]);
                if (!is_object($payment)) {
                    continue;
                }

                $paymentContextId = method_exists($payment, 'getContextId') ? (int) $payment->getContextId() : 0;
                $paymentType = method_exists($payment, 'getType') ? (int) $payment->getType() : 0;
                $assocId = method_exists($payment, 'getAssocId') ? (int) $payment->getAssocId() : 0;

                if ($paymentContextId !== $contextId || !in_array($paymentType, $feeTypeIds, true) || $assocId <= 0) {
                    continue;
                }
                if ($submissionLookup !== null && !isset($submissionLookup[$assocId])) {
                    continue;
                }

                $key = $paymentType . ':' . $assocId;
                if (!isset($map[$key])) {
                    $map[$key] = [
                        'id' => (int) $row->queued_payment_id,
                        'amount' => method_exists($payment, 'getAmount') ? (float) $payment->getAmount() : 0.0,
                        'currency' => method_exists($payment, 'getCurrencyCode') ? (string) $payment->getCurrencyCode() : '',
                        'date_created' => (string) ($row->date_created ?? ''),
                    ];
                }
            } catch (\Throwable $e) {
                continue;
            }
        }

        return $map;
    }

    /**
     * Load latest proof metadata from payment_status_proofs (primary) and submission_settings (fallback).
     *
     * @param int[] $submissionIds
     * @return array<string, array<string, mixed>>
     */
    protected function loadProofSubmissionMap(int $contextId, array $submissionIds): array
    {
        $map = [];
        if (!$submissionIds) {
            return $map;
        }

        if (Schema::hasTable('payment_status_proofs')) {
            foreach (array_chunk($submissionIds, 800) as $chunk) {
                $rows = DB::table('payment_status_proofs')
                    ->where('context_id', $contextId)
                    ->whereIn('submission_id', $chunk)
                    ->orderByDesc('proof_id')
                    ->get();

                foreach ($rows as $row) {
                    $ts = !empty($row->created_at) ? strtotime((string) $row->created_at . ' UTC') : false;
                    $info = [
                        'proof_id' => (int) $row->proof_id,
                        'status' => (string) $row->status,
                        'submitted_at_formatted' => $ts ? date('Y-m-d', $ts) : '',
                        'file_name' => (string) $row->file_name,
                        'transaction_ref' => (string) ($row->transaction_ref ?? ''),
                        'payer_name' => (string) ($row->payer_name ?? ''),
                        'payment_date' => (string) ($row->payment_date ?? ''),
                        'reviewer_note' => (string) ($row->reviewer_note ?? ''),
                    ];
                    $qKey = 'q:' . (int) $row->queued_payment_id;
                    $sKey = 's:' . (int) $row->submission_id;
                    if (!isset($map[$qKey])) {
                        $map[$qKey] = $info;
                    }
                    if (!isset($map[$sKey])) {
                        $map[$sKey] = $info;
                    }
                }
            }
        }

        foreach (array_chunk($submissionIds, 800) as $chunk) {
            $legacyRows = DB::table('submission_settings')
                ->whereIn('submission_id', $chunk)
                ->where('setting_name', 'like', self::PROOF_SETTING_PREFIX . '%')
                ->get(['submission_id', 'setting_name', 'setting_value']);

            foreach ($legacyRows as $row) {
                $queuedId = (int) substr((string) $row->setting_name, strlen(self::PROOF_SETTING_PREFIX));
                $qKey = 'q:' . $queuedId;
                if (isset($map[$qKey]) || $queuedId <= 0) {
                    continue;
                }
                $decoded = json_decode((string) $row->setting_value, true);
                if (!is_array($decoded)) {
                    continue;
                }
                $ts = !empty($decoded['submittedAt']) ? strtotime((string) $decoded['submittedAt'] . ' UTC') : false;
                $map[$qKey] = [
                    'proof_id' => null,
                    'status' => self::PROOF_STATUS_PENDING,
                    'submitted_at_formatted' => $ts ? date('Y-m-d', $ts) : '',
                    'file_name' => (string) ($decoded['fileName'] ?? ''),
                    'transaction_ref' => '',
                    'payer_name' => '',
                    'payment_date' => '',
                    'reviewer_note' => '',
                ];
            }
        }

        return $map;
    }
}
