<?php

/**
 * @file plugins/generic/paymentStatus/PaymentStatusHandler.php
 *
 * Copyright (c) 2026
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * Backend page handler for Payment Status: dashboard UI, server-side JSON data endpoint,
 * CSV/XLSX export, payment initiation, persistent proof upload/review, manager reconciliation
 * (confirm payment, toggle waiver, payment reminders), waiver requests, and printable receipts.
 */

namespace APP\plugins\generic\paymentStatus;

use APP\core\Application;
use APP\facades\Repo;
use APP\handler\Handler;
use APP\notification\NotificationManager;
use APP\payment\ojs\OJSPaymentManager;
use APP\plugins\generic\paymentStatus\classes\PaymentStatusService;
use APP\plugins\generic\paymentStatus\classes\ReceiptGenerator;
use APP\plugins\generic\paymentStatus\classes\SpreadsheetWriter;
use APP\plugins\paymethod\manual\mailables\ManualPaymentNotify;
use APP\template\TemplateManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PKP\core\JSONMessage;
use PKP\core\PKPString;
use PKP\db\DAORegistry;
use PKP\file\TemporaryFileManager;
use PKP\mail\Mailable;
use PKP\notification\Notification;
use PKP\payment\PaymentManager;
use PKP\plugins\PluginRegistry;
use PKP\security\Role;
use PKP\security\Validation;
use PKP\security\authorization\ContextAccessPolicy;

class PaymentStatusHandler extends Handler
{
    /** @copydoc PKPHandler::_isBackendPage */
    public $_isBackendPage = true;

    /** Payments per page of the table. */
    public const PER_PAGE = 25;

    public function __construct(protected PaymentStatusPlugin $plugin)
    {
        parent::__construct();
        $this->addRoleAssignment(
            [
                Role::ROLE_ID_SITE_ADMIN,
                Role::ROLE_ID_MANAGER,
                Role::ROLE_ID_SUB_EDITOR,
                Role::ROLE_ID_AUTHOR,
            ],
            [
                'index', 'data', 'export', 'pay', 'submitProof', 'downloadProof',
                'reviewProof', 'confirmPayment', 'toggleWaiver', 'sendReminder',
                'requestWaiver', 'savePaymentMethod', 'deletePaymentMethod', 'receipt',
            ]
        );
    }

    /**
     * @copydoc PKPHandler::authorize()
     */
    public function authorize($request, &$args, $roleAssignments)
    {
        $this->addPolicy(new ContextAccessPolicy($request, $roleAssignments));
        return parent::authorize($request, $args, $roleAssignments);
    }

    /**
     * Render the Payment Status backend page.
     */
    public function index($args, $request)
    {
        $this->setupTemplate($request);

        $user = $request->getUser();
        $context = $request->getContext();
        if (!$user || !$context) {
            $request->redirect(null, 'login');
            return;
        }

        $contextId = (int) $context->getId();
        $featureSettings = PaymentStatusService::getFeatureSettings($this->plugin, $contextId);
        $canManage = $this->canManagePayments($user, $contextId, $featureSettings['allowSubEditorAccess']);
        $isAuthor = $user->hasRole([Role::ROLE_ID_AUTHOR], $contextId);

        if (!$isAuthor && !$canManage) {
            $request->redirect(null, 'dashboard');
            return;
        }

        $defaultScope = ($isAuthor || !$canManage) ? 'mine' : 'journal';
        $requestedScope = (string) $request->getUserVar('scope');
        $scope = ($requestedScope === 'journal' && $canManage) ? 'journal' : ($requestedScope === 'mine' ? 'mine' : $defaultScope);

        $filters = $this->extractFilterParams($request);
        $service = new PaymentStatusService();
        $data = $service->getPaymentData($context, (int) $user->getId(), $scope, $request, $featureSettings['overdueDays']);
        $payload = $this->buildTablePayload($service, $data, $filters, $request, $scope);

        $dispatcher = Application::get()->getDispatcher();
        $manualInstructions = $this->getManualInstructions($context);

        $exportFormats = [
            ['value' => SpreadsheetWriter::FORMAT_CSV, 'label' => __('plugins.generic.paymentStatus.export.csv')],
        ];
        if (SpreadsheetWriter::canWriteXlsx()) {
            $exportFormats[] = ['value' => SpreadsheetWriter::FORMAT_XLSX, 'label' => __('plugins.generic.paymentStatus.export.xlsx')];
        }

        $feeTypeOptions = [];
        foreach (PaymentStatusService::getFeeTypes() as $feeTypeId => $meta) {
            $feeTypeOptions[] = ['id' => $feeTypeId, 'label' => __($meta['labelKey'])];
        }

        $methodSettings = PaymentStatusService::getMethodSettings($this->plugin, $contextId);

        $templateManager = TemplateManager::getManager($request);
        $templateManager->setState([
            'paymentStatus' => [
                'initialData' => $payload,
                'scope' => $scope,
                'canViewJournalScope' => $canManage,
                'canManagePayments' => $canManage,
                'perPage' => self::PER_PAGE,
                'overdueDays' => $featureSettings['overdueDays'],
                'enableWaiverRequests' => $featureSettings['enableWaiverRequests'],
                'feeTypes' => $feeTypeOptions,
                'exportFormats' => $exportFormats,
                'dataUrl' => $dispatcher->url($request, Application::ROUTE_PAGE, $context->getPath(), 'paymentStatus', 'data'),
                'exportUrl' => $dispatcher->url($request, Application::ROUTE_PAGE, $context->getPath(), 'paymentStatus', 'export'),
                'payUrl' => $dispatcher->url($request, Application::ROUTE_PAGE, $context->getPath(), 'paymentStatus', 'pay'),
                'submitProofUrl' => $dispatcher->url($request, Application::ROUTE_PAGE, $context->getPath(), 'paymentStatus', 'submitProof'),
                'downloadProofUrl' => $dispatcher->url($request, Application::ROUTE_PAGE, $context->getPath(), 'paymentStatus', 'downloadProof'),
                'reviewProofUrl' => $dispatcher->url($request, Application::ROUTE_PAGE, $context->getPath(), 'paymentStatus', 'reviewProof'),
                'confirmPaymentUrl' => $dispatcher->url($request, Application::ROUTE_PAGE, $context->getPath(), 'paymentStatus', 'confirmPayment'),
                'toggleWaiverUrl' => $dispatcher->url($request, Application::ROUTE_PAGE, $context->getPath(), 'paymentStatus', 'toggleWaiver'),
                'sendReminderUrl' => $dispatcher->url($request, Application::ROUTE_PAGE, $context->getPath(), 'paymentStatus', 'sendReminder'),
                'requestWaiverUrl' => $dispatcher->url($request, Application::ROUTE_PAGE, $context->getPath(), 'paymentStatus', 'requestWaiver'),
                'savePaymentMethodUrl' => $dispatcher->url($request, Application::ROUTE_PAGE, $context->getPath(), 'paymentStatus', 'savePaymentMethod'),
                'deletePaymentMethodUrl' => $dispatcher->url($request, Application::ROUTE_PAGE, $context->getPath(), 'paymentStatus', 'deletePaymentMethod'),
                'receiptUrl' => $dispatcher->url($request, Application::ROUTE_PAGE, $context->getPath(), 'paymentStatus', 'receipt'),
                'csrfToken' => $request->getSession()->token(),
                'methodSettings' => $methodSettings,
                'paymentMethods' => PaymentStatusService::getPaymentMethods($this->plugin, $contextId),
                'billingContact' => [
                    'name' => (string) ($context->getData('contactName') ?: $context->getLocalizedName()),
                    'email' => $methodSettings['billingEmail'] !== '' ? $methodSettings['billingEmail'] : (string) $context->getData('contactEmail'),
                ],
                'manualInstructions' => $manualInstructions ? PKPString::stripUnsafeHtml((string) $manualInstructions) : '',
                'i18n' => $this->getUiStrings(),
            ],
        ]);

        $templateManager->assign([
            'pageComponent' => 'Page',
            'pageTitle' => __('plugins.generic.paymentStatus.pageTitle'),
            'pageWidth' => TemplateManager::PAGE_WIDTH_FULL,
        ]);

        $pluginPath = $this->plugin->getPluginPath();
        $assetsUrl = $request->getBaseUrl() . '/' . $pluginPath;
        $version = fn (string $file) => is_file($path = $pluginPath . '/' . $file) ? (string) filemtime($path) : '';

        $templateManager->addStyleSheet(
            'paymentStatusCss',
            $assetsUrl . '/assets/css/paymentStatus.css?v=' . $version('assets/css/paymentStatus.css'),
            ['contexts' => 'backend']
        );
        $templateManager->addJavaScript(
            'paymentStatusJs',
            $assetsUrl . '/assets/js/paymentStatus.js?v=' . $version('assets/js/paymentStatus.js'),
            ['contexts' => 'backend', 'priority' => TemplateManager::STYLE_SEQUENCE_LAST]
        );

        return $templateManager->display($this->plugin->getTemplateResource('paymentStatus.tpl'));
    }

