<?php

declare(strict_types=1);

namespace ClickAmbassador\Tests;

use ClickAmbassador\Client;
use ClickAmbassador\Envelope;
use ClickAmbassador\Exception\ApiException;
use ClickAmbassador\Exception\ConnectionException;
use ClickAmbassador\Exception\InvalidException;
use ClickAmbassador\Exception\UnsupportedException;
use ClickAmbassador\Generated\Model\Campaign;
use ClickAmbassador\Version;
use GuzzleHttp\Psr7\Request;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;

final class ClientTest extends TestCase
{
    /**
     * A full Campaign as the API document describes it, so that the typed DTO can be built.
     *
     * @return array<string, mixed>
     */
    private static function campaign(): array
    {
        return ['name' => 'Launch', 'budgetCents' => 150000] + Sampler::sample(['$ref' => '#/components/schemas/Campaign']);
    }

    public function testTokenAndBaseUrlComeFromTheEnvironmentAndArgumentsWin(): void
    {
        $http = new FakeHttpClient(static fn(): array => [200, ['data' => Sampler::sample(['$ref' => '#/components/schemas/Me'])]]);
        putenv('CLICKAMBASSADOR_API_KEY=ca_cre_env');
        putenv('CLICKAMBASSADOR_BASE_URL=http://localhost:3000/');
        try {
            (new Client(httpClient: $http))->me->get();
            (new Client(apiKey: 'ca_org_arg', baseUrl: 'https://staging.example', httpClient: $http))->me->get();
        } finally {
            putenv('CLICKAMBASSADOR_API_KEY');
            putenv('CLICKAMBASSADOR_BASE_URL');
        }

        self::assertSame('http://localhost:3000/api/v1/me', (string) $http->requests[0]->getUri());
        self::assertSame('https://staging.example/api/v1/me', (string) $http->requests[1]->getUri());
        self::assertSame('Bearer ca_cre_env', $http->requests[0]->getHeaderLine('Authorization'));
        self::assertSame('Bearer ca_org_arg', $http->requests[1]->getHeaderLine('Authorization'));
        self::assertSame('clickambassador-php/' . Version::SDK, $http->requests[0]->getHeaderLine('User-Agent'));
    }

    public function testParametersAreSortedIntoPathQueryAndJsonBody(): void
    {
        $http = new FakeHttpClient(
            [201, ['data' => self::campaign()]],
            [200, ['data' => self::campaign()]],
            [200, ['data' => [], 'pagination' => ['limit' => 5, 'offset' => 0, 'total' => 0]]],
        );
        $client = TestClient::with($http);

        $created = $client->campaigns->create(['name' => 'Launch', 'type' => 'clipping', 'budgetCents' => 150000]);
        $client->campaigns->update('c 1', ['endsAt' => null]);
        $client->campaigns->list(['status' => 'draft', 'limit' => 5]);

        [$post, $patch, $get] = $http->requests;
        self::assertSame('POST', $post->getMethod());
        self::assertSame('https://clickambassador.com/api/v1/campaigns', (string) $post->getUri());
        self::assertSame('{"name":"Launch","type":"clipping","budgetCents":150000}', (string) $post->getBody());
        self::assertSame('/api/v1/campaigns/c%201', $patch->getUri()->getPath());
        self::assertSame('{"endsAt":null}', (string) $patch->getBody());
        self::assertSame('limit=5&status=draft', $get->getUri()->getQuery());
        self::assertSame('', (string) $get->getBody());
        self::assertInstanceOf(Campaign::class, $created);
        self::assertSame(150000, $created->budgetCents); // integer cents, never a float
    }

    public function testAParameterTheOperationDoesNotTakeIsRefused(): void
    {
        $client = TestClient::with(new FakeHttpClient());
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('budgteCents');
        $client->request('campaigns.create', ['name' => 'x', 'type' => 'clipping', 'budgteCents' => 1]);
    }

