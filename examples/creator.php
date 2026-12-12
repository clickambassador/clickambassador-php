<?php

// Acting as a creator with a personal token:
//   CLICKAMBASSADOR_API_KEY=ca_cre_... php examples/creator.php
// Reads only.

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

$client = new ClickAmbassador\Client();

$me = $client->me->get();
echo "Signed in as {$me->user->email} ({$me->audience})\n";

$balance = $client->creator->balance->get();
echo "Available: {$balance->availableCents} cents, pending: {$balance->pendingCents} cents\n";

echo "Campaigns you could join:\n";
foreach ($client->marketplace->campaigns->search(['availableOnly' => true, 'sort' => 'newest', 'limit' => 5]) as $campaign) {
    echo "  {$campaign->name} ({$campaign->type}) by {$campaign->orgName}\n";
}

echo "Your campaigns:\n";
foreach ($client->creator->campaigns->list()->autoPagingIterator() as $entry) {
    echo "  {$entry->campaign->name}: {$entry->participation->status}\n";
}
