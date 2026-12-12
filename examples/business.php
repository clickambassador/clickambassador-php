<?php

// Acting as a business with an organization token:
//   CLICKAMBASSADOR_API_KEY=ca_org_... php examples/business.php
// Reads only, except the last step, which is a dry run and changes nothing.

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use ClickAmbassador\Client;
use ClickAmbassador\Exception\ApiException;

$client = new Client();

$me = $client->me->get();
echo "Signed in as {$me->user->email} for {$me->organization?->name} with scopes " . implode(', ', $me->scopes) . "\n";

echo "Campaigns:\n";
foreach ($client->campaigns->list()->autoPagingIterator() as $campaign) {
    echo "  {$campaign->name}: {$campaign->status}, {$campaign->budgetCents} cents {$campaign->currency}, {$campaign->views} views\n";
}

$draft = $client->campaigns->list(['status' => 'draft'])->data[0] ?? null;
if ($draft !== null) {
    try {
        $client->campaigns->publish($draft->id, ['dryRun' => true]);
        echo "{$draft->name} is ready to publish\n";
    } catch (ApiException $e) {
        echo "{$draft->name} cannot be published yet: {$e->getMessage()} ({$e->errorCode})\n";
    }
}