    public function testUnknownOperationsAndOptionsAreRefused(): void
    {
        $client = TestClient::with(new FakeHttpClient());
        foreach ([fn() => $client->request('campaigns.nope'), fn() => $client->request('me.get', [], ['dryrun' => true]),
            fn() => $client->request('campaigns.get'), fn() => $client->request('campaigns.refund', ['id' => 'c1'], ['dryRun' => true])] as $call) {
            try {
                $call();
                self::fail('Expected an InvalidArgumentException');
            } catch (\InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
    }

    public function testMutatingCallsCarryAnIdempotencyKey(): void
    {
        $http = new FakeHttpClient(static fn(): array => [200, ['data' => self::campaign()]]);
        $client = TestClient::with($http);
        $client->campaigns->pause('c1');
        $client->campaigns->pause('c1', ['idempotencyKey' => 'mine']);
        $client->rawRequest('campaigns.get', ['id' => 'c1']);

        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $http->requests[0]->getHeaderLine('Idempotency-Key'));
        self::assertSame('mine', $http->requests[1]->getHeaderLine('Idempotency-Key'));
        self::assertFalse($http->requests[2]->hasHeader('Idempotency-Key'));
    }

    public function testRetriesWithTheSameKeyHonouringRetryAfter(): void
    {
        $http = new FakeHttpClient(
            [429, ['error' => ['code' => 'rate_limited', 'message' => 'slow down']], ['Retry-After' => '7']],
            [503, '<html>', ['Content-Type' => 'text/html']],
            [200, ['data' => self::campaign()]],
        );
        $client = TestClient::with($http);

        self::assertSame('Launch', $client->campaigns->pause('c1')->name);
        self::assertCount(2, $client->slept);
        self::assertSame(7.0, $client->slept[0]);
        self::assertLessThanOrEqual(1.0, $client->slept[1]);
        self::assertCount(1, array_unique(array_map(static fn(RequestInterface $r): string => $r->getHeaderLine('Idempotency-Key'), $http->requests)));
    }

    public function testNetworkFailuresAreRetriedThenThrown(): void
    {
        $failure = new class ('Connection refused') extends \RuntimeException implements NetworkExceptionInterface {
            public function getRequest(): RequestInterface
            {
                return new Request('GET', '/');
            }
        };
        $http = new FakeHttpClient(static fn(): \Throwable => $failure);
        $client = TestClient::with($http, maxRetries: 1);

        try {
            $client->campaigns->budget->get('c1');
            self::fail('Expected a ConnectionException');
        } catch (ConnectionException $e) {
            self::assertSame($failure, $e->getPrevious());
        }
        self::assertCount(2, $http->requests);
    }

    public function testAnAnswerThatWillNotChangeIsNotRetried(): void
    {
        $http = new FakeHttpClient(static fn(): array => [501, ['error' => ['code' => 'unsupported', 'message' => 'no']]]);
        try {
            TestClient::with($http)->campaigns->budget->get('c1');
            self::fail('Expected an UnsupportedException');
        } catch (UnsupportedException) {
            self::assertCount(1, $http->requests);
        }
    }

    public function testErrorsAreTypedByCode(): void
    {
        $body = ['error' => ['code' => 'invalid', 'message' => 'Invalid input', 'details' => [['path' => 'name', 'message' => 'Required']]]];
        $http = new FakeHttpClient([422, $body, ['X-Request-Id' => 'req_1']]);

        try {
            TestClient::with($http)->request('campaigns.create', ['type' => 'clipping']);
            self::fail('Expected an InvalidException');
        } catch (InvalidException $e) {
            self::assertSame([422, 'invalid', 'Invalid input', 'req_1'], [$e->status, $e->errorCode, $e->getMessage(), $e->requestId]);
            self::assertSame([['path' => 'name', 'message' => 'Required']], $e->details);
        }
    }

    public function testEveryErrorCodeOfTheDocumentHasAClass(): void
    {
        $codes = Sampler::spec()['components']['schemas']['Error']['properties']['error']['properties']['code']['enum'];
        self::assertEqualsCanonicalizing($codes, array_keys(ApiException::classes()));
    }

    public function testDryRunIsSentWhereSupported(): void
    {
        $http = new FakeHttpClient([200, ['data' => self::campaign()], ['X-Dry-Run' => 'true']]);
        $response = TestClient::with($http)->rawRequest('campaigns.publish', ['id' => 'c1'], ['dryRun' => true]);

        self::assertTrue($response->isDryRun());
        self::assertSame('dry_run=true', $http->requests[0]->getUri()->getQuery());
    }

    public function testEveryPageOfEachPaginationStyleIsWalked(): void
    {
        $item = static fn(string $schema, string $id): array => ['id' => $id] + Sampler::sample(['$ref' => "#/components/schemas/$schema"]);
        $http = new FakeHttpClient(static function (RequestInterface $request) use ($item): array {
            parse_str($request->getUri()->getQuery(), $query);
            $offset = (int) ($query['offset'] ?? 0);
            $page = (int) ($query['page'] ?? 1);

            return match ($request->getUri()->getPath()) {
                '/api/v1/campaigns' => [200, [
                    'data' => \array_slice([$item('CampaignSummary', "c$offset"), $item('CampaignSummary', 'c' . ($offset + 1))], 0, 5 - $offset),
                    'pagination' => ['limit' => 2, 'offset' => $offset, 'total' => 5],
                ]],
                '/api/v1/creator/ledger' => [200, [
                    'data' => [$item('CreatorLedgerEntry', "l$offset")],
                    'pagination' => ['limit' => 1, 'offset' => $offset, 'hasMore' => $offset < 2],
                ]],
                '/api/v1/disputes' => [200, [
                    'data' => \array_slice([$item('Dispute', "d$offset"), $item('Dispute', 'd' . ($offset + 1))], 0, 3 - $offset),
                    'pagination' => ['limit' => 2, 'offset' => $offset],
                ]],
                default => [200, [
                    'data' => [$item('PublicCampaignCard', "p$page")],
                    'pagination' => ['page' => $page, 'pageSize' => 1, 'hasMore' => $page < 3],
                ]],
            };
        });
        $client = TestClient::with($http);
        $ids = static function (iterable $items): array {
            $ids = [];
            foreach ($items as $item) {
                $ids[] = $item->id;
            }

            return $ids;
        };

        $first = $client->campaigns->list(['limit' => 2]);
        self::assertSame(5, $first->total());
        self::assertSame(['c0', 'c1'], $ids($first));
        self::assertTrue($first->hasNextPage());
        self::assertSame(['c0', 'c1', 'c2', 'c3', 'c4'], $ids($first->autoPagingIterator()));
        self::assertSame(['l0', 'l1', 'l2'], $ids($client->creator->ledger->list()->autoPagingIterator()));
        self::assertSame(['p1', 'p2', 'p3'], $ids($client->public->campaigns->list()->autoPagingIterator()));
        self::assertSame(['d0', 'd1', 'd2'], $ids($client->disputes->list(['limit' => 2])->autoPagingIterator()));
    }

    public function testCsvAndEnvelopes(): void
    {
        $http = new FakeHttpClient(
            [200, "a,b\n1,2\n", ['Content-Type' => 'text/csv']],
            [200, ['data' => [], 'pagination' => ['limit' => 1, 'offset' => 0, 'total' => 0], 'unread' => 4]],
            [200, ['data' => [], 'invited' => 3]],
        );
        $client = TestClient::with($http);

        self::assertSame("a,b\n1,2\n", $client->analytics->organization->get([], ['accept' => 'text/csv']));
        self::assertSame('text/csv', $http->requests[0]->getHeaderLine('Accept'));
        self::assertSame(4, $client->notifications->list()->get('unread'));
        $envelope = $client->request('campaigns.program.import_partners', ['id' => 'c1', 'format' => 'native', 'content' => 'x']);
        self::assertInstanceOf(Envelope::class, $envelope);
        self::assertSame(3, $envelope->get('invited'));
    }

    public function testOneCallCanUseAnotherToken(): void
    {
        $http = new FakeHttpClient([200, ['data' => Sampler::sample(['$ref' => '#/components/schemas/Me'])]]);
        TestClient::with($http)->me->get(['apiKey' => 'ca_cre_other']);
        self::assertSame('Bearer ca_cre_other', $http->requests[0]->getHeaderLine('Authorization'));
    }
}
