# Click Ambassador for PHP

The official PHP client for the [Click Ambassador](https://clickambassador.com) API. Click Ambassador is a
creator-distribution marketplace: businesses run clipping campaigns (paid per verified view) and ambassador
campaigns (paid per referral outcome); creators join, publish, earn and get paid. Everything a business or a
creator can do in the dashboard is an API operation, and this package has a method for each one.

- Every operation (206), grouped by resource, generated from the API's OpenAPI document
- Read-only typed DTOs for every response, array shapes for every request (PHPStan and PhpStorm check your calls)
- Typed exceptions, automatic retries, idempotency keys, dry runs, pagination helpers
- PSR-18 / PSR-17, with Guzzle as the default HTTP client; PHP 8.1 or later

Generated from version **1.0.0** of the API document (`ClickAmbassador\Generated\Spec::API_VERSION`; a snapshot is
in [`openapi/openapi.json`](openapi/openapi.json)).

## Install

From GitHub, today. Add the repository to your `composer.json`, then require the package:

```sh
composer config repositories.clickambassador vcs https://github.com/clickambassador/clickambassador-php
composer require clickambassador/clickambassador:^0.1
```

From Packagist, once published, the second line alone is enough:

```sh
composer require clickambassador/clickambassador
```

## Quickstart

Create a token on the Developers page of your dashboard ([businesses](https://clickambassador.com/business/developers),
[creators](https://clickambassador.com/creator/developers)) and export it:

```sh
export CLICKAMBASSADOR_API_KEY=ca_org_...   # or ca_cre_... for a creator
```

### As a business (organization token, `ca_org_...`)

```php
use ClickAmbassador\Client;

$client = new Client();   // reads CLICKAMBASSADOR_API_KEY

$campaign = $client->campaigns->create([
    'name' => 'Spring launch', 'type' => 'clipping', 'budgetCents' => 500_000, 'currency' => 'USD',
]);
$client->campaigns->publish($campaign->id, ['dryRun' => true]);   // would it publish? changes nothing

foreach ($client->campaigns->list(['status' => 'active'])->autoPagingIterator() as $c) {
    echo "{$c->name}: {$c->views} views, {$c->spendCents} of {$c->budgetCents} cents spent\n";
}

foreach ($client->publications->list(['campaignId' => $campaign->id, 'status' => 'submitted']) as $publication) {
    $client->publications->review($publication->id, ['decision' => 'approve']);
}
```

### As a creator (personal token, `ca_cre_...`)

```php
$client = new Client(apiKey: getenv('CREATOR_TOKEN'));

$offer = $client->marketplace->campaigns->search(['type' => 'clipping', 'sort' => 'highest_cpm', 'limit' => 5])->data[0];
$client->creator->campaigns->join($offer->id, [], ['dryRun' => true]);   // check eligibility first
$client->creator->campaigns->join($offer->id);

$balance = $client->creator->balance->get();
if ($balance->availableCents >= $balance->minPayoutCents) {
    $client->creator->payouts->request([], ['dryRun' => true]);
}
```

### The public marketplace (no token)

```php
$client = new Client();
foreach ($client->public->campaigns->list()->autoPagingIterator() as $c) {
    echo "{$c->name} by {$c->orgName}\n";
}
foreach ($client->public->categories->list() as $category) {
    echo $category->label, "\n";
}
```

Runnable versions are in [`examples/`](examples): `php examples/public.php` needs no token.

## How the surface is shaped

An operation id maps to a method one to one: `campaigns.program.connect` is `$client->campaigns->program->connect()`,
`creator.publications.submit` is `$client->creator->publications->submit()`, `conversations.mark_read` is
`$client->conversations->markRead()`. Business operations sit at the top level (`$client->campaigns`,
`$client->participations`, `$client->orders`), creator operations under `$client->creator` or under their own
creator-only resource (`$client->marketplace`, `$client->profile`, `$client->payoutProfile`), and the public reads
under `$client->public`. The [API reference](https://clickambassador.com/developers/api) lists them all, and so does
`ClickAmbassador\Generated\Operations::ALL` (method, path, audience, scopes, flags).

Every method takes, in this order: the path parameters as strings, `array $params` when the operation has query
or body parameters (keys are the API's names; the method's PHPDoc carries the exact array shape), and
`array $options` for the call itself:

```php
$client->creatorLists->members->add($listId, $creatorId);
$client->campaigns->update($campaignId, ['budgetCents' => 750_000, 'endsAt' => null]);   // null is sent as null
$client->campaigns->fund($campaignId, ['amountCents' => 250_000], ['idempotencyKey' => "fund-$invoiceId"]);
```

| Option | Meaning |
| --- | --- |
| `idempotencyKey` | sent as `Idempotency-Key`; generated for every mutating call when absent |
| `dryRun` | `true` validates and answers without changing anything, where the operation supports it |
| `apiKey` | another token for this one call |
| `timeout`, `maxRetries` | override the client's values for this one call |
| `headers`, `accept` | extra headers; `'accept' => 'text/csv'` for the CSV reports |

A parameter or an option the operation does not take throws `InvalidArgumentException` before anything is sent.
One PHP detail: an empty array is sent as a JSON list, so pass `new stdClass()` where the API wants an empty object.

Results are DTOs in `ClickAmbassador\Generated\Model` with public read-only properties named as in the API
(`$campaign->budgetCents`); `$dto->toArray()` gives the parsed JSON, including fields the API added after this
package was generated. Timestamps are ISO 8601 strings. **Money is always integer cents** next to a currency; the
package never turns it into a float.

Any operation can also be called by id, which is useful for tooling and for operations newer than your package:

```php
$client->request('campaigns.pause', ['id' => $campaignId]);
$client->rawRequest('me.get');   // ClickAmbassador\Response: status, headers, body
```

## Authentication

| Token | Acts as | Operations |
| --- | --- | --- |
| `ca_org_...` organization token | one member inside one organization | business |
| `ca_cre_...` personal creator token | one creator | creator |
| none | nobody | `$client->public->*` |

The token comes from the `apiKey` argument or, when that is absent, from `CLICKAMBASSADOR_API_KEY`. The base URL
comes from the `baseUrl` argument, then `CLICKAMBASSADOR_BASE_URL`, then `https://clickambassador.com`. Each operation
needs a scope (`campaigns:read`, `campaigns:write`, ...; write includes read); `$client->me->get()` shows who the token
is and what it may do. One call can use another credential, which is how a server reports conversions with a
campaign's conversion secret:

```php
$client->conversions->report($event, ['apiKey' => 'cas_...']);
```

### Your own HTTP client

Any PSR-18 client and PSR-17 factories can replace Guzzle:

```php
$client = new Client(httpClient: $psr18Client, requestFactory: $psr17Factory, streamFactory: $psr17Factory);
```

The `timeout` setting is applied when the HTTP client is Guzzle; configure timeouts on your own client otherwise.

## Errors

Failures throw a subclass of `ClickAmbassador\Exception\ApiException`, chosen by the API's `error.code`:

| Class | Code | Status |
| --- | --- | --- |
| `UnauthorizedException` | `unauthorized` | 401 |
| `ForbiddenException` | `forbidden` | 403 (missing scope, wrong audience, daily cap reached) |
| `NotFoundException` | `not_found` | 404 |
| `InvalidException` | `invalid` | 422, with `details` per field |
| `ConflictException` | `conflict` | 409 |
| `RateLimitedException` | `rate_limited` | 429, with `retryAfter()` |
| `UnsupportedException` | `unsupported` | 501 |
| `InternalException` | `internal` | 500 |

```php
use ClickAmbassador\Exception\ApiException;
use ClickAmbassador\Exception\InvalidException;

try {
    $client->campaigns->create(['name' => '', 'type' => 'clipping']);
} catch (InvalidException $e) {
    $e->status;      // 422
    $e->errorCode;   // "invalid"
    $e->details;     // [['path' => 'name', 'message' => '...']]
    $e->requestId;   // the request id header when the API sends one, else the edge's ray id
} catch (ApiException $e) {
    error_log("{$e->errorCode}: {$e->getMessage()}");
}
```

`ConnectionException` and its subclass `TimeoutException` mean no HTTP answer arrived. All of them extend
`ClickAmbassador\Exception\ClickAmbassadorException`.

## Retries, timeouts and rate limits

A request is sent again, up to `maxRetries` times (default 2), after a 429, a 500, 502, 503 or 504, or a network
failure, with exponential backoff and jitter, waiting as long as `Retry-After` says when the API sends it. Only
requests that are safe to repeat are retried: idempotent operations and requests that carry an Idempotency-Key,
which the package adds to every mutating call. The limit is 600 requests a minute per token.

```php
$client = new Client(timeout: 10.0, maxRetries: 4);
$client->campaigns->list([], ['timeout' => 60, 'maxRetries' => 0]);
```

## Idempotency

Every mutating call carries an `Idempotency-Key` header. The package generates one per call and reuses it for that
call's retries; pass your own (`['idempotencyKey' => ...]`) to make a whole job safe to run again. The API replays
the first result for 24 hours (`$client->rawRequest(...)->isIdempotencyReplayed()`) and answers `ConflictException`
when the same key arrives with a different request. Operations whose answer holds a secret (`tokens.create`,
`campaigns.conversion_secret.rotate`) are never replayed: a repeat throws `ConflictException`.

## Dry run

Operations that support it take the option `'dryRun' => true`: the API validates and answers as the real call
would, and changes nothing. `Operations::ALL['campaigns.fund']['dryRun']` tells whether an operation does; asking
for a dry run of one that does not throws `InvalidArgumentException` locally.

## Money safety

Operations that move money (`campaigns.fund`, `campaigns.refund`, `orders.place`, `orders.pay`, `orders.approve`,
`participations.activity_bonus.pay`, `creator.payouts.request`) need the `money:write` scope on top of their own and
count against the token's optional daily spending cap; past the cap the API answers `ForbiddenException`. Give
automation a token with a cap, try the call with `dryRun` where it is supported, and pass an `idempotencyKey`
derived from your own record so that a crashed job cannot pay twice. `Operations::ALL[$id]['moneyMovement']` marks
these operations.

## Pagination

List methods that page return a `ClickAmbassador\Page`: iterating it gives its own items, and
`autoPagingIterator()` walks every following page. The API's three page styles (`limit`/`offset` with a `total`,
`limit`/`offset` with `hasMore`, and `page`/`pageSize` for the public lists) all work the same way.

```php
$page = $client->participations->list(['campaignId' => $campaignId, 'limit' => 50]);
$page->data;            // this page's items
$page->total();         // when the API counts them
$page->nextPage();      // the following Page, or null
foreach ($page->autoPagingIterator() as $participation) { /* ... */ }
```

A few results carry more than `data` (totals, unread counters); read those with `$result->get('unread')` or
`$result->toArray()`.

## CSV reports

`analytics.campaign.get` and `analytics.organization.get` answer CSV when asked:

```php
$csv = $client->analytics->organization->get(['report' => 'financial'], ['accept' => 'text/csv']);
```

## Versioning

The package follows semantic versioning; [CHANGELOG.md](CHANGELOG.md) lists every release. Operation ids, paths and
field names of the API are permanent once shipped, so a newer API only adds methods and fields. A workflow fetches
the live API document every day and opens a pull request when it changed.

## Development

```sh
composer install
composer test        # offline against answers built from the OpenAPI document; the public example runs live
composer stan        # PHPStan, level 8, generated code included
composer cs          # PHP CS Fixer, dry run
composer generate    # regenerate src/Generated from openapi/openapi.json
php bin/generate.php --fetch   # ... after downloading the live document
```

Hand-written code (client, exceptions, pagination) lives outside `src/Generated` and is never overwritten.

### Releasing

Bump `src/Version.php`, add the section to `CHANGELOG.md`, tag `vX.Y.Z` and push the tag. The release workflow
tests, zips the tagged source, attests its build provenance and attaches it to a GitHub release. Verify a download:

```sh
gh attestation verify clickambassador-php-0.1.0.zip --repo clickambassador/clickambassador-php
```

Packagist reads versions from the repository's tags, so there is nothing to upload. The owner sets it up once:

1. Sign in at packagist.org (an account that may publish under the `clickambassador` vendor) and submit
   `https://github.com/clickambassador/clickambassador-php`.
2. Allow Packagist's GitHub hook when it asks; every new tag then appears on Packagist by itself.
3. Only if the hook cannot be installed: add the repository secrets `PACKAGIST_USERNAME` and
   `PACKAGIST_API_TOKEN`, and the release workflow will notify Packagist after each release.

## Links

- [Developer documentation](https://clickambassador.com/developers) and [API reference](https://clickambassador.com/developers/api)
- [OpenAPI document](https://clickambassador.com/api/v1/openapi.json) and [operations index](https://clickambassador.com/api/v1/operations)
- [Security policy](SECURITY.md) · [License](LICENSE) (MIT)
