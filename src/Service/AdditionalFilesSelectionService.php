<?php declare(strict_types=1);

namespace InternetArchiveOutboundSync\Service;

class AdditionalFilesSelectionService
{
    protected $api;

    protected IaIdentifierParser $parser;

    protected OutboundQueueService $queue;

    public function __construct($api, IaIdentifierParser $parser, OutboundQueueService $queue)
    {
        $this->api = $api;
        $this->parser = $parser;
        $this->queue = $queue;
    }

    /**
     * Items that already have an Internet Archive identifier and at least one local upload file.
     *
     * @return array<int, array{
     *   item: \Omeka\Api\Representation\ItemRepresentation,
     *   ia_identifier: string,
     *   files: array<int, array{media_id: int, filename: string, size: int, sha256: string, mime: ?string}>
     * }>
     */
    public function listReadyItems(int $limit = 200): array
    {
        $found = [];
        $offset = 0;
        $pageSize = 100;
        $scanned = 0;
        $scanCap = 2000;

        while (count($found) < $limit && $scanned < $scanCap) {
            $items = $this->api->search('items', [
                'limit' => $pageSize,
                'offset' => $offset,
                'sort_by' => 'id',
                'sort_order' => 'desc',
            ])->getContent();
            if (!$items) {
                break;
            }
            foreach ($items as $item) {
                ++$scanned;
                $iaId = $this->parser->fromItem($item);
                if (!$iaId) {
                    continue;
                }
                $files = $this->queue->buildAdditionalFilesManifest($item)['files'];
                if ($files === []) {
                    continue;
                }
                $found[] = [
                    'item' => $item,
                    'ia_identifier' => $iaId,
                    'files' => $files,
                ];
                if (count($found) >= $limit) {
                    break;
                }
            }
            if (count($items) < $pageSize) {
                break;
            }
            $offset += $pageSize;
        }

        return $found;
    }
}