    /**
     * Server-side filtered, sorted, and paginated JSON endpoint.
     */
    public function data($args, $request): JSONMessage
    {
        $user = $request->getUser();
        $context = $request->getContext();
        if (!$user || !$context) {
            return new JSONMessage(false);
        }

        $contextId = (int) $context->getId();
        $featureSettings = PaymentStatusService::getFeatureSettings($this->plugin, $contextId);
        $scope = $this->resolveScope($request, $user, $contextId, $featureSettings['allowSubEditorAccess']);
        $filters = $this->extractFilterParams($request);

        $service = new PaymentStatusService();
        $data = $service->getPaymentData($context, (int) $user->getId(), $scope, $request, $featureSettings['overdueDays']);
        $payload = $this->buildTablePayload($service, $data, $filters, $request, $scope);

        return new JSONMessage(true, $payload);
    }

    /**
     * Export filtered payment records as CSV or XLSX.
     */
    public function export($args, $request)
    {
        $user = $request->getUser();
        $context = $request->getContext();
        if (!$user || !$context) {
            $request->redirect(null, 'login');
            return;
        }

        set_time_limit(0);
        $contextId = (int) $context->getId();
        $featureSettings = PaymentStatusService::getFeatureSettings($this->plugin, $contextId);
        $scope = $this->resolveScope($request, $user, $contextId, $featureSettings['allowSubEditorAccess']);
        $filters = $this->extractFilterParams($request);

        $service = new PaymentStatusService();
        $data = $service->getPaymentData($context, (int) $user->getId(), $scope, $request, $featureSettings['overdueDays']);
        $records = $service->filterAndSort($data['records'], $filters);

        $format = $request->getUserVar('format') === SpreadsheetWriter::FORMAT_XLSX && SpreadsheetWriter::canWriteXlsx()
            ? SpreadsheetWriter::FORMAT_XLSX
            : SpreadsheetWriter::FORMAT_CSV;

        $fileName = 'payment-status-'
            . preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) $context->getPath())
            . '-' . date('Ymd-Hi');

        $writer = new SpreadsheetWriter($format, __('plugins.generic.paymentStatus.pageTitle'));
        $writer->open($fileName);
        $writer->row([
            $context->getLocalizedName() . ' — ' . __('plugins.generic.paymentStatus.pageTitle')
            . ' (' . $this->formatDateTime($request, time()) . ')',
        ]);

        $writer->row([
            'ID',
            __('plugins.generic.paymentStatus.submission'),
            __('plugins.generic.paymentStatus.author'),
            __('plugins.generic.paymentStatus.feeType'),
            __('plugins.generic.paymentStatus.currency'),
            __('plugins.generic.paymentStatus.amount'),
            __('plugins.generic.paymentStatus.status'),
            __('plugins.generic.paymentStatus.paymentMethod'),
            __('plugins.generic.paymentStatus.date'),
            __('plugins.generic.paymentStatus.pendingDays'),
            __('plugins.generic.paymentStatus.proofSubmitted'),
            __('plugins.generic.paymentStatus.proof.transactionRef'),
        ], true);

        foreach ($records as $row) {
            $writer->row([
                (int) $row['submission_id'],
                $row['title'],
                $row['author_name'],
                $row['fee_type'],
                $row['currency'],
                $row['amount'],
                $row['status'],
                $row['payment_method'],
                $row['date_formatted'],
                $row['status'] === 'PENDING' ? (int) $row['pending_days'] : '',
                $row['proof_submitted_at'] ? ($row['proof_submitted_at'] . ' (' . $row['proof_file_name'] . ')') : '',
                $row['proof_transaction_ref'],
            ]);
        }

        $writer->close($fileName);
        exit;
    }

    /**
     * Initiate or resume payment for a specific submission fee.
     */
    public function pay($args, $request)
    {
        $user = $request->getUser();
        if (!$user) {
            $request->redirect(null, 'login');
            return;
        }

        $context = $request->getContext();
        $submissionId = (int) $request->getUserVar('submissionId');
        $feeType = (int) $request->getUserVar('feeType');

        if (!$submissionId || !$context || !$request->checkCSRF()) {
            $this->notify($user->getId(), Notification::NOTIFICATION_TYPE_ERROR, __('plugins.generic.paymentStatus.error.invalidRequest'));
            $request->redirect(null, 'paymentStatus');
            return;
        }

        $contextId = (int) $context->getId();
        $featureSettings = PaymentStatusService::getFeatureSettings($this->plugin, $contextId);
        $service = new PaymentStatusService();
        $canPay = $service->isAuthorOfSubmission($contextId, (int) $user->getId(), $submissionId)
            || $this->canManagePayments($user, $contextId, $featureSettings['allowSubEditorAccess']);

        if (!$canPay) {
            $this->notify($user->getId(), Notification::NOTIFICATION_TYPE_ERROR, __('plugins.generic.paymentStatus.error.accessDenied'));
            $request->redirect(null, 'paymentStatus');
            return;
        }

        $paymentManager = Application::get()->getPaymentManager($context);
        $feeTypes = PaymentStatusService::getFeeTypes();
        $feeSettings = [
            OJSPaymentManager::PAYMENT_TYPE_SUBMISSION => ['enabled' => 'submissionFeeEnabled', 'amount' => 'submissionFee'],
            PaymentManager::PAYMENT_TYPE_PUBLICATION => ['enabled' => 'publicationFeeEnabled', 'amount' => 'publicationFee'],
            OJSPaymentManager::PAYMENT_TYPE_FASTTRACK => ['enabled' => 'fastTrackFeeEnabled', 'amount' => 'fastTrackFee'],
        ];

        if (!isset($feeTypes[$feeType], $feeSettings[$feeType]) || !$paymentManager->isConfigured()) {
            $this->notify($user->getId(), Notification::NOTIFICATION_TYPE_ERROR, __('plugins.generic.paymentStatus.error.paymentUnavailable'));
            $request->redirect(null, 'paymentStatus');
            return;
        }

        $queued = $service->findQueuedPayment($contextId, $feeType, $submissionId);
        if ($queued) {
            $request->redirect(null, 'payment', 'pay', [$queued['id']]);
            return;
        }

        if ($service->hasCompletedPayment($contextId, $feeType, $submissionId)
            || $service->isFeeWaived($feeTypes[$feeType]['waiverIndex'], $submissionId)) {
            $request->redirect(null, 'paymentStatus');
            return;
        }

        $fee = $feeSettings[$feeType];
        $amount = (float) $context->getData($fee['amount']);
        if (!$context->getData($fee['enabled']) || $amount <= 0) {
            $this->notify($user->getId(), Notification::NOTIFICATION_TYPE_ERROR, __('plugins.generic.paymentStatus.error.paymentUnavailable'));
            $request->redirect(null, 'paymentStatus');
            return;
        }

        $queuedPayment = $paymentManager->createQueuedPayment(
            $request,
            $feeType,
            $user->getId(),
            $submissionId,
            $amount,
            $context->getData('currency') ?: 'USD'
        );

        $queuedPayment = $paymentManager->queuePayment($queuedPayment);
        if (!$queuedPayment) {
            $this->notify($user->getId(), Notification::NOTIFICATION_TYPE_ERROR, __('plugins.generic.paymentStatus.error.paymentUnavailable'));
            $request->redirect(null, 'paymentStatus');
            return;
        }

        $request->redirect(null, 'payment', 'pay', [$queuedPayment->getId()]);
    }

    /**
     * Receive manual payment proof, store permanently in files_dir, and email recipients.
     */
    public function submitProof($args, $request)
    {
        $user = $request->getUser();
        $context = $request->getContext();
        $queuedPaymentId = (int) $request->getUserVar('queuedPaymentId');

        if (!$user || !$context || !$queuedPaymentId || !$request->checkCSRF()) {
            if ($user) {
                $this->notify($user->getId(), Notification::NOTIFICATION_TYPE_ERROR, __('plugins.generic.paymentStatus.error.invalidRequest'));
            }
            $request->redirect(null, 'paymentStatus');
            return;
        }

        $contextId = (int) $context->getId();
        $featureSettings = PaymentStatusService::getFeatureSettings($this->plugin, $contextId);
        $queuedPaymentDao = DAORegistry::getDAO('QueuedPaymentDAO');
        $queuedPayment = $queuedPaymentDao->getById($queuedPaymentId);
        $submissionId = $queuedPayment ? (int) $queuedPayment->getAssocId() : 0;

        $service = new PaymentStatusService();
        $canSubmit = $submissionId > 0 && (
            $service->isAuthorOfSubmission($contextId, (int) $user->getId(), $submissionId)
            || $this->canManagePayments($user, $contextId, $featureSettings['allowSubEditorAccess'])
        );

        if (!$queuedPayment || !$canSubmit || (int) $queuedPayment->getContextId() !== $contextId) {
            $this->notify($user->getId(), Notification::NOTIFICATION_TYPE_ERROR, __('plugins.generic.paymentStatus.error.accessDenied'));
            $request->redirect(null, 'paymentStatus');
            return;
        }

        $fileName = 'paymentProof';
        $uploadError = $_FILES[$fileName]['error'] ?? UPLOAD_ERR_NO_FILE;
        $fileSize = (int) ($_FILES[$fileName]['size'] ?? 0);
        $fileManager = new TemporaryFileManager();
        $allowedTypes = ['application/pdf', 'image/jpeg', 'image/png'];
        $maxSize = 10 * 1024 * 1024;
        $filePath = $fileManager->getUploadedFilePath($fileName);
        $mimeType = ($filePath && is_file($filePath)) ? (new \finfo(FILEINFO_MIME_TYPE))->file($filePath) : false;

        if ($uploadError !== UPLOAD_ERR_OK || !$filePath || !$fileManager->uploadedFileExists($fileName) ||
            $fileSize <= 0 || $fileSize > $maxSize || !in_array($mimeType, $allowedTypes, true)) {
            $this->notify($user->getId(), Notification::NOTIFICATION_TYPE_ERROR, __('plugins.generic.paymentStatus.proofInvalidFile'));
            $request->redirect(null, 'paymentStatus');
            return;
        }

        $temporaryFile = $fileManager->handleUpload($fileName, $user->getId());
        if (!$temporaryFile) {
            $this->notify($user->getId(), Notification::NOTIFICATION_TYPE_ERROR, __('plugins.generic.paymentStatus.proofUploadFailed'));
            $request->redirect(null, 'paymentStatus');
            return;
        }

        $payerName = (string) $request->getUserVar('payerName');
        $transactionRef = (string) $request->getUserVar('transactionRef');
        $paymentDate = (string) $request->getUserVar('paymentDate');

        try {
            $storedTempPath = $temporaryFile->getFilePath();
            $service->storeProofFile(
                $contextId,
                $submissionId,
                $queuedPaymentId,
                (int) $user->getId(),
                $storedTempPath,
                $temporaryFile->getOriginalFileName(),
                (string) $mimeType,
                $fileSize,
                $payerName,
                $transactionRef,
                $paymentDate
            );

            $recipients = $this->getPaymentManagerRecipients($contextId);
            if ($recipients) {
                $mailable = new ManualPaymentNotify($context, $queuedPayment);
                $template = Repo::emailTemplate()->getByKey($contextId, $mailable::getEmailTemplateKey());
                $locale = $context->getPrimaryLocale();
                $subject = $template?->getLocalizedData('subject', $locale)
                    ?: __('plugins.generic.paymentStatus.proofEmailFallbackSubject', ['submissionId' => $submissionId]);
                $body = $template?->getLocalizedData('body', $locale)
                    ?: __('plugins.generic.paymentStatus.proofEmailFallbackBody', [
                        'submissionId' => $submissionId,
                        'userName' => $user->getFullName(),
                    ]);

                $extraLines = [];
                if (trim($payerName) !== '') {
                    $extraLines[] = __('plugins.generic.paymentStatus.proof.payerName') . ': ' . htmlspecialchars(trim($payerName), ENT_QUOTES, 'UTF-8');
                }
                if (trim($transactionRef) !== '') {
                    $extraLines[] = __('plugins.generic.paymentStatus.proof.transactionRef') . ': ' . htmlspecialchars(trim($transactionRef), ENT_QUOTES, 'UTF-8');
                }
                if ($sanitizedDate = PaymentStatusService::sanitizeDate($paymentDate)) {
                    $extraLines[] = __('plugins.generic.paymentStatus.proof.paymentDate') . ': ' . $sanitizedDate;
                }
                if ($extraLines) {
                    $body .= '<p>' . implode('<br>', $extraLines) . '</p>';
                }

                $mailable->sender($user)
                    ->subject($subject)
                    ->body($body)
                    ->attachTemporaryFile((string) $temporaryFile->getId(), $temporaryFile->getOriginalFileName(), $user->getId());
                foreach ($recipients as $recipient) {
                    $mailable->to($recipient->getEmail(), $recipient->getFullName(true, false, $locale));
                }
                Mail::send($mailable);
            }

            $this->notify($user->getId(), Notification::NOTIFICATION_TYPE_SUCCESS, __('plugins.generic.paymentStatus.proofSubmittedSuccess'));
        } catch (\Throwable $e) {
            error_log('PaymentStatusHandler::submitProof error: ' . $e->getMessage());
            $this->notify($user->getId(), Notification::NOTIFICATION_TYPE_WARNING, __('plugins.generic.paymentStatus.proofSavedEmailFailed'));
        } finally {
            $fileManager->deleteById($temporaryFile->getId(), $user->getId());
        }

        $request->redirect(null, 'paymentStatus');
    }

    /**
     * Download a permanently stored proof-of-payment file.
     */
    public function downloadProof($args, $request)
    {
        $user = $request->getUser();
        $context = $request->getContext();
        $proofId = (int) $request->getUserVar('proofId');
        if (!$user || !$context || !$proofId) {
            $request->redirect(null, 'paymentStatus');
            return;
        }

        $contextId = (int) $context->getId();
        $featureSettings = PaymentStatusService::getFeatureSettings($this->plugin, $contextId);
        $service = new PaymentStatusService();
        $proof = $service->getProofRecord($contextId, $proofId);
        if (!$proof) {
            $request->redirect(null, 'paymentStatus');
            return;
        }

        $canView = $this->canManagePayments($user, $contextId, $featureSettings['allowSubEditorAccess'])
            || $service->isAuthorOfSubmission($contextId, (int) $user->getId(), (int) $proof->submission_id);

        if (!$canView) {
            $this->notify($user->getId(), Notification::NOTIFICATION_TYPE_ERROR, __('plugins.generic.paymentStatus.error.accessDenied'));
            $request->redirect(null, 'paymentStatus');
            return;
        }

        $absPath = $service->resolveProofAbsolutePath((string) $proof->stored_path);
        if (!$absPath) {
            $this->notify($user->getId(), Notification::NOTIFICATION_TYPE_ERROR, __('plugins.generic.paymentStatus.proofFileMissing'));
            $request->redirect(null, 'paymentStatus');
            return;
        }

        $downloadName = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $proof->file_name) ?: 'proof';
        header('Content-Type: ' . ($proof->mime_type ?: 'application/octet-stream'));
        header('Content-Disposition: inline; filename="' . $downloadName . '"');
        header('Content-Length: ' . filesize($absPath));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        readfile($absPath);
        exit;
    }

    /**
     * Manager action: verify or reject an uploaded payment proof and notify the submitting user.
     */
    public function reviewProof($args, $request): JSONMessage
    {
        $user = $request->getUser();
        $context = $request->getContext();
        if (!$user || !$context || !$request->checkCSRF()) {
            return new JSONMessage(false, __('plugins.generic.paymentStatus.error.invalidRequest'));
        }

        $contextId = (int) $context->getId();
        $featureSettings = PaymentStatusService::getFeatureSettings($this->plugin, $contextId);
        if (!$this->canManagePayments($user, $contextId, $featureSettings['allowSubEditorAccess'])) {
            return new JSONMessage(false, __('plugins.generic.paymentStatus.error.accessDenied'));
        }

        $proofId = (int) $request->getUserVar('proofId');
        $decision = (string) $request->getUserVar('decision');
        $note = (string) $request->getUserVar('note');

        $service = new PaymentStatusService();
        $proof = $service->getProofRecord($contextId, $proofId);
        if (!$proof || !$service->reviewProof($contextId, $proofId, $decision, $note, (int) $user->getId())) {
            return new JSONMessage(false, __('plugins.generic.paymentStatus.error.invalidRequest'));
        }

        $authorUser = Repo::user()->get((int) $proof->user_id);
        if ($authorUser && $authorUser->getEmail()) {
            $statusWord = $decision === PaymentStatusService::PROOF_STATUS_VERIFIED
                ? __('plugins.generic.paymentStatus.proofStatus.verified')
                : __('plugins.generic.paymentStatus.proofStatus.rejected');
            $subject = __('plugins.generic.paymentStatus.email.proofReviewedSubject', [
                'submissionId' => (int) $proof->submission_id,
                'status' => $statusWord,
            ]);
            $body = '<p>' . htmlspecialchars(__('plugins.generic.paymentStatus.email.proofReviewedBody', [
                'submissionId' => (int) $proof->submission_id,
                'status' => $statusWord,
            ]), ENT_QUOTES, 'UTF-8') . '</p>';
            if (trim($note) !== '') {
                $body .= '<p><strong>' . htmlspecialchars(__('plugins.generic.paymentStatus.proof.reviewerNote'), ENT_QUOTES, 'UTF-8') . ':</strong> '
                    . htmlspecialchars(trim($note), ENT_QUOTES, 'UTF-8') . '</p>';
            }
            $this->sendPlainEmail($context, $user, [$authorUser], $subject, $body);
        }

        return new JSONMessage(true, ['message' => __('plugins.generic.paymentStatus.proofReviewedSuccess')]);
    }

    /**
     * Manager action: confirm a queued payment as PAID (creates completed payment and removes queue item).
     */
    public function confirmPayment($args, $request): JSONMessage
    {
        $user = $request->getUser();
        $context = $request->getContext();
        if (!$user || !$context || !$request->checkCSRF()) {
            return new JSONMessage(false, __('plugins.generic.paymentStatus.error.invalidRequest'));
        }

        $contextId = (int) $context->getId();
        $featureSettings = PaymentStatusService::getFeatureSettings($this->plugin, $contextId);
        if (!$this->canManagePayments($user, $contextId, $featureSettings['allowSubEditorAccess'])) {
            return new JSONMessage(false, __('plugins.generic.paymentStatus.error.accessDenied'));
        }

        $queuedPaymentId = (int) $request->getUserVar('queuedPaymentId');
        $methodName = trim((string) ($request->getUserVar('paymentMethod') ?: 'ManualPayment'));
        $methodName = preg_replace('/[^A-Za-z0-9_-]+/', '', $methodName) ?: 'ManualPayment';

        $ok = (new PaymentStatusService())->confirmQueuedPayment($request, $context, $queuedPaymentId, (int) $user->getId(), $methodName);
        if (!$ok) {
            return new JSONMessage(false, __('plugins.generic.paymentStatus.error.paymentUnavailable'));
        }

        return new JSONMessage(true, ['message' => __('plugins.generic.paymentStatus.confirmPaymentSuccess')]);
    }

    /**
     * Manager action: mark a fee as waived or remove waiver.
     */
    public function toggleWaiver($args, $request): JSONMessage
    {
        $user = $request->getUser();
        $context = $request->getContext();
        if (!$user || !$context || !$request->checkCSRF()) {
            return new JSONMessage(false, __('plugins.generic.paymentStatus.error.invalidRequest'));
        }

        $contextId = (int) $context->getId();
        $featureSettings = PaymentStatusService::getFeatureSettings($this->plugin, $contextId);
        if (!$this->canManagePayments($user, $contextId, $featureSettings['allowSubEditorAccess'])) {
            return new JSONMessage(false, __('plugins.generic.paymentStatus.error.accessDenied'));
        }

        $submissionId = (int) $request->getUserVar('submissionId');
        $feeType = (int) $request->getUserVar('feeType');
        $waive = (bool) $request->getUserVar('waive');

        $submission = Repo::submission()->get($submissionId);
        if (!$submission || (int) $submission->getData('contextId') !== $contextId) {
            return new JSONMessage(false, __('plugins.generic.paymentStatus.error.invalidRequest'));
        }

        if (!(new PaymentStatusService())->setFeeWaiver($submissionId, $feeType, $waive)) {
            return new JSONMessage(false, __('plugins.generic.paymentStatus.error.invalidRequest'));
        }

        $msgKey = $waive ? 'plugins.generic.paymentStatus.waiverAppliedSuccess' : 'plugins.generic.paymentStatus.waiverRemovedSuccess';
        return new JSONMessage(true, ['message' => __($msgKey)]);
    }

    /**
     * Manager action: send a payment reminder email to the submission's assigned authors.
     */
    public function sendReminder($args, $request): JSONMessage
    {
        $user = $request->getUser();
        $context = $request->getContext();
        if (!$user || !$context || !$request->checkCSRF()) {
            return new JSONMessage(false, __('plugins.generic.paymentStatus.error.invalidRequest'));
        }

        $contextId = (int) $context->getId();
        $featureSettings = PaymentStatusService::getFeatureSettings($this->plugin, $contextId);
        if (!$this->canManagePayments($user, $contextId, $featureSettings['allowSubEditorAccess'])) {
            return new JSONMessage(false, __('plugins.generic.paymentStatus.error.accessDenied'));
        }

        $submissionId = (int) $request->getUserVar('submissionId');
        $feeType = (int) $request->getUserVar('feeType');
        $submission = Repo::submission()->get($submissionId);
        if (!$submission || (int) $submission->getData('contextId') !== $contextId) {
            return new JSONMessage(false, __('plugins.generic.paymentStatus.error.invalidRequest'));
        }

        $authors = $this->getSubmissionAuthorUsers($submissionId);
        if (!$authors) {
            return new JSONMessage(false, __('plugins.generic.paymentStatus.error.noAuthorsFound'));
        }

        $queued = (new PaymentStatusService())->findQueuedPayment($contextId, $feeType, $submissionId);
        $feeTypes = PaymentStatusService::getFeeTypes();
        $feeLabel = isset($feeTypes[$feeType]) ? __($feeTypes[$feeType]['labelKey']) : __('plugins.generic.paymentStatus.feeType');
        $currency = $queued['currency'] ?? ($context->getData('currency') ?: 'USD');
        $amount = isset($queued['amount']) ? number_format((float) $queued['amount'], 2) : '0.00';
        $paymentUrl = Application::get()->getDispatcher()->url($request, Application::ROUTE_PAGE, $context->getPath(), 'paymentStatus');

        $subject = __('plugins.generic.paymentStatus.email.reminderSubject', [
            'submissionId' => $submissionId,
            'journalName' => $context->getLocalizedName(),
        ]);
        $body = '<p>' . htmlspecialchars(__('plugins.generic.paymentStatus.email.reminderBody', [
            'submissionId' => $submissionId,
            'title' => (string) $submission->getLocalizedTitle(),
            'feeType' => $feeLabel,
            'amount' => $currency . ' ' . $amount,
        ]), ENT_QUOTES, 'UTF-8') . '</p>'
            . '<p><a href="' . htmlspecialchars($paymentUrl, ENT_QUOTES, 'UTF-8') . '">'
            . htmlspecialchars(__('plugins.generic.paymentStatus.pageTitle'), ENT_QUOTES, 'UTF-8') . '</a></p>';

        $sent = $this->sendPlainEmail($context, $user, $authors, $subject, $body);
        if (!$sent) {
            return new JSONMessage(false, __('plugins.generic.paymentStatus.error.emailFailed'));
        }

        return new JSONMessage(true, ['message' => __('plugins.generic.paymentStatus.reminderSentSuccess')]);
    }

    /**
     * Author action: request a fee waiver with a justification note emailed to journal managers.
     */
    public function requestWaiver($args, $request): JSONMessage
    {
        $user = $request->getUser();
        $context = $request->getContext();
        if (!$user || !$context || !$request->checkCSRF()) {
            return new JSONMessage(false, __('plugins.generic.paymentStatus.error.invalidRequest'));
        }

        $contextId = (int) $context->getId();
        $featureSettings = PaymentStatusService::getFeatureSettings($this->plugin, $contextId);
        if (!$featureSettings['enableWaiverRequests']) {
            return new JSONMessage(false, __('plugins.generic.paymentStatus.error.accessDenied'));
        }

        $submissionId = (int) $request->getUserVar('submissionId');
        $feeType = (int) $request->getUserVar('feeType');
        $reason = trim((string) $request->getUserVar('reason'));
        if ($reason === '') {
            return new JSONMessage(false, __('plugins.generic.paymentStatus.waiverReasonRequired'));
        }

        $service = new PaymentStatusService();
        if (!$service->isAuthorOfSubmission($contextId, (int) $user->getId(), $submissionId)
            && !$this->canManagePayments($user, $contextId, $featureSettings['allowSubEditorAccess'])) {
            return new JSONMessage(false, __('plugins.generic.paymentStatus.error.accessDenied'));
        }

        $recipients = $this->getPaymentManagerRecipients($contextId);
        if (!$recipients) {
            return new JSONMessage(false, __('plugins.generic.paymentStatus.proofNoRecipients'));
        }

        $feeTypes = PaymentStatusService::getFeeTypes();
        $feeLabel = isset($feeTypes[$feeType]) ? __($feeTypes[$feeType]['labelKey']) : __('plugins.generic.paymentStatus.feeType');
        $subject = __('plugins.generic.paymentStatus.email.waiverRequestSubject', ['submissionId' => $submissionId]);
        $body = '<p>' . htmlspecialchars(__('plugins.generic.paymentStatus.email.waiverRequestBody', [
            'submissionId' => $submissionId,
            'userName' => $user->getFullName(),
            'userEmail' => $user->getEmail(),
            'feeType' => $feeLabel,
        ]), ENT_QUOTES, 'UTF-8') . '</p>'
            . '<p>' . nl2br(htmlspecialchars($reason, ENT_QUOTES, 'UTF-8')) . '</p>';

        if (!$this->sendPlainEmail($context, $user, $recipients, $subject, $body)) {
            return new JSONMessage(false, __('plugins.generic.paymentStatus.error.emailFailed'));
        }

        return new JSONMessage(true, ['message' => __('plugins.generic.paymentStatus.waiverRequestSent')]);
    }

    /**
     * Manager action: create or update a journal payment method card.
     */
    public function savePaymentMethod($args, $request): JSONMessage
    {
        $user = $request->getUser();
        $context = $request->getContext();
        if (!$user || !$context || !$request->isPost() || !$request->checkCSRF()) {
            return new JSONMessage(false, __('plugins.generic.paymentStatus.error.invalidRequest'));
        }

        $contextId = (int) $context->getId();
        $featureSettings = PaymentStatusService::getFeatureSettings($this->plugin, $contextId);
        if (!$this->canManagePayments($user, $contextId, $featureSettings['allowSubEditorAccess'])) {
            return new JSONMessage(false, __('plugins.generic.paymentStatus.error.accessDenied'));
        }

        $title = trim((string) $request->getUserVar('title'));
        if ($title === '') {
            return new JSONMessage(false, __('plugins.generic.paymentStatus.methods.titleRequired'));
        }

        $actionUrl = trim((string) $request->getUserVar('actionUrl'));
        if ($actionUrl !== '') {
            $scheme = strtolower((string) parse_url($actionUrl, PHP_URL_SCHEME));
            if (!filter_var($actionUrl, FILTER_VALIDATE_URL) || !in_array($scheme, ['http', 'https'], true)) {
                return new JSONMessage(false, __('plugins.generic.paymentStatus.methods.invalidUrl'));
            }
        }

        $fieldsRaw = json_decode((string) $request->getUserVar('fieldsJson'), true);
        $fields = is_array($fieldsRaw) ? $fieldsRaw : [];

        $methods = PaymentStatusService::savePaymentMethod($this->plugin, $contextId, [
            'id' => (string) $request->getUserVar('id'),
            'type' => (string) $request->getUserVar('type'),
            'title' => $title,
            'subtitle' => (string) $request->getUserVar('subtitle'),
            'badge' => (string) $request->getUserVar('badge'),
            'actionUrl' => $actionUrl,
            'actionLabel' => (string) $request->getUserVar('actionLabel'),
            'fields' => $fields,
        ]);

        return new JSONMessage(true, [
            'message' => __('plugins.generic.paymentStatus.methods.saved'),
            'paymentMethods' => $methods,
        ]);
    }

    /**
     * Manager action: delete a journal payment method card.
     */
    public function deletePaymentMethod($args, $request): JSONMessage
    {
        $user = $request->getUser();
        $context = $request->getContext();
        if (!$user || !$context || !$request->isPost() || !$request->checkCSRF()) {
            return new JSONMessage(false, __('plugins.generic.paymentStatus.error.invalidRequest'));
        }

        $contextId = (int) $context->getId();
        $featureSettings = PaymentStatusService::getFeatureSettings($this->plugin, $contextId);
        if (!$this->canManagePayments($user, $contextId, $featureSettings['allowSubEditorAccess'])) {
            return new JSONMessage(false, __('plugins.generic.paymentStatus.error.accessDenied'));
        }

        $id = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $request->getUserVar('id'));
        if ($id === '') {
            return new JSONMessage(false, __('plugins.generic.paymentStatus.error.invalidRequest'));
        }

        $methods = PaymentStatusService::deletePaymentMethod($this->plugin, $contextId, $id);
        return new JSONMessage(true, [
            'message' => __('plugins.generic.paymentStatus.methods.deleted'),
            'paymentMethods' => $methods,
        ]);
    }

    /**
     * Stream a PDF receipt (PAID / WAIVED) or Pro-Forma Invoice (PENDING) via mPDF.
     */
    public function receipt($args, $request)
    {
        $user = $request->getUser();
        $context = $request->getContext();
        if (!$user || !$context) {
            $request->redirect(null, 'login');
            return;
        }

        $contextId = (int) $context->getId();
        $submissionId = (int) $request->getUserVar('submissionId');
        $feeType = (int) $request->getUserVar('feeType');

        $featureSettings = PaymentStatusService::getFeatureSettings($this->plugin, $contextId);
        $canManage = $this->canManagePayments($user, $contextId, $featureSettings['allowSubEditorAccess']);
        $service = new PaymentStatusService();

        if (!$canManage && !$service->isAuthorOfSubmission($contextId, (int) $user->getId(), $submissionId)) {
            $this->notify($user->getId(), Notification::NOTIFICATION_TYPE_ERROR, __('plugins.generic.paymentStatus.error.accessDenied'));
            $request->redirect(null, 'paymentStatus');
            return;
        }

        $scope = $canManage ? 'journal' : 'mine';
        $data = $service->getPaymentData($context, (int) $user->getId(), $scope, $request, $featureSettings['overdueDays']);
        $match = null;
        foreach ($data['records'] as $row) {
            if ((int) $row['submission_id'] === $submissionId && (int) $row['fee_type_id'] === $feeType) {
                $match = $row;
                break;
            }
        }

        if (!$match) {
            $request->redirect(null, 'paymentStatus');
            return;
        }

        $methodSettings = PaymentStatusService::getMethodSettings($this->plugin, $contextId);
        $paymentMethods = PaymentStatusService::getPaymentMethods($this->plugin, $contextId);
        $generatedAt = $this->formatDateTime($request, time());
        $generator = new ReceiptGenerator();

        $prefix = $match['status'] === 'PAID' ? 'receipt' : ($match['status'] === 'WAIVED' ? 'waiver' : 'invoice');
        $fileName = $prefix . '-' . $submissionId . '.pdf';
        $disposition = $request->getUserVar('download') ? 'attachment' : 'inline';

        try {
            $pdfBytes = $generator->generatePdf($context, $match, $methodSettings, $generatedAt, $paymentMethods);
            header('Content-Type: application/pdf');
            header('Content-Disposition: ' . $disposition . '; filename="' . $fileName . '"');
            header('Content-Length: ' . strlen($pdfBytes));
            header('Cache-Control: private, no-store');
            echo $pdfBytes;
        } catch (\Throwable $e) {
            error_log('PaymentStatusHandler::receipt PDF error: ' . $e->getMessage());
            header('Content-Type: text/html; charset=utf-8');
            echo $generator->renderHtml($context, $match, $methodSettings, $generatedAt, false, $paymentMethods);
        }
        exit;
    }

    /**
     * @return array<string, mixed>
     */
    protected function extractFilterParams($request): array
    {
        return [
            'status' => (string) $request->getUserVar('status'),
            'feeType' => (int) $request->getUserVar('feeType'),
            'paymentMethod' => (string) $request->getUserVar('paymentMethod'),
            'currency' => (string) $request->getUserVar('currency'),
            'dateFrom' => PaymentStatusService::sanitizeDate($request->getUserVar('dateFrom')),
            'dateTo' => PaymentStatusService::sanitizeDate($request->getUserVar('dateTo')),
            'overdueOnly' => (bool) $request->getUserVar('overdueOnly'),
            'searchPhrase' => (string) $request->getUserVar('searchPhrase'),
            'orderBy' => (string) ($request->getUserVar('orderBy') ?: 'submission_id'),
            'orderDirection' => strtoupper((string) ($request->getUserVar('orderDirection') ?: 'DESC')) === 'ASC' ? 'ASC' : 'DESC',
            'page' => max(1, (int) ($request->getUserVar('page') ?: 1)),
        ];
    }

    /**
     * Build the filtered/paginated payload for both index() initial state and data() AJAX reloads.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    protected function buildTablePayload(PaymentStatusService $service, array $data, array $filters, $request, string $scope): array
    {
        $filtered = $service->filterAndSort($data['records'], $filters);
        $total = count($filtered);
        $lastPage = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min((int) $filters['page'], $lastPage);
        $rows = array_values(array_slice($filtered, ($page - 1) * self::PER_PAGE, self::PER_PAGE));

        // Keep pending proof rows accessible to the upload panel across pages.
        $pendingProofRows = array_values(array_filter(
            $data['records'],
            fn ($row) => $row['status'] === 'PENDING' && !empty($row['queued_payment_id'])
        ));

        return [
            'scope' => $scope,
            'generatedAt' => $this->formatDateTime($request, time()),
            'rows' => $rows,
            'pendingRows' => $pendingProofRows,
            'total' => $total,
            'page' => $page,
            'lastPage' => $lastPage,
            'stats' => $data['stats'],
            'analytics' => $scope === 'journal' ? $data['analytics'] : null,
            'facets' => $data['facets'],
        ];
    }

    protected function canManagePayments($user, int $contextId, bool $allowSubEditor = false): bool
    {
        if (Validation::isSiteAdmin() || $user->hasRole([Role::ROLE_ID_MANAGER], $contextId)) {
            return true;
        }
        return $allowSubEditor && $user->hasRole([Role::ROLE_ID_SUB_EDITOR], $contextId);
    }

    protected function resolveScope($request, $user, int $contextId, bool $allowSubEditor = false): string
    {
        $requested = (string) $request->getUserVar('scope');
        if ($requested === 'journal' && $this->canManagePayments($user, $contextId, $allowSubEditor)) {
            return 'journal';
        }
        return 'mine';
    }

    /**
     * @return array<int, \PKP\user\User>
     */
    protected function getPaymentManagerRecipients(int $contextId): array
    {
        $recipients = [];
        $collector = Repo::user()->getCollector()
            ->filterByContextIds([$contextId])
            ->filterByRoleIds([Role::ROLE_ID_SUB_EDITOR, Role::ROLE_ID_SUBSCRIPTION_MANAGER]);
        foreach ($collector->getMany() as $recipient) {
            $recipients[$recipient->getId()] = $recipient;
        }

        if (!$recipients) {
            $managerCollector = Repo::user()->getCollector()
                ->filterByContextIds([$contextId])
                ->filterByRoleIds([Role::ROLE_ID_MANAGER]);
            foreach ($managerCollector->getMany() as $recipient) {
                $recipients[$recipient->getId()] = $recipient;
            }
        }

        return $recipients;
    }

    /**
     * @return array<int, \PKP\user\User>
     */
    protected function getSubmissionAuthorUsers(int $submissionId): array
    {
        $userIds = DB::table('stage_assignments as sa')
            ->join('user_groups as ug', 'sa.user_group_id', '=', 'ug.user_group_id')
            ->where('sa.submission_id', $submissionId)
            ->where('ug.role_id', Role::ROLE_ID_AUTHOR)
            ->distinct()
            ->pluck('sa.user_id');

        $users = [];
        foreach ($userIds as $uid) {
            $u = Repo::user()->get((int) $uid);
            if ($u && $u->getEmail()) {
                $users[$u->getId()] = $u;
            }
        }
        return $users;
    }

    /**
     * @param array<int, \PKP\user\User> $recipients
     */
    protected function sendPlainEmail($context, $sender, array $recipients, string $subject, string $body): bool
    {
        try {
            $locale = $context->getPrimaryLocale();
            $mailable = new Mailable([$context]);
            $mailable->from($context->getData('contactEmail') ?: $sender->getEmail(), $context->getData('contactName') ?: $sender->getFullName())
                ->replyTo($sender->getEmail(), $sender->getFullName(true, false, $locale))
                ->subject($subject)
                ->body($body);
            foreach ($recipients as $recipient) {
                $mailable->to($recipient->getEmail(), $recipient->getFullName(true, false, $locale));
            }
            Mail::send($mailable);
            return true;
        } catch (\Throwable $e) {
            error_log('PaymentStatusHandler::sendPlainEmail error: ' . $e->getMessage());
            return false;
        }
    }

    protected function getManualInstructions($context)
    {
        $manualPaymentPlugin = PluginRegistry::getPlugin('paymethod', 'ManualPayment');
        if (!$manualPaymentPlugin || !$context) {
            return null;
        }
        return $manualPaymentPlugin->getSetting($context->getId(), 'manualInstructions');
    }

    protected function formatDateTime($request, int $time): string
    {
        return date(PKPString::convertStrftimeFormat((string) $request->getContext()->getLocalizedDateTimeFormatShort()), $time);
    }

    protected function notify(int $userId, int $type, string $message): void
    {
        try {
            (new NotificationManager())->createTrivialNotification($userId, $type, ['contents' => $message]);
        } catch (\Throwable $e) {
            error_log('PaymentStatusHandler::notify error: ' . $e->getMessage());
        }
    }

    /**
     * Localized strings for the backend Vue component.
     *
     * @return array<string,string>
     */
    protected function getUiStrings(): array
    {
        $keys = [
            'tabRecords', 'tabAnalytics', 'tabGuidelines', 'overviewHeading', 'overviewNote', 'allRecords',
            'statusDistributionHeading', 'statusDistributionDescription', 'clearStatusFilter',
            'searchPlaceholder', 'recordsCount', 'pageOf', 'filtersClear', 'activeFilters',
            'filtersShow', 'filtersHide', 'filtersApply', 'dateFrom', 'dateTo', 'overdueOnly', 'overdueLabel',
            'paid', 'pending', 'waived', 'pendingPayment', 'totalAmountPaid',
            'submission', 'author', 'feeType', 'allFeeTypes', 'allMethods', 'allCurrencies',
            'paymentMethod', 'currency', 'amount', 'status', 'date', 'action',
            'payNow', 'completed', 'feeWaived', 'noPaymentRecordsDescription',
            'proofSectionTitle', 'proofSectionDescription', 'proofLabel', 'submitProof', 'proofSubmitted',
            'proof.payerName', 'proof.transactionRef', 'proof.paymentDate', 'proof.viewFile',
            'proof.verify', 'proof.reject', 'proofStatus.pending_review', 'proofStatus.verified', 'proofStatus.rejected',
            'manager.confirmPaid', 'manager.waiveFee', 'manager.removeWaiver', 'manager.sendReminder',
            'manager.confirmPaidPrompt', 'manager.rejectNotePrompt',
            'waiver.requestButton', 'waiver.reasonPrompt',
            'receipt.openReceipt', 'receipt.openInvoice',
            'analytics.kpisHeading', 'analytics.collectionRate', 'analytics.waiverRate',
            'analytics.avgDaysToPay', 'analytics.pendingVolume', 'analytics.overdueCount',
            'analytics.byFeeType', 'analytics.byMethod', 'analytics.byMonth', 'analytics.month', 'analytics.days',
            'paymentGuidelines', 'paymentGuideline', 'availablePaymentMethods',
            'bankTransfer', 'bankTransferDetails', 'onlinePayment', 'onlinePaymentDetails',
            'internationalTransfer', 'internationalTransferDetails', 'internationalProviders', 'noPaymentMethodConfigured',
            'paySecurelyWithPayPal', 'payPalCardsAlt', 'openPayPal',
            'name', 'accountName', 'bankName', 'branchName', 'accountNumber', 'swiftCode',
            'address', 'contactNumber', 'country', 'manualInstructionsHeading',
            'guidelines.stepsTitle', 'guidelines.step1Title', 'guidelines.step1Desc',
            'guidelines.step2Title', 'guidelines.step2Desc', 'guidelines.step3Title', 'guidelines.step3Desc',
            'guidelines.pendingHeading', 'guidelines.pendingNote', 'guidelines.goToProof', 'guidelines.copyRef',
            'guidelines.copy', 'guidelines.copied', 'guidelines.copyAll', 'guidelines.copyLink',
            'guidelines.billingHeading', 'guidelines.billingNote', 'guidelines.policyHeading',
            'guidelines.waiversEnabledNote', 'guidelines.waiversDisabledNote', 'guidelines.proofFormatsNote',
            'guidelines.cardsSupported',
            'methods.addButton', 'methods.editButton', 'methods.deleteButton', 'methods.addTitle',
            'methods.editTitle', 'methods.deleteConfirm', 'methods.saved', 'methods.deleted',
            'methods.titleRequired', 'methods.invalidUrl', 'methods.typeLabel', 'methods.typeBank',
            'methods.typeOnline', 'methods.typeInternational', 'methods.typeCustom',
            'methods.titleLabel', 'methods.titlePlaceholder', 'methods.badgeLabel', 'methods.badgePlaceholder',
            'methods.subtitleLabel', 'methods.subtitlePlaceholder', 'methods.actionUrlLabel',
            'methods.actionUrlPlaceholder', 'methods.actionLabelLabel', 'methods.actionLabelPlaceholder',
            'methods.fieldsHeading', 'methods.addField', 'methods.removeField',
            'methods.fieldLabelPlaceholder', 'methods.fieldValuePlaceholder',
            'methods.fieldCopyable', 'methods.fieldMono', 'methods.save', 'methods.saving',
            'scopeMine', 'scopeJournal', 'generatedAt', 'export', 'exportTitle', 'exportFormat', 'download',
            'loadError', 'retry', 'openSubmission', 'daysPending',
        ];
        $strings = [];
        foreach ($keys as $key) {
            $strings[$key] = __('plugins.generic.paymentStatus.' . $key);
        }
        $strings['cancel'] = __('common.cancel');
        return $strings;
    }
}
