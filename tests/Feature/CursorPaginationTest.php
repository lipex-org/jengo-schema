<?php

declare(strict_types=1);

namespace Tests\Feature;

use CodeIgniter\Model;
use Jengo\Schema\Attributes\UseSchema;
use Jengo\Schema\Query\DTO\PaginationOptions;
use Jengo\Schema\Query\DTO\QueryOptions;
use Jengo\Schema\Query\DTO\SortOptions;
use Jengo\Schema\Query\Enums\QueryMode;
use Jengo\Schema\Query\Enums\SortOrder;
use Jengo\Schema\Query\Query;
use Jengo\Schema\Traits\HasSchema;
use Tests\Support\Schemas\UserSchema;
use Tests\TestCase;

/**
 * @internal
 */
final class CursorPaginationTest extends TestCase
{
    private function pageOptions(int $limit, ?string $after = null): QueryOptions
    {
        return new QueryOptions(
            pagination: new PaginationOptions(limit: $limit, after: $after),
            sort: new SortOptions(column: 'id', direction: SortOrder::ASC),
            first: false,
        );
    }

    public function testCursorRequestReportsOffsetPageInPaginationData(): void
    {
        // First page: ids 1-5
        $r1 = Query::run(UserSchema::class, $this->pageOptions(5), QueryMode::INLINE);
        $this->assertCount(5, $r1->data);
        $this->assertSame(1, $r1->pagination->page);
        $this->assertTrue($r1->pagination->hasMore);
        $cursor = $r1->pagination->nextCursor;
        $this->assertNotNull($cursor);

        // Second page using the cursor: ids 6-10
        $r2 = Query::run(UserSchema::class, $this->pageOptions(5, $cursor), QueryMode::INLINE);
        $this->assertCount(5, $r2->data);

        // The pagination must reflect the offset page (2), not the
        // requested page (1) of the cursor request.
        $this->assertSame(2, $r2->pagination->page);
        $this->assertFalse($r2->pagination->hasMore);
        $this->assertNull($r2->pagination->nextCursor);
        $links = $r2->pagination->links;
        $this->assertCount(4, $links); // Previous, 1, 2, Next
        $this->assertSame("Previous", $links[0]->label);
        $this->assertSame("1", $links[1]->label);
        $this->assertSame("2", $links[2]->label);
        $this->assertSame("Next", $links[3]->label);
    }

    public function testCursorRequestWithRemainingRowsReportsNextCursorAndCursorLink(): void
    {
        // First page: ids 1-4
        $r1 = Query::run(UserSchema::class, $this->pageOptions(4), QueryMode::INLINE);
        $this->assertCount(4, $r1->data);
        $cursor = $r1->pagination->nextCursor;
        $this->assertNotNull($cursor);

        // Second page using the cursor: ids 5-8, rows 9-10 remain
        $r2 = Query::run(UserSchema::class, $this->pageOptions(4, $cursor), QueryMode::INLINE);
        $this->assertCount(4, $r2->data);

        $this->assertSame(2, $r2->pagination->page);
        $this->assertTrue($r2->pagination->hasMore);
        $this->assertNotNull($r2->pagination->nextCursor);

        // Links must be cursor-based: a single "Next" link whose URL
        // carries the next cursor via the "after" param.
        $links = $r2->pagination->links;
        $this->assertCount(5, $links); // Previous, 1, 2, ..., Next
        $this->assertSame("Previous", $links[0]->label);
        $this->assertStringContainsString('after=', $links[4]->url); // Next link has after=
        $this->assertSame("Next", $links[4]->label);
    }

    public function testModelGatewayCursorRequestReflectsOffsetPage(): void
    {
        $api1 = CursorPaginationTestModel::schema();
        $r1 = $api1->limit(5)->get();
        $this->assertCount(5, $r1->data);
        $cursor = $r1->pagination->nextCursor;
        $this->assertNotNull($cursor);

        $api2 = CursorPaginationTestModel::schema();
        $r2 = $api2->limit(5)->after($cursor)->get();
        $this->assertCount(5, $r2->data);

        // The pagination must reflect the offset page (2)
        $this->assertSame(2, $r2->pagination->page);
        $this->assertFalse($r2->pagination->hasMore);
        $this->assertNull($r2->pagination->nextCursor);
    }
}

#[UseSchema(UserSchema::class)]
class CursorPaginationTestModel extends Model
{
    use HasSchema;
}
