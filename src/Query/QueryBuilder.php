<?php

declare(strict_types=1);

namespace Jengo\Schema\Query;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\ResultInterface;
use Config\Database;
use Jengo\Schema\Debug\QueryLogger;
use Jengo\Schema\Graph\Node;
use Jengo\Schema\Query\DTO\BuilderResult;
use Jengo\Schema\Query\DTO\PaginationOptions;
use Jengo\Schema\Query\DTO\ParamOptions;
use Jengo\Schema\Query\DTO\QueryOptions;
use Jengo\Schema\Query\DTO\SearchOptions;
use Jengo\Schema\Query\DTO\SortOptions;
use Jengo\Schema\Query\DTO\WhereValue;
use Jengo\Schema\Support\AliasGenerator;
use Jengo\Schema\Support\QueryUtils;
use RuntimeException;

final class QueryBuilder
{
    private ?BaseBuilder $builder  = null;
    private ?QueryOptions $options = null;
    private ?Node $rootNode        = null;

    public static function build(Node $rootNode, QueryOptions $options, QueryPlan $plan): self
    {
        $baseTable = QueryUtils::resolveTableFromSchema($rootNode->schema);
        $rootAlias = AliasGenerator::for($rootNode);
        $db        = Database::connect();

        // init builder
        $builder = $db->table("{$baseTable} AS {$rootAlias}");

        // build query
        self::applyRootSelect($builder, $plan, $rootAlias);

        self::applyWhere($builder, $options->params, $rootAlias);

        self::applySort($builder, $options->sort, $rootAlias);

        self::applySearch($builder, $rootNode, $options->search);

        self::applyJoins($builder, $rootNode, $plan);

        // any other feature related to query building can be done here
        $self = new self();

        $self->builder  = $builder;
        $self->options  = $options;
        $self->rootNode = $rootNode;

        return $self;
    }

    public function execute(): BuilderResult
    {
        $builder = $this->builder;
        $options = $this->options;

        if (! $builder || ! $options) {
            throw new RuntimeException('You need to build the query before executing');
        }

        if ($options->logger) {
            QueryLogger::enable();
        }

        // Calculate total count BEFORE cursor pagination filter is applied
        $total = $builder->countAllResults(false);

        // Apply cursor pagination filters if "after" option is provided
        $cursorApplied = false;
        if ($this->rootNode) {
            $after = $options->pagination->after ?? null;
            if (! empty($after)) {
                $cursorApplied = self::applyCursor($builder, $this->rootNode, $options);
            }
        }

        // When a cursor was applied, compute the effective offset page
        // (the page that contains the first row after the cursor)
        $effectivePage = null;
        if ($cursorApplied) {
            $countAfterCursor = $builder->countAllResults(false);
            $limit = $options->pagination->limit;
            if ($limit > 0) {
                $consumed = $total - $countAfterCursor;
                $effectivePage = intdiv($consumed, $limit) + 1;
            }
        }

        $result      = self::applyPagination($builder, $options->pagination);
        $resultArray = $result->getResultArray();

        QueryLogger::record();

        return new BuilderResult(
            total: $total,
            rows: $resultArray,
            effectivePage: $effectivePage,
        );
    }

    private static function applyCursor(BaseBuilder $builder, Node $rootNode, QueryOptions $options): bool
    {
        $after = $options->pagination->after ?? null;
        if (empty($after)) {
            return false;
        }

        $cursor = json_decode(base64_decode($after), true);
        if (!$cursor) {
            return false;
        }

        $db        = Database::connect();
        $baseTable = QueryUtils::resolveTableFromSchema($rootNode->schema);
        $rootAlias = AliasGenerator::for($rootNode);

        $lastSortValue = $cursor['v'] ?? null;
        $lastPkValue   = $cursor['k'] ?? null;

        $sortColumn    = $options->sort->column ?? $rootNode->schema->primaryKey->name ?? 'id';
        $sortDirection = $options->sort->direction->value ?? 'desc';
        $primaryKey    = $rootNode->schema->primaryKey->name ?? 'id';

        $isUnique = false;
        if ($sortColumn === $primaryKey) {
            $isUnique = true;
        } else {
            try {
                $indexes = $db->getIndexData($baseTable);
                foreach ($indexes as $index) {
                    if (in_array(strtoupper($index->type), ['PRIMARY', 'UNIQUE'], true)) {
                        if ($index->fields === [$sortColumn]) {
                            $isUnique = true;
                            break;
                        }
                    }
                }
            } catch (\Throwable $e) {}
        }

        $op = ($sortDirection === 'asc') ? '>' : '<';

        if ($isUnique) {
            $builder->where("{$rootAlias}.{$sortColumn} {$op}", $lastSortValue);
        } else {
            $builder->orderBy("{$rootAlias}.{$primaryKey}", $sortDirection);

            $builder->groupStart()
                    ->where("{$rootAlias}.{$sortColumn} {$op}", $lastSortValue)
                    ->orGroupStart()
                        ->where("{$rootAlias}.{$sortColumn}", $lastSortValue)
                        ->where("{$rootAlias}.{$primaryKey} {$op}", $lastPkValue)
                    ->groupEnd()
                ->groupEnd();
        }

        return true;
    }

