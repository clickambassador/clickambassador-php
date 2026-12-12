<?php

// The public marketplace, no token needed:  php examples/public.php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

$client = new ClickAmbassador\Client();

echo "Creator categories:\n";
foreach (array_slice($client->public->categories->list(), 0, 5) as $category) {
    echo "  {$category->slug}: {$category->label}\n";
}

$levels = array_map(static fn($level): string => $level->label, $client->public->levels->list()->levels);
echo 'Creator levels: ' . implode(', ', $levels) . "\n";

echo "Open campaigns:\n";
$campaigns = $client->public->campaigns->list();
foreach ($campaigns->autoPagingIterator() as $index => $campaign) {
    echo "  {$campaign->name} ({$campaign->type}) by {$campaign->orgName}\n";
    if ($index >= 4) {
        break;
    }
}
if (count($campaigns) === 0) {
    echo "  none listed right now\n";
}
