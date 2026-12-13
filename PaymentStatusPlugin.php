<?php

namespace APP\plugins\generic\paymentStatus;

use APP\core\Application;
use APP\plugins\generic\paymentStatus\classes\form\PaymentStatusSettingsForm;
use APP\plugins\generic\paymentStatus\classes\migration\PaymentStatusInstallMigration;
use APP\plugins\generic\paymentStatus\classes\PaymentStatusService;
use APP\template\TemplateManager;
use Illuminate\Support\Facades\Schema;
use PKP\core\JSONMessage;
use PKP\linkAction\LinkAction;
use PKP\linkAction\request\AjaxModal;
use PKP\plugins\GenericPlugin;
use PKP\plugins\Hook;
use PKP\security\Role;
use PKP\security\Validation;

class PaymentStatusPlugin extends GenericPlugin {

    private static bool $schemaChecked = false;

    /**
     * @copydoc Plugin::register()
     */
    public function register($category, $path, $mainContextId = null) {
        $success = parent::register($category, $path, $mainContextId);

        if ($success && $this->getEnabled($mainContextId)) {
            $this->ensureTablesExist();
            Hook::add('LoadHandler', [$this, 'callbackLoadHandler']);
            Hook::add('TemplateManager::setupBackendPage', [$this, 'addSidebarLink']);
        }

        return $success;
    }

    /**
     * @copydoc Plugin::getInstallMigration()
     */
    public function getInstallMigration()
    {
        return new PaymentStatusInstallMigration();
    }

    /**
     * Self-healing migration check for installations where the plugin was enabled prior to adding the proofs table.
     */
    protected function ensureTablesExist(): void
    {
        if (self::$schemaChecked) {
            return;
        }
        self::$schemaChecked = true;
        try {
            if (!Schema::hasTable('payment_status_proofs')) {
                (new PaymentStatusInstallMigration())->up();
            }
        } catch (\Throwable $e) {
            error_log('PaymentStatusPlugin::ensureTablesExist error: ' . $e->getMessage());
        }
    }

    /**
     * Hook callback: Handle page requests for paymentStatus
     */
    public function callbackLoadHandler($hookName, $args) {
        $page = &$args[0];

        if ($page === 'paymentStatus') {
            require_once(__DIR__ . '/PaymentStatusHandler.php');
            $args[3] = new PaymentStatusHandler($this);
            return true;
        }

        return false;
    }

    /**
     * Hook callback: Add Payment Status link to the OJS 3.5 backend sidebar menu.
     */
    public function addSidebarLink($hookName, $args) {
        $request = Application::get()->getRequest();
        $context = $request->getContext();
        $user = $request->getUser();
        if (!$context || !$user) {
            return false;
        }

        $templateManager = TemplateManager::getManager($request);
        $menu = $templateManager->getState('menu');
        if (!is_array($menu)) {
            return false;
        }

        $featureSettings = PaymentStatusService::getFeatureSettings($this, (int) $context->getId());
        $allowedRoles = [Role::ROLE_ID_AUTHOR, Role::ROLE_ID_MANAGER];
        if ($featureSettings['allowSubEditorAccess']) {
            $allowedRoles[] = Role::ROLE_ID_SUB_EDITOR;
        }

        $hasAccess = $user->hasRole($allowedRoles, $context->getId())
            || Validation::isSiteAdmin()
            || isset($menu['mySubmissions']);
        if (!$hasAccess) {
            return false;
        }

        $dispatcher = Application::get()->getDispatcher();
        $paymentStatusUrl = $dispatcher->url(
            $request,
            Application::ROUTE_PAGE,
            $context->getPath(),
            'paymentStatus'
        );

        $router = $request->getRouter();
        $currentPage = method_exists($router, 'getRequestedPage')
            ? $router->getRequestedPage($request)
            : '';

        $label = __('plugins.generic.paymentStatus.pageTitle');
        if (!$label || str_starts_with($label, '##')) {
            $label = 'Payment Status';
        }

        $paymentStatusItem = [
            'name' => $label,
            'url' => $paymentStatusUrl,
            'isCurrent' => ($currentPage === 'paymentStatus'),
            'icon' => 'Payment',
        ];

        $pendingCount = $this->getPendingPaymentCount($context);
        if ($pendingCount > 0) {
            $paymentStatusItem['badge'] = [
                'slot' => $pendingCount > 99 ? '99+' : (string) $pendingCount,
                'colorVariant' => 'negative-bg',
                'sizeVariant' => 'compact',
            ];
        }

        $pluginPath = $this->getPluginPath();
        $cssPath = $pluginPath . '/assets/css/paymentStatus.css';
        $cssVersion = is_file($cssPath) ? ('?v=' . filemtime($cssPath)) : '';
        $templateManager->addStyleSheet(
            'paymentStatusCss',
            $request->getBaseUrl() . '/' . $cssPath . $cssVersion,
            ['contexts' => 'backend']
        );

        $menuKeys = array_keys($menu);
        $insertAfterKey = array_search('admin', $menuKeys, true);
        if ($insertAfterKey === false) {
            $insertAfterKey = array_search('mySubmissions', $menuKeys, true);
        }

        if ($insertAfterKey === false) {
            $menu['paymentStatus'] = $paymentStatusItem;
        } else {
            $menu = array_slice($menu, 0, $insertAfterKey + 1, true)
                + ['paymentStatus' => $paymentStatusItem]
                + array_slice($menu, $insertAfterKey + 1, null, true);
        }

        $templateManager->setState(['menu' => $menu]);

        return false;
    }

    /**
     * @copydoc Plugin::getActions()
     */
    public function getActions($request, $verb)
    {
        $router = $request->getRouter();
        return array_merge(
            $this->getEnabled() ? [
                new LinkAction(
                    'settings',
                    new AjaxModal(
                        $router->url($request, null, null, 'manage', null, [
                            'verb' => 'settings',
                            'plugin' => $this->getName(),
                            'category' => 'generic',
                        ]),
                        $this->getDisplayName()
                    ),
                    __('manager.plugins.settings'),
                    null
                ),
            ] : [],
            parent::getActions($request, $verb)
        );
    }

    /**
     * @copydoc Plugin::manage()
     */
    public function manage($args, $request)
    {
        switch ($request->getUserVar('verb')) {
            case 'settings':
                $context = $request->getContext();
                if (!$context) {
                    return new JSONMessage(false);
                }

                $form = new PaymentStatusSettingsForm($this, (int) $context->getId());
                if ($request->getUserVar('save')) {
                    $form->readInputData();
                    if ($form->validate()) {
                        $form->execute();
                        return new JSONMessage(true);
                    }
                } else {
                    $form->initData();
                }

                return new JSONMessage(true, $form->fetch($request));
        }

        return parent::manage($args, $request);
    }

    protected function getPendingPaymentCount($context): int
    {
        $user = Application::get()->getRequest()->getUser();
        if (!$context || !$user) {
            return 0;
        }

        try {
            return (new PaymentStatusService())->getPendingCountForUser($context, (int) $user->getId());
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * Get the display name of this plugin.
     */
    public function getDisplayName() {
        return __("plugins.generic.paymentStatus.displayName") ?: "Payment Status Plugin";
    }

    /**
     * Get the description of this plugin.
     */
    public function getDescription() {
        return __("plugins.generic.paymentStatus.description") ?: "Allows authors to view pending, paid, and waived payment statuses and pay submission fees directly from their author dashboard.";
    }
}

if (!class_exists('PaymentStatusPlugin')) {
    class_alias(\APP\plugins\generic\paymentStatus\PaymentStatusPlugin::class, 'PaymentStatusPlugin');
}
