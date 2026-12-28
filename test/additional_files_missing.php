<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Service/AdditionalFilesPublishService.php';

use InternetArchiveOutboundSync\Service\AdditionalFilesPublishService;

$expected = [
    ['filename' => 'talk.vtt', 'media_id' => 4],
    ['filename' => 'notes.pdf', 'media_id' => 5],
];
$present = ['talk.mp4' => true, 'talk.vtt' => true];

$missing = AdditionalFilesPublishService::filesMissingFromIa($expected, $present);
assert(count($missing) === 1);
assert($missing[0]['filename'] === 'notes.pdf');

$none = AdditionalFilesPublishService::filesMissingFromIa($expected, [
    'talk.vtt' => true,
    'notes.pdf' => true,
]);
assert($none === []);

$names = AdditionalFilesPublishService::iaFileNames([
    'files' => [
        ['name' => 'Talk.VTT'],
        ['name' => ''],
        'skip',
    ],
]);
assert(isset($names['talk.vtt']));
assert(count($names) === 1);

assert(AdditionalFilesPublishService::mediaIds($expected) === [4, 5]);

echo "OK: additional-file upload skips names already on Internet Archive\n";
