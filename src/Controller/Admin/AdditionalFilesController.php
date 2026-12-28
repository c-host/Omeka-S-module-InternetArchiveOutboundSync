<?php declare(strict_types=1);

namespace InternetArchiveOutboundSync\Controller\Admin;

use InternetArchiveOutboundSync\Form\AdditionalFilesForm;
use InternetArchiveOutboundSync\Job\AdditionalFilesImport;
use InternetArchiveOutboundSync\Service\AdditionalFilesPageSession;
use InternetArchiveOutboundSync\Service\AdditionalFilesSelectionService;
use InternetArchiveOutboundSync\Service\ModuleSettings;
use InternetArchiveOutboundSync\Service\OutboundQueueService;
use InternetArchiveOutboundSync\Service\SetupStatusService;
use Laminas\Form\FormInterface;
use Laminas\Mvc\Controller\AbstractActionController;
use Laminas\View\Model\ViewModel;

class AdditionalFilesController extends AbstractActionController
{
    public function indexAction()
    {
        $services = $this->getEvent()->getApplication()->getServiceManager();
        $settings = $services->get(ModuleSettings::class);
        $selection = $services->get(AdditionalFilesSelectionService::class);
        $queue = $services->get(OutboundQueueService::class);
        $session = $services->get(AdditionalFilesPageSession::class);

        $formManager = $services->get('FormElementManager');
        /** @var AdditionalFilesForm $form */
        $form = $formManager->get(AdditionalFilesForm::class);
        $form->init();

        $ready = $selection->listReadyItems(200);
        $checkboxOptions = [];
        $fileLists = [];
        foreach ($ready as $row) {
            $item = $row['item'];
            $checkboxOptions[$item->id()] = sprintf(
                '%s (%s)',
                $item->displayTitle(),
                $row['ia_identifier']
            );
            $fileLists[$item->id()] = $row['files'];
        }
        $form->get('item_ids')->setValueOptions($checkboxOptions);

        $previews = [];
        $previewToken = '';
        $previewReady = false;
        $setupStatus = $services->get(SetupStatusService::class)->getStatus($services);

        if ($this->getRequest()->isPost()) {
            $post = $this->params()->fromPost();
            $form->setData($post);

            if (!$form->isValid()) {
                $this->addFormErrors($form);
            } else {
                $isPreview = array_key_exists('submit_preview', $post);
                $isPublish = array_key_exists('submit_publish', $post);
                $itemIds = $this->normalizeItemIds($post['item_ids'] ?? null);
                $readyById = [];
                foreach ($ready as $row) {
                    $readyById[(int) $row['item']->id()] = $row;
                }

                if ($isPreview) {
                    if (!$itemIds) {
                        $this->messenger()->addWarning('Select at least one item.');
                    } else {
                        foreach ($itemIds as $itemId) {
                            $previews[$itemId] = $this->buildPreview($itemId, $readyById);
                        }
                        $previewToken = $session->storePreview($itemIds);
                        $form->get('preview_token')->setValue($previewToken);
                        $previewReady = true;
                        $this->messenger()->addSuccess(sprintf(
                            'Previewed %d item(s). Nothing is sent until you confirm below.',
                            count($previews)
                        ));
                    }
                } elseif ($isPublish) {
                    $submittedToken = trim((string) ($post['preview_token'] ?? ''));
                    $previewValid = $session->validatePreview($submittedToken, $itemIds);
                    if (!$settings->hasCredentials()) {
                        $this->messenger()->addError('Internet Archive S3 credentials are not configured.');
                    } elseif (!$itemIds) {
                        $this->messenger()->addWarning('Select at least one item.');
                    } elseif (!$previewValid) {
                        $this->messenger()->addError(
                            'Preview is missing or out of date. Preview your selection again before uploading.'
                        );
                    } elseif (empty($post['acknowledge'])) {
                        $this->messenger()->addError('You must acknowledge that these files will be added to Internet Archive.');
                    } else {
                        $queueIds = [];
                        foreach ($itemIds as $itemId) {
                            if (!isset($readyById[$itemId])) {
                                continue;
                            }
                            $queued = $queue->enqueueAdditionalFiles($itemId);
                            if ($queued) {
                                $queueIds[] = (int) $queued['id'];
                            }
                        }
                        if ($queueIds === []) {
                            $this->messenger()->addError('No items could be queued. They may already be uploading.');
                        } else {
                            $identity = $this->identity();
                            $job = $this->jobDispatcher()->dispatch(AdditionalFilesImport::class, [
                                'queue_ids' => $queueIds,
                                'dry_run' => false,
                                'chunk_size' => $settings->chunkSize(),
                                'owner_id' => $identity ? $identity->getId() : null,
                            ]);
                            $session->clearPreview();
                            $this->messenger()->addSuccess(sprintf(
                                'File upload queued as job #%d (%d items). Track it under IA Outbound → History.',
                                $job->getId(),
                                count($queueIds)
                            ));
                        }
                    }

                    if ($previewValid && $itemIds) {
                        foreach ($itemIds as $itemId) {
                            $previews[$itemId] = $this->buildPreview($itemId, $readyById);
                        }
                        $previewToken = $submittedToken;
                        $form->get('preview_token')->setValue($previewToken);
                        $previewReady = true;
                    }
                }
            }
        }

        if ($this->getRequest()->isPost()) {
            $postedIds = $this->normalizeItemIds($this->params()->fromPost('item_ids'));
            if ($postedIds) {
                $form->get('item_ids')->setValue($postedIds);
            }
        }

        $view = new ViewModel([
            'form' => $form,
            'setupStatus' => $setupStatus,
            'previews' => $previews,
            'previewReady' => $previewReady,
            'previewToken' => $previewToken,
            'readyCount' => count($ready),
            'hasCredentials' => $settings->hasCredentials(),
            'deleteLocalFiles' => $settings->allowLocalFileDeletion(),
        ]);
        $view->setTemplate('internet-archive-outbound-sync/admin/additional-files/index');

        return $view;
    }

    /**
     * @param array<int, array{item: \Omeka\Api\Representation\ItemRepresentation, ia_identifier: string, files: array<int, array<string, mixed>>}> $readyById
     * @return array<string, mixed>
     */
    protected function buildPreview(int $itemId, array $readyById): array
    {
        if (!isset($readyById[$itemId])) {
            return [
                'status' => 'failed',
                'message' => 'Item is not ready. It needs an Internet Archive identifier and at least one upload file.',
            ];
        }
        $row = $readyById[$itemId];

        return [
            'status' => 'preview',
            'item_title' => $row['item']->displayTitle(),
            'ia_identifier' => $row['ia_identifier'],
            'files' => $row['files'],
        ];
    }

    /**
     * @param mixed $raw
     * @return int[]
     */
    protected function normalizeItemIds($raw): array
    {
        if ($raw === null || $raw === '' || $raw === []) {
            return [];
        }
        if (!is_array($raw)) {
            $raw = [$raw];
        }

        return array_values(array_filter(array_map('intval', $raw)));
    }

    protected function addFormErrors(FormInterface $form): void
    {
        $messages = [];
        foreach ($form->getMessages() as $field => $fieldMessages) {
            if (!is_array($fieldMessages)) {
                continue;
            }
            foreach ($fieldMessages as $msg) {
                $messages[] = is_string($field) ? "$field: $msg" : (string) $msg;
            }
        }
        if ($messages) {
            $this->messenger()->addError(implode(' ', $messages));
        }
    }
}
