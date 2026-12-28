<?php declare(strict_types=1);

namespace InternetArchiveOutboundSync\Service;

use Interop\Container\ContainerInterface;
use Laminas\ServiceManager\Factory\FactoryInterface;

class AdditionalFilesSelectionServiceFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $services, $requestedName, ?array $options = null)
    {
        return new AdditionalFilesSelectionService(
            $services->get('Omeka\ApiManager'),
            $services->get(IaIdentifierParser::class),
            $services->get(OutboundQueueService::class)
        );
    }
}
