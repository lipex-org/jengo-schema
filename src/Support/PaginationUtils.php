<?php

declare(strict_types=1);

namespace Jengo\Schema\Support;

use CodeIgniter\HTTP\URI;
use Jengo\Schema\Query\DTO\PaginationLink;
use Jengo\Schema\Query\DTO\PaginationLinksData;

final class PaginationUtils
{
    /**     * Generates cursor-based pagination links.
     *
     * In cursor mode the links use the "after" query param instead of
     * the "page" param. Links include Previous, numbered pages, and Next.
     * Each link carries an appropriate cursor:
     * - Previous uses the original request cursor;
     * - page N <= effectivePage uses the original cursor;
     * - page N > effectivePage uses nextCursor (when hasMore) or null;
     * - page 1 always uses null (start from beginning).
     * Next uses nextCursor when hasMore, else null (marked inactive).
     */
    public static function generateCursorLinks(
        ?string $nextCursor,
        ?string $originalAfter,
        int $effectivePage,
        int $totalPages,
        bool $withQuery = false
    ): array {
        $links = [];
        $uri = request()->getUri();

        // provide a test uri in testing mode if not present
        if (ENVIRONMENT === 'testing' && ! $uri) {
            $uri = new URI(base_url('?g=1'));
        }

        if (! $uri) {
            return $links;
        }

        $base = base_url($uri->getPath());
        if ($withQuery && $uri->getQuery()) {
            $base .= '?' . $uri->getQuery() . '&';
        } else {
            $base .= '?';
        }

        // Helper to build an after= URL
        $buildAfter = function (?string $cursor) use ($base, $withQuery, $uri): ?string {
            if ($cursor === null) {
                return null;
            }
            $queryPart = ($withQuery && $uri->getQuery())
                ? $uri->getQuery() . '&'
                : '';
            // $base already ends with '?' or '?query&', so don't add another '?'
            return $base . $queryPart . 'after=' . urlencode($cursor);
        };

        // --- Previous link ---
        $prevAfter = $effectivePage > 1 ? $originalAfter : null;
        $prevUrl = $buildAfter($prevAfter);
        $links[] = new PaginationLink(
            label: 'Previous',
            url: $prevUrl,
            active: $effectivePage > 1,
            page: $effectivePage > 1 ? ($originalAfter !== null ? $effectivePage - 1 : 1) : null,
        );

        // --- Numbered page links ---
        $half = floor(5 / 2); // linksMax default is 5
        $start = max(1, $effectivePage - $half);
        $end = min($totalPages, $effectivePage + $half);

        // Adjust range if needed
        if ($end - $start + 1 < 5) {
            if ($start === 1) {
                $end = min($totalPages, $start + 4);
            } elseif ($end === $totalPages) {
                $start = max(1, $end - 4);
            }
        }

        // Add "..." before if needed
        if ($start > 1) {
            $links[] = new PaginationLink(
                url: null,
                label: '...',
                page: null,
                active: false,
            );
        }

        // Add numbered pages
        for ($page = $start; $page <= $end; $page++) {
            // Determine the appropriate cursor for this page
            $pageAfter = match ($page) {
                1 => null,
                default => $page <= $effectivePage ? $originalAfter : ($page > $effectivePage && $nextCursor !== null ? $nextCursor : null),
            };
            $pageUrl = $buildAfter($pageAfter);

            $links[] = new PaginationLink(
                url: $pageUrl,
                label: (string) $page,
                active: $effectivePage === $page,
                page: $page,
            );
        }

        // Add "..." after if needed
        if ($end < $totalPages) {
            $links[] = new PaginationLink(
                url: null,
                label: '...',
                page: null,
                active: false,
            );
        }

        // --- Next link ---
        $nextAfter = $nextCursor !== null ? $nextCursor : null;
        $nextUrl = $buildAfter($nextAfter);
        $links[] = new PaginationLink(
            label: 'Next',
            url: $nextUrl,
            active: $nextCursor !== null,
            page: $nextCursor !== null ? ($effectivePage + 1) : null,
        );

        // If there are only Previous and Next, return empty (same as offset mode)
        return count($links) === 2 ? [] : $links;
    }

    /**     * Generates pagination links based on the pagination params provided
     *
     * @return list<PaginationLink>
     */
    public static function generateLinks(
        PaginationLinksData $data,
        int $number = 5,
        string $group = 'default',
        bool $withQuery = false,
    ): array {
        $links = [];
        $uri = request()->getUri();

        // provide a test uri in testing mode if not present
        if (ENVIRONMENT === 'testing' && ! $uri) {
            $uri = new URI(base_url('?g=1'));
        }

        if (! $uri) {
            return $links;
        }

        $currentPage = $data->page;
        $total = $data->total;
        $perPage = $data->limit;

        if ($perPage === null || $perPage === 0) {
            return [];
        }

        $totalPages = (int) ceil($total / $perPage);

        // Ensure previous and next URLs
        $prevPage = $currentPage > 1 ? $currentPage - 1 : null;
        $nextPage = $currentPage < $totalPages ? $currentPage + 1 : null;

        $prevUrl = $prevPage
            ? base_url($uri->getPath()) . ($withQuery && $uri->getQuery()
                ? sprintf('?%s&', $uri->getQuery()) : '?') . 'page' . ($group === 'default' ? '=' . $prevPage : sprintf('_%s=%s', $group, $prevPage))
            : null;

        $nextUrl = $nextPage
            ? base_url($uri->getPath()) . ($withQuery && $uri->getQuery()
                ? sprintf('?%s&', $uri->getQuery()) : '?') . 'page' . ($group === 'default' ? '=' . $nextPage : sprintf('_%s=%s', $group, $nextPage))
            : null;

        // Previous
        $links[] = new PaginationLink(
            label: 'Previous',
            url: $prevUrl,
            active: false,
            page: $prevPage,
        );

        // Determine range of page numbers to show
        $half = floor($number / 2);
        $start = max(1, $currentPage - $half);
        $end = min($totalPages, $currentPage + $half);

        // Add pages, adjusting if near start or end
        for ($page = $start; $page <= $end; $page++) {
            $paginationQuery = 'page' . ($group === 'default' ? '=' . $page : sprintf('_%s=%s', $group, $page));

            $links[] = new PaginationLink(
                url: base_url($uri->getPath()) . ($withQuery && $uri->getQuery()
                    ? sprintf('?%s&', $uri->getQuery()) : '?') . $paginationQuery,
                label: (string) $page,
                active: $currentPage === $page,
                page: (int) $page,
            );
        }

        // Next
        $links[] = new PaginationLink(
            label: 'Next',
            url: $nextUrl,
            active: false,
            page: $nextPage,
        );

        // If there are only Previous and Next, return empty
        return count($links) === 2 ? [] : $links;
    }
}