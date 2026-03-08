<?php
/**
 * SC Replace Text - PrestaShop 8 Module
 *
 * @author    Scriptami
 * @copyright Scriptami
 * @license   Academic Free License version 3.0
 */

declare(strict_types=1);

namespace ScReplaceText\Controller\Admin;

use PrestaShopBundle\Controller\Admin\FrameworkBundleAdminController;
use PrestaShopBundle\Security\Annotation\AdminSecurity;
use ScReplaceText\Service\ReplaceTextConfig;
use ScReplaceText\Service\ReplaceTextService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Controller for the SC Replace Text admin interface.
 *
 * Actions:
 *   - indexAction  : main form (GET/POST config save) + preset selector
 *   - previewAction: dry-run showing what would be replaced (POST)
 *   - applyAction  : execute replacement with backup (POST + CSRF)
 *   - backupsAction: list all backup operations
 *   - restoreAction: restore a specific backup operation (POST + CSRF)
 *   - deleteBackupAction: delete a backup operation without restoring (POST + CSRF)
 */
class ReplaceTextController extends FrameworkBundleAdminController
{
    private const CSRF_TOKEN_ID = 'sc_replace_text';

    public function __construct(
        private ReplaceTextService $replaceTextService,
        private ReplaceTextConfig $replaceTextConfig,
        private CsrfTokenManagerInterface $csrfTokenManager
    ) {
    }

    /**
     * @AdminSecurity(
     *     "is_granted('read', request.get('_legacy_controller'))",
     *     message="You do not have permission to access this.",
     *     redirectRoute="admin_dashboard"
     * )
     */
    public function indexAction(Request $request): Response
    {
        if ($request->isMethod('POST')) {
            return $this->handleConfigSave($request);
        }

        return $this->renderIndex();
    }

    /**
     * @AdminSecurity(
     *     "is_granted('read', request.get('_legacy_controller'))",
     *     message="You do not have permission to access this.",
     *     redirectRoute="admin_dashboard"
     * )
     */
    public function previewAction(Request $request): Response
    {
        $oldValue = trim((string) $request->request->get('old_value', ''));
        $newValue = trim((string) $request->request->get('new_value', ''));
        $label = trim((string) $request->request->get('label', ''));

        $result = $this->replaceTextService->preview($oldValue, $newValue);

        return $this->render(
            '@Modules/sc_replace_text/views/templates/admin/preview.html.twig',
            [
                'layoutTitle' => $this->trans('Preview Replace', 'Modules.Screplacetext.Admin'),
                'enableSidebar' => true,
                'help_link' => false,
                'result' => $result,
                'old_value' => $oldValue,
                'new_value' => $newValue,
                'label' => $label,
                'csrfToken' => $this->csrfTokenManager->getToken(self::CSRF_TOKEN_ID)->getValue(),
            ]
        );
    }

    /**
     * @AdminSecurity(
     *     "is_granted('update', request.get('_legacy_controller'))",
     *     message="You do not have permission to access this.",
     *     redirectRoute="admin_dashboard"
     * )
     */
    public function applyAction(Request $request): Response
    {
        $token = $request->request->get('_token', '');
        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken(self::CSRF_TOKEN_ID, $token))) {
            $this->addFlash('error', $this->trans('Invalid CSRF token', 'Modules.Screplacetext.Admin'));

            return $this->redirectToRoute('sc_replace_text_index');
        }

        $oldValue = trim((string) $request->request->get('old_value', ''));
        $newValue = trim((string) $request->request->get('new_value', ''));
        $label = trim((string) $request->request->get('label', ''));

        if ($oldValue === '' || $newValue === '') {
            $this->addFlash('error', $this->trans('Old value and new value are required.', 'Modules.Screplacetext.Admin'));

            return $this->redirectToRoute('sc_replace_text_index');
        }

        $result = $this->replaceTextService->apply($oldValue, $newValue, $label);

        return $this->render(
            '@Modules/sc_replace_text/views/templates/admin/result.html.twig',
            [
                'layoutTitle' => $this->trans('Replace Result', 'Modules.Screplacetext.Admin'),
                'enableSidebar' => true,
                'help_link' => false,
                'result' => $result,
                'old_value' => $oldValue,
                'new_value' => $newValue,
                'label' => $label,
            ]
        );
    }

    /**
     * @AdminSecurity(
     *     "is_granted('read', request.get('_legacy_controller'))",
     *     message="You do not have permission to access this.",
     *     redirectRoute="admin_dashboard"
     * )
     */
    public function backupsAction(): Response
    {
        $operations = $this->replaceTextService->getBackupOperations();

        // Annotate each operation with a large-restore warning flag
        $warningThreshold = 1000;
        foreach ($operations as &$op) {
            $op['large_restore'] = $op['rows'] > $warningThreshold;
        }
        unset($op);

        return $this->render(
            '@Modules/sc_replace_text/views/templates/admin/backups.html.twig',
            [
                'layoutTitle' => $this->trans('Backup Operations', 'Modules.Screplacetext.Admin'),
                'enableSidebar' => true,
                'help_link' => false,
                'operations' => $operations,
                'csrfToken' => $this->csrfTokenManager->getToken(self::CSRF_TOKEN_ID)->getValue(),
                'warning_threshold' => $warningThreshold,
            ]
        );
    }

    /**
     * @AdminSecurity(
     *     "is_granted('update', request.get('_legacy_controller'))",
     *     message="You do not have permission to access this.",
     *     redirectRoute="admin_dashboard"
     * )
     */
    public function restoreAction(Request $request, string $operationId): Response
    {
        $token = $request->request->get('_token', '');
        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken(self::CSRF_TOKEN_ID, $token))) {
            $this->addFlash('error', $this->trans('Invalid CSRF token', 'Modules.Screplacetext.Admin'));

            return $this->redirectToRoute('sc_replace_text_backups');
        }

        $estimate = $this->replaceTextService->getRestoreEstimate($operationId);

        // Large restore warning: redirect to confirmation if not already confirmed
        if ($estimate > 1000 && !$request->request->getBoolean('confirmed')) {
            return $this->render(
                '@Modules/sc_replace_text/views/templates/admin/backups.html.twig',
                [
                    'layoutTitle' => $this->trans('Backup Operations', 'Modules.Screplacetext.Admin'),
                    'enableSidebar' => true,
                    'help_link' => false,
                    'operations' => $this->replaceTextService->getBackupOperations(),
                    'csrfToken' => $this->csrfTokenManager->getToken(self::CSRF_TOKEN_ID)->getValue(),
                    'warning_threshold' => 1000,
                    'confirm_restore' => [
                        'operation_id' => $operationId,
                        'rows' => $estimate,
                    ],
                ]
            );
        }

        $result = $this->replaceTextService->restoreOperation($operationId);

        if ($result['success']) {
            $this->addFlash(
                'success',
                $this->trans('Restored %rows% rows successfully.', 'Modules.Screplacetext.Admin', ['%rows%' => $result['rows_restored']])
            );
        } else {
            $this->addFlash('error', $result['error'] ?? 'Restore failed.');
        }

        return $this->redirectToRoute('sc_replace_text_backups');
    }

    /**
     * @AdminSecurity(
     *     "is_granted('delete', request.get('_legacy_controller'))",
     *     message="You do not have permission to access this.",
     *     redirectRoute="admin_dashboard"
     * )
     */
    public function deleteBackupAction(Request $request, string $operationId): Response
    {
        $token = $request->request->get('_token', '');
        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken(self::CSRF_TOKEN_ID, $token))) {
            $this->addFlash('error', $this->trans('Invalid CSRF token', 'Modules.Screplacetext.Admin'));

            return $this->redirectToRoute('sc_replace_text_backups');
        }

        $this->replaceTextService->deleteOperation($operationId);
        $this->addFlash('success', $this->trans('Backup operation deleted.', 'Modules.Screplacetext.Admin'));

        return $this->redirectToRoute('sc_replace_text_backups');
    }

    // ─── Private helpers ─────────────────────────────────────────────────────────

    private function handleConfigSave(Request $request): Response
    {
        $token = $request->request->get('_token', '');
        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken(self::CSRF_TOKEN_ID, $token))) {
            $this->addFlash('error', $this->trans('Invalid CSRF token', 'Modules.Screplacetext.Admin'));

            return $this->redirectToRoute('sc_replace_text_index');
        }

        $oldValue = trim((string) $request->request->get('old_value', ''));
        $newValue = trim((string) $request->request->get('new_value', ''));
        $label = trim((string) $request->request->get('label', ''));

        $errors = [];
        if ($oldValue === '') {
            $errors[] = $this->trans('Old value is required.', 'Modules.Screplacetext.Admin');
        }
        if ($newValue === '') {
            $errors[] = $this->trans('New value is required.', 'Modules.Screplacetext.Admin');
        }

        if (!empty($errors)) {
            foreach ($errors as $error) {
                $this->addFlash('error', $error);
            }

            return $this->renderIndex(['old_value' => $oldValue, 'new_value' => $newValue, 'label' => $label]);
        }

        $this->replaceTextConfig->save($oldValue, $newValue, $label);
        $this->addFlash('success', $this->trans('Configuration saved successfully.', 'Modules.Screplacetext.Admin'));

        return $this->redirectToRoute('sc_replace_text_index');
    }

    /**
     * @param array<string, string> $overrides
     */
    private function renderIndex(array $overrides = []): Response
    {
        return $this->render(
            '@Modules/sc_replace_text/views/templates/admin/index.html.twig',
            [
                'layoutTitle' => $this->trans('Replace Text', 'Modules.Screplacetext.Admin'),
                'enableSidebar' => true,
                'help_link' => false,
                'old_value' => $overrides['old_value'] ?? $this->replaceTextConfig->getOldValue(),
                'new_value' => $overrides['new_value'] ?? $this->replaceTextConfig->getNewValue(),
                'label' => $overrides['label'] ?? $this->replaceTextConfig->getLabel(),
                'presets' => ReplaceTextConfig::PRESETS,
                'csrfToken' => $this->csrfTokenManager->getToken(self::CSRF_TOKEN_ID)->getValue(),
            ]
        );
    }
}