    private static function applyRootSelect(BaseBuilder $builder, QueryPlan $plan, string $rootAlias): void
    {
        $baseSelects = ["{$rootAlias}.*"];

        if ($plan->selects[$rootAlias] ?? []) {
            $baseSelects = $plan->selects[$rootAlias];
        }

        $builder->select($baseSelects);
    }

    private static function applyWhere(BaseBuilder $builder, ParamOptions $paramOptions, string $rootAlias): void
    {
        foreach ($paramOptions->params as $key => $value) {
            self::applyWhereOnWhereValue($builder, $key, $value, $rootAlias, $paramOptions->isOr, false);
        }

        foreach ($paramOptions->whereNotInParams as $key => $value) {
            self::applyWhereOnWhereValue($builder, $key, $value, $rootAlias, $paramOptions->isOr, true);
        }
    }

    private static function getNodeRelationPath(Node $node): string
    {
        $parts = [];
        $curr  = $node;

        while ($curr !== null && $curr->edge !== null) {
            array_unshift($parts, $curr->edge->relation->name);
            $curr = $curr->parent;
        }

        return implode('.', $parts);
    }

    private static function applySearch(BaseBuilder $builder, Node $node, SearchOptions $search): void
    {
        if (! $search->value) {
            return;
        }

        $fields = [];
        $prefix = self::getNodeRelationPath($node);

        if (! empty($search->fields)) {
            foreach ($node->schema->fields as $f) {
                $qualified = $prefix !== '' ? "{$prefix}.{$f->name}" : $f->name;
                if (in_array($qualified, $search->fields, true)) {
                    $fields[] = $f->name;
                }
            }
            if ($node->schema->primaryKey) {
                $pkName      = $node->schema->primaryKey->name;
                $qualifiedPk = $prefix !== '' ? "{$prefix}.{$pkName}" : $pkName;
                if (in_array($qualifiedPk, $search->fields, true)) {
                    $fields[] = $pkName;
                }
            }
        } else {
            foreach ($node->schema->fields as $f) {
                if ($f->searchable) {
                    $fields[] = $f->name;
                }
            }
            if ($node->schema->primaryKey && $node->schema->primaryKey->searchable) {
                $fields[] = $node->schema->primaryKey->name;
            }
        }

        $alias = AliasGenerator::for($node);

        if (! empty($fields)) {
            $builder->groupStart();

            foreach ($fields as $field) {
                $builder->orLike(
                    sprintf('%s.%s', $alias, $field),
                    $search->value,
                    $search->side,
                    true,
                    $search->caseInsensitive ?? false,
                );
            }
            $builder->groupEnd();
        }

        foreach ($node->children as $child) {
            self::applySearch($builder, $child, $search);
        }
    }

    private static function applySort(BaseBuilder $builder, SortOptions $sort, string $rootAlias): void
    {
        if ($sort->column) {
            $builder->orderBy("{$rootAlias}.{$sort->column}", $sort->direction->value);
        }
    }

    private static function applyJoins(BaseBuilder $builder, Node $node, QueryPlan $plan): void
    {
        foreach ($node->children as $child) {
            $childAlias = AliasGenerator::for($child);

            $joins = $plan->joins[$childAlias] ?? null;

            if (! $joins) {
                continue;
            }

            $builder->join(...$joins);
            $builder->select($plan->selects[$childAlias]);

            self::applyJoins(builder: $builder, node: $child, plan: $plan);
        }
    }

