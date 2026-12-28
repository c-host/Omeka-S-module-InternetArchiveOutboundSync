<?php declare(strict_types=1);

namespace InternetArchiveOutboundSync\Service;

class LocalMediaCleanupService
{
    protected $api;

    protected MediaLocalPath $mediaLocalPath;

    public function __construct($api, MediaLocalPath $mediaLocalPath)
    {
        $this->api = $api;
        $this->mediaLocalPath = $mediaLocalPath;
    }

    public function deleteUploadMedia(int $itemId): bool
    {
        $item = $this->api->read('items', $itemId)->getContent();
        $deleted = false;
        foreach ($item->media() as $media) {
            if ($media->ingester() !== 'upload') {
                continue;
            }
            $path = $this->mediaLocalPath->fromRepresentation($media);
            if ($path !== null && is_file($path)) {
                @unlink($path);
                $deleted = true;
            }
        }
        return $deleted;
    }

    /**
     * Remove specific upload media records. Omeka deletes the stored original with the record.
     *
     * @param int[] $mediaIds
     */
    public function deleteUploadMediaByIds(array $mediaIds): bool
    {
        $deleted = false;
        foreach ($mediaIds as $mediaId) {
            $mediaId = (int) $mediaId;
            if ($mediaId <= 0) {
                continue;
            }
            try {
                $media = $this->api->read('media', $mediaId)->getContent();
            } catch (\Throwable $e) {
                continue;
            }
            if ($media->ingester() !== 'upload') {
                continue;
            }
            $this->api->delete('media', $mediaId);
            $deleted = true;
        }

        return $deleted;
    }
}
