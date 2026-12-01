<?php

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Request;
use Zdearo\Meli\DTO\Product;
use Zdearo\Meli\DTO\User;
use Zdearo\Meli\Enums\MarketplaceEnum;
use Zdearo\Meli\Exceptions\MeliException;
use Zdearo\Meli\Exceptions\MeliForbiddenException;
use Zdearo\Meli\Facades\Meli;
use Zdearo\Meli\Services\SearchItemService;
use Zdearo\Meli\Support\MeliApiClient;

test('can create search item service instance', function () {
    $service = new SearchItemService(MarketplaceEnum::BRASIL);

    expect($service)->toBeInstanceOf(SearchItemService::class);
});

test('service has search methods', function () {
    $service = new SearchItemService(MarketplaceEnum::BRASIL);

    expect(method_exists($service, 'byQuery'))->toBeTrue();
    expect(method_exists($service, 'byCategory'))->toBeTrue();
    expect(method_exists($service, 'byNickname'))->toBeTrue();
    expect(method_exists($service, 'bySeller'))->toBeTrue();
    expect(method_exists($service, 'byUserItems'))->toBeTrue();
    expect(method_exists($service, 'multiGetItems'))->toBeTrue();
    expect(method_exists($service, 'multiGetUsers'))->toBeTrue();
});

describe('bulk lookups', function () {
    beforeEach(function () {
        $this->http = (new Factory)->preventStrayRequests();
        Meli::swap(new class($this->http) extends MeliApiClient
        {
            public function __construct(private Factory $http) {}

            protected function getBaseRequest(): PendingRequest
            {
                return $this->http->baseUrl('https://api.mercadolibre.com')->throw();
            }
        });

        $this->service = new SearchItemService(MarketplaceEnum::BRASIL);
    });

    afterEach(function () {
        Meli::clearResolvedInstance('meli');
    });

    test('projects item fields, restores IDs and returns only successful products', function () {
        $this->http->fake([
            'https://api.mercadolibre.com/items/bulk?*' => Factory::response([
                ['id' => 'MLB1', 'status_code' => 200, 'body' => ['title' => 'First', 'price' => 99.9]],
                ['id' => 'MLB2', 'status_code' => 404, 'body' => ['error' => 'not_found']],
                ['id' => 'MLB3', 'status_code' => 200, 'body' => ['title' => 'Third', 'price' => 10]],
            ]),
        ]);

        $products = $this->service->multiGetItems(['MLB1', 'MLB2', 'MLB3'], ['title', 'body.price']);

        expect($products)->toHaveCount(2)
            ->and($products[0])->toBeInstanceOf(Product::class)
            ->and($products[0]->title)->toBe('First')
            ->and($products[0]->price)->toBe(99.9)
            ->and(array_column($products, 'id'))->toBe(['MLB1', 'MLB3']);
        $this->http->assertSent(fn (Request $request) => $request->method() === 'GET'
            && $request['ids'] === 'MLB1,MLB2,MLB3'
            && $request['attributes'] === 'body.title,body.price');
        $this->http->assertSentCount(1);
    });

    test('does not send attributes when none are requested', function () {
        $this->http->fake([
            'https://api.mercadolibre.com/items/bulk?*' => Factory::response([
                ['id' => 'MLB1', 'status_code' => 200, 'body' => ['id' => 'MLB1', 'title' => 'First']],
            ]),
        ]);

        expect($this->service->multiGetItems(['MLB1'])[0]->id)->toBe('MLB1');
        $this->http->assertSent(fn (Request $request) => $request['ids'] === 'MLB1'
            && ! isset($request['attributes']));
    });

    test('maps successful users across recognizable envelopes and skips failures', function () {
        $this->http->fake([
            'https://api.mercadolibre.com/users/bulk?*' => Factory::response([
                ['code' => 200, 'body' => ['id' => 101, 'nickname' => 'first']],
                ['code' => 404, 'body' => ['error' => 'not_found']],
                ['id' => 103, 'status_code' => 200, 'body' => ['nickname' => 'third']],
                ['id' => 104, 'nickname' => 'fourth'],
            ]),
        ]);

        $users = $this->service->multiGetUsers([101, 102, 103, 104]);

        expect($users)->toHaveCount(3)
            ->and($users[0])->toBeInstanceOf(User::class)
            ->and(array_column($users, 'id'))->toBe([101, 103, 104])
            ->and(array_column($users, 'nickname'))->toBe(['first', 'third', 'fourth']);
        $this->http->assertSent(fn (Request $request) => $request->method() === 'GET'
            && $request['ids'] === '101,102,103,104');
        $this->http->assertSentCount(1);
    });

    test('returns no results when every entry fails', function () {
        $this->http->fake([
            'https://api.mercadolibre.com/items/bulk?*' => Factory::response([
                ['id' => 'MLB1', 'status_code' => 404, 'body' => ['error' => 'not_found']],
            ]),
        ]);

        expect($this->service->multiGetItems(['MLB1']))->toBe([]);
    });

    test('does not send requests for empty inputs', function () {
        $this->http->fake([]);

        expect($this->service->multiGetItems([]))->toBe([])
            ->and($this->service->multiGetUsers([]))->toBe([]);
        $this->http->assertNothingSent();
    });

    test('still throws mapped errors for a failed HTTP request', function () {
        $this->http->fake([
            'https://api.mercadolibre.com/items/bulk?*' => Factory::response([
                'message' => 'Forbidden', 'error' => 'forbidden',
            ], 403),
        ]);

        expect(fn () => $this->service->multiGetItems(['MLB1']))
            ->toThrow(MeliForbiddenException::class, 'Forbidden');
    });

    test('rejects a successful entry missing the ID in both locations', function () {
        $this->http->fake([
            'https://api.mercadolibre.com/items/bulk?*' => Factory::response([
                ['status_code' => 200, 'body' => ['title' => 'Missing ID']],
            ]),
        ]);

        expect(fn () => $this->service->multiGetItems(['MLB1']))
            ->toThrow(MeliException::class, 'Malformed Mercado Libre bulk response from /items/bulk.');
    });
});
