<?php declare(strict_types=1);

namespace InternetArchiveOutboundSync\Service;

class AdditionalFilesPublishService
{
    protected $api;

    protected OutboundQueueService $queue;

    protected IaS3UploadClient $s3;

    protected IaMetadataReadClient $readClient;

    protected LocalMediaCleanupService $cleanup;

    protected ModuleSettings $settings;

    protected MediaLocalPath $mediaLocalPath;

    public function __construct(
        $api,
        OutboundQueueService $queue,
        IaS3UploadClient $s3,
        IaMetadataReadClient $readClient,
        LocalMediaCleanupService $cleanup,
        ModuleSettings $settings,
        MediaLocalPath $mediaLocalPath
    ) {
        $this->api = $api;
        $this->queue = $queue;
        $this->s3 = $s3;
        $this->readClient = $readClient;
        $this->cleanup = $cleanup;
        $this->settings = $settings;
        $this->mediaLocalPath = $mediaLocalPath;
    }

    /**
     * @return array{status: string, message: string, ia_identifier?: string, local_files_deleted?: bool}
     */
    public function publishOne(int $queueId, bool $dryRun = false): array
    {
        $row = $this->queue->getQueueRow($queueId);
        if (!$row) {
            return ['status' => 'failed', 'message' => 'Queue row not found.'];
        }
        if (($row['queue_type'] ?? '') !== OutboundQueueService::QUEUE_TYPE_ADDITIONAL_FILES) {
            return ['status' => 'failed', 'message' => 'Queue row is not an additional-files upload.'];
        }
        if ($row['status'] !== 'queued') {
            return ['status' => 'failed', 'message' => 'Queue row is not in queued status.'];
        }

        $itemId = (int) $row['item_id'];
        $iaId = (string) $row['ia_identifier'];
        if ($iaId === '') {
            return ['status' => 'failed', 'message' => 'Queue row has no Internet Archive identifier.'];
        }
        if (!$this->settings->hasCredentials()) {
            return ['status' => 'failed', 'message' => 'Internet Archive S3 credentials are not configured.'];
        }

        $snapshot = is_array($row['snapshot'] ?? null) ? $row['snapshot'] : [];
        $files = $snapshot['files'] ?? [];
        if ($files === []) {
            return ['status' => 'failed', 'message' => 'No upload media found on item.'];
        }

        if ($dryRun) {
            return [
                'status' => 'skipped',
                'message' => 'Dry run: no upload performed.',
                'ia_identifier' => $iaId,
            ];
        }

        $this->queue->updateStatus($queueId, 'publishing');

        try {
            $check = $this->readClient->checkExists($iaId);
            if ($check['error'] !== null) {
                throw new \RuntimeException('Cannot read Internet Archive item: ' . $check['error']);
            }
            if (!$check['exists'] || $check['ia'] === null) {
                throw new \RuntimeException('Internet Archive item not found: ' . $iaId);
            }

            $toUpload = self::filesMissingFromIa($files, self::iaFileNames($check['ia']));
            foreach ($toUpload as $file) {
                $media = $this->api->read('media', (int) $file['media_id'])->getContent();
                if ($media->ingester() !== 'upload') {
                    throw new \RuntimeException('Refusing to upload non-upload media #' . $media->id() . '.');
                }
                $path = $this->mediaLocalPath->fromRepresentation($media);
                if ($path === null) {
                    throw new \RuntimeException('Upload media file is not readable on disk.');
                }
                $this->s3->putFile($iaId, (string) $file['filename'], $path);
            }

            $verify = $this->verifyUploadWithRetry($iaId, $files);
            if (!$verify['success']) {
                $this->queue->updateStatus($queueId, 'failed', $verify['message']);
                return ['status' => 'failed', 'message' => $verify['message'], 'ia_identifier' => $iaId];
            }

            $deleted = false;
            if ($this->settings->allowLocalFileDeletion()) {
                $deleted = $this->cleanup->deleteUploadMediaByIds(self::mediaIds($files));
            }

            $this->queue->updateStatus($queueId, 'published');
            $message = $toUpload === []
                ? 'Files were already on Internet Archive.'
                : 'Added files to the existing Internet Archive item.';
            if ($deleted) {
                $message .= ' Local upload media removed from Omeka.';
            }

            return [
                'status' => 'success',
                'message' => $message,
                'ia_identifier' => $iaId,
                'local_files_deleted' => $deleted,
            ];
        } catch (\Throwable $e) {
            $this->queue->updateStatus($queueId, 'failed', $e->getMessage());
            return ['status' => 'failed', 'message' => $e->getMessage(), 'ia_identifier' => $iaId];
        }
    }

    /**
     * @param array<int, array{filename?: string, media_id?: int, size?: int}> $expected
     * @param array<string, true> $iaFileNames lower-case filename => true
     * @return array<int, array{filename?: string, media_id?: int, size?: int}>
     */
    public static function filesMissingFromIa(array $expected, array $iaFileNames): array
    {
        $missing = [];
        foreach ($expected as $file) {
            $filename = strtolower((string) ($file['filename'] ?? ''));
            if ($filename === '' || !isset($iaFileNames[$filename])) {
                $missing[] = $file;
            }
        }

        return $missing;
    }

    /**
     * @param array<string, mixed> $ia
     * @return array<string, true>
     */
    public static function iaFileNames(array $ia): array
    {
        $names = [];
        foreach ($ia['files'] ?? [] as $file) {
            if (is_array($file) && !empty($file['name'])) {
                $names[strtolower((string) $file['name'])] = true;
            }
        }

        return $names;
    }

    /**
     * @param array<int, array{media_id?: int}> $files
     * @return int[]
     */
    public static function mediaIds(array $files): array
    {
        $ids = [];
        foreach ($files as $file) {
            $mediaId = (int) ($file['media_id'] ?? 0);
            if ($mediaId > 0) {
                $ids[] = $mediaId;
            }
        }

        return $ids;
    }

    /**
     * @param array<int, array{filename?: string, size?: int}> $expected
     * @return array{success: bool, message: string}
     */
    protected function verifyUploadWithRetry(string $iaId, array $expected): array
    {
        $last = [
            'success' => false,
            'message' => 'Upload verification failed: files not yet visible in Internet Archive metadata.',
        ];
        foreach ($this->verifyRetryDelays($expected) as $delay) {
            if ($delay > 0) {
                sleep($delay);
            }
            try {
                $ia = $this->readClient->fetch($iaId);
            } catch (\Throwable $e) {
                $last = [
                    'success' => false,
                    'message' => 'Cannot verify IA upload: ' . $e->getMessage(),
                ];
                continue;
            }
            $missing = self::filesMissingFromIa($expected, self::iaFileNames($ia));
            if ($missing === []) {
                return [
                    'success' => true,
                    'message' => 'Upload verified on Internet Archive.',
                ];
            }
            $names = [];
            foreach ($missing as $file) {
                $names[] = (string) ($file['filename'] ?? '');
            }
            $last = [
                'success' => false,
                'message' => 'Upload verification failed: missing on Internet Archive: '
                    . implode(', ', array_filter($names)),
            ];
        }

        return $last;
    }

    /**
     * @param array<int, array{size?: int}> $files
     * @return int[]
     */
    protected function verifyRetryDelays(array $files): array
    {
        $base = [0, 2, 5, 10];
        $totalBytes = array_sum(array_map(
            static fn (array $file): int => (int) ($file['size'] ?? 0),
            $files
        ));
        if ($totalBytes > 10_000_000) {
            return array_merge($base, [20, 40, 60]);
        }

        return $base;
    }
}
