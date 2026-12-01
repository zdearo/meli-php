<?php

namespace Zdearo\Meli\Services;

use Illuminate\Http\Client\Response;
use Zdearo\Meli\DTO\Product;
use Zdearo\Meli\DTO\SearchResult;
use Zdearo\Meli\DTO\User;
use Zdearo\Meli\Enums\MarketplaceEnum;
use Zdearo\Meli\Exceptions\MeliException;
use Zdearo\Meli\Support\ApiRequest;
use Zdearo\Meli\Support\LazyPaginator;

/**
 * Service for searching items in the Mercado Libre API.
 */
class SearchItemService
{
    private string $siteUri;

    public function __construct(MarketplaceEnum $region)
    {
        $this->siteUri = "sites/{$region->value}/search";
    }

    /**
     * Search items by query.
     *
     * @param  string  $value  The search query
     * @param  int  $offset  The offset for pagination
     * @return SearchResult The search results
     *
     * @throws \Zdearo\Meli\Exceptions\MeliException If the request fails
     */
    public function byQuery(string $value, int $offset = 0): SearchResult
    {
        $data = ApiRequest::get($this->siteUri)
            ->withQuery(['q' => $value, 'offset' => $offset])
            ->send()
            ->json();

        return new SearchResult(
            results: $data['results'] ?? [],
            total: $data['paging']['total'] ?? 0,
            offset: $data['paging']['offset'] ?? 0,
            limit: $data['paging']['limit'] ?? 50,
        );
    }

    /**
     * Lazily iterate over all items matching a query.
     *
     * @param  string  $value  The search query
     * @param  int  $limit  Results per page
     * @return LazyPaginator Paginator yielding search result items
     */
    public function byQueryAll(string $value, int $limit = 50): LazyPaginator
    {
        return new LazyPaginator(
            fetcher: function (int $offset) use ($value) {
                return $this->byQuery($value, $offset);
            },
            limit: $limit,
        );
    }

    /**
     * Search items by category.
     *
     * @param  string  $categoryId  The category ID
     * @return SearchResult The search results
     *
     * @throws \Zdearo\Meli\Exceptions\MeliException If the request fails
     */
    public function byCategory(string $categoryId): SearchResult
    {
        $data = ApiRequest::get($this->siteUri)
            ->withQuery(['category' => $categoryId])
            ->send()
            ->json();

        return new SearchResult(
            results: $data['results'] ?? [],
            total: $data['paging']['total'] ?? 0,
            offset: $data['paging']['offset'] ?? 0,
            limit: $data['paging']['limit'] ?? 50,
        );
    }

    /**
     * Search items by seller nickname.
     *
     * @param  string  $nickname  The seller nickname
     * @return SearchResult The search results
     *
     * @throws \Zdearo\Meli\Exceptions\MeliException If the request fails
     */
    public function byNickname(string $nickname): SearchResult
    {
        $data = ApiRequest::get($this->siteUri)
            ->withQuery(['nickname' => $nickname])
            ->send()
            ->json();

        return new SearchResult(
            results: $data['results'] ?? [],
            total: $data['paging']['total'] ?? 0,
            offset: $data['paging']['offset'] ?? 0,
            limit: $data['paging']['limit'] ?? 50,
        );
    }

    /**
     * Search items by seller ID.
     *
     * @param  int  $sellerId  The seller ID
     * @param  string|null  $categoryId  The category ID (optional)
     * @return SearchResult The search results
     *
     * @throws \Zdearo\Meli\Exceptions\MeliException If the request fails
     */
    public function bySeller(int $sellerId, ?string $categoryId = null): SearchResult
    {
        $query = ['seller_id' => $sellerId];

        if ($categoryId) {
            $query['category'] = $categoryId;
        }

        $data = ApiRequest::get($this->siteUri)
            ->withQuery($query)
            ->send()
            ->json();

        return new SearchResult(
            results: $data['results'] ?? [],
            total: $data['paging']['total'] ?? 0,
            offset: $data['paging']['offset'] ?? 0,
            limit: $data['paging']['limit'] ?? 50,
        );
    }

    /**
     * Search items by user ID.
     *
     * @param  int  $userId  The user ID
     * @param  bool  $scan  Whether to use scan search type
     * @return Response The search results
     *
     * @throws \Zdearo\Meli\Exceptions\MeliException If the request fails
     */
    public function byUserItems(int $userId, bool $scan = false): Response
    {
        $query = $scan ? ['search_type' => 'scan'] : [];

        return ApiRequest::get("users/{$userId}/items/search")
            ->withQuery($query)
            ->send();
    }

    /**
     * Get multiple items by their IDs. Failed entries are omitted.
     *
     * @param  array<int, string>  $itemIds  The item IDs
     * @param  array<int, string>  $attributes  The attributes to include (optional)
     * @return array<Product> The items as Product DTOs
     *
     * @throws MeliException If the request fails or the response is malformed
     */
    public function multiGetItems(array $itemIds, array $attributes = []): array
    {
        $query = [];

        if (! empty($attributes)) {
            $query['attributes'] = implode(',', array_map(
                fn (string $attribute) => str_starts_with($attribute, 'body.') ? $attribute : 'body.'.$attribute,
                $attributes,
            ));
        }

        return array_map(Product::fromArray(...), $this->bulkLookup('items/bulk', $itemIds, $query));
    }

    /**
     * Get multiple users by their IDs. Failed entries are omitted.
     *
     * @param  array<int, int>  $userIds  The user IDs
     * @return array<User> The users as User DTOs
     *
     * @throws MeliException If the request fails or the response is malformed
     */
    public function multiGetUsers(array $userIds): array
    {
        return array_map(User::fromArray(...), $this->bulkLookup('users/bulk', $userIds));
    }

    /**
     * @param  array<int, int|string>  $ids
     * @param  array<string, string>  $query
     * @return list<array<string, mixed>>
     */
    private function bulkLookup(string $endpoint, array $ids, array $query = []): array
    {
        if ($ids === []) {
            return [];
        }

        $response = ApiRequest::get($endpoint)
            ->withQuery(['ids' => implode(',', $ids)] + $query)
            ->send();
        $entries = $response->json();
        $invalidResponse = fn () => new MeliException(
            "Malformed Mercado Libre bulk response from /{$endpoint}.",
            $response->status(),
            'invalid_bulk_response',
            [],
        );

        if (! is_array($entries) || ! array_is_list($entries)) {
            throw $invalidResponse();
        }

        $results = [];

        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                throw $invalidResponse();
            }

            // Accept both the new item envelope and the legacy-style user envelope.
            $status = $entry['status_code'] ?? $entry['code'] ?? null;
            if ($status !== null && ! is_numeric($status)) {
                throw $invalidResponse();
            }

            if ($status !== null && ($status < 200 || $status >= 300)) {
                continue;
            }

            $body = $status !== null || array_key_exists('body', $entry) ? ($entry['body'] ?? null) : $entry;
            if (! is_array($body)) {
                throw $invalidResponse();
            }

            $body['id'] ??= $entry['id'] ?? null;
            if (! isset($body['id'])) {
                throw $invalidResponse();
            }

            $results[] = $body;
        }

        return $results;
    }
}