    private static function applyPagination(BaseBuilder $builder, PaginationOptions $pagination): ResultInterface
    {
        $limit = $pagination->limit;
        $page  = $pagination->page;
        $after = $pagination->after ?? null;

        if ($limit === null || $limit === 0) {
            return $builder->get();
        }

        if (!empty($after)) {
            return $builder->get($limit, 0);
        }

        $offset = ($page - 1) * $limit;

        return $builder->get($limit, $offset);
    }

    private static function validateWhereValue(array $value)
    {
        $undefined = '&&&&&&&____UNDEFINED___&&&&&&&&___VALUE:NOT:DEFINED___AND:CANNOT:BE:CONFUSED:WITH:ANTOHER:VALUE_';
        $or        = array_key_exists('or', $value) ? $value['or'] : $undefined;
        $val       = array_key_exists('value', $value) ? $value['value'] : $undefined;

        if ($or === $undefined || $val === $undefined || ! is_bool($or)) {
            throw new RuntimeException('Invalid where clause value. Expected keys: "value" and "or". Provided value ' . json_encode($value) . ' Ensure that the value is an associative array with these keys or else provide a normal array/string value for the where clause.');
        }

        return new WhereValue(
            value: $val,
            or: $or,
        );
    }

    private static function applyWhereOnWhereValue(BaseBuilder $builder, mixed $key, mixed $arr, string $rootAlias, bool $globalIsOr, bool $isWhereIn = false): void
    {
        if ($isWhereIn) {
            if (! is_array($arr)) {
                return;
            }

            foreach ($arr as $value) {
                if (self::isAssociative($value)) {
                    $whereVal = self::validateWhereValue($value);
                    $val      = $whereVal->value;
                    $isOr     = $whereVal->or;

                    if (is_array($val)) {
                        if (self::isAssociative($val)) {
                            self::applyWhereOnWhereValue($builder, $key, $val, $rootAlias, $isOr, $isWhereIn);

                            continue;
                        }

                        if (! $isOr) {
                            $builder->whereNotIn("{$rootAlias}.{$key}", $val);
                        } else {
                            $builder->orWhereNotIn("{$rootAlias}.{$key}", $val);
                        }

                        continue;
                    }

                    if (! $isOr) {
                        $builder->where("{$rootAlias}.{$key} !=", $val);
                    } else {
                        $builder->orWhere("{$rootAlias}.{$key} !=", $val);
                    }

                    continue;
                }

                if (! $globalIsOr) {
                    $builder->whereNotIn("{$rootAlias}.{$key}", $value);
                } else {
                    $builder->orWhereNotIn("{$rootAlias}.{$key}", $value);
                }
            }

            return;
        }

        if (is_array($arr)) {
            foreach ($arr as $value) {
                if (self::isAssociative($value)) {
                    $whereVal = self::validateWhereValue($value);
                    $val      = $whereVal->value;
                    $isOr     = $whereVal->or;

                    if (is_array($val)) {
                        if (self::isAssociative($val)) {
                            self::applyWhereOnWhereValue($builder, $key, $val, $rootAlias, $isOr, $isWhereIn);

                            continue;
                        }

                        if (! $isOr) {
                            $builder->whereIn("{$rootAlias}.{$key}", $val);
                        } else {
                            $builder->orWhereIn("{$rootAlias}.{$key}", $val);
                        }

                        continue;
                    }

                    if (! $isOr) {
                        $builder->where("{$rootAlias}.{$key}", $val);
                    } else {
                        $builder->orWhere("{$rootAlias}.{$key}", $val);
                    }
                } else {
                    // non-associative array means it's a whereIn clause
                    if (! $globalIsOr) {
                        $builder->whereIn("{$rootAlias}.{$key}", $value);
                    } else {
                        $builder->orWhereIn("{$rootAlias}.{$key}", $value);
                    }
                }
            }

            return;
        }

        if (! $globalIsOr) {
            $builder->where("{$rootAlias}.{$key}", $arr);
        } else {
            $builder->orWhere("{$rootAlias}.{$key}", $arr);
        }
    }

    private static function isAssociative(array $arr): bool
    {
        return array_keys($arr) !== range(0, count($arr) - 1);
    }
}
