<?php

declare(strict_types=1);

namespace Antevemus\ALinq\Traits;

use Antevemus\ALinq\Helpers\ALinqCallable;
use Antevemus\ALinq\Helpers\ALinqContract;
use Antevemus\ALinq\Interfaces\IALinqCollection;
use Antevemus\ALinq\Interfaces\IALinqEqualityComparer;
use InvalidArgumentException;
use OverflowException;
use UnderflowException;

/**
 * AggregationOperations Trait
 *
 * Provides LINQ-style aggregation operations for collections.
 *
 * Contract since 1.3.0 (forward 015): `null` values are ignored by sum(), average(),
 * min(), max() and product() (nullable semantics of LINQ); a value that is not numeric
 * (sum/average/product) or not comparable (min/max) throws InvalidArgumentException;
 * average(), min(), max(), minBy() and maxBy() throw UnderflowException on an empty
 * collection (or one with only nulls); sum() of nothing is 0 and product() of nothing is 1
 * (RN-11, RN-15). all() without a predicate asks whether every item is truthy and is
 * vacuously true on an empty collection; any() without a predicate still means "has at
 * least one item" (RN-14). single() (1.4.0) is the LINQ `Single`: exactly one element, or
 * exactly one that satisfies the predicate, else UnderflowException (none) or
 * OverflowException (more than one), with the messages of the lazy side
 * (ALinqContract::single()).
 *
 * Since 2.1.0 (forward 036): minOrDefault(), maxOrDefault(), averageOrDefault(),
 * minByOrDefault() and maxByOrDefault() answer exactly as their siblings, except that the
 * UnderflowException of "nothing to aggregate" (empty, or only nulls where the sibling skips
 * them) becomes the given default. They run on the same private helpers as the siblings,
 * so every other exception (not comparable, not numeric, a throwing selector) is the same.
 *
 * Since 2.2.0 (forward 047): min(), max(), minBy(), maxBy() and their *OrDefault() variants
 * accept a comparer `fn($a, $b): int` (the `IComparer` overloads of .NET 6, e.g.
 * `StringComparer::culture('pt_BR')`); with a comparer null values are still skipped by
 * min()/max(), and the comparer, not comparableValue(), decides what can be compared. The
 * comparison is ALinqContract::isMoreExtreme(), shared with the lazy side. countBy() and
 * aggregateBy() no longer build the groups (one counter or accumulator per key,
 * ALinqContract::countByKey()/aggregateByKey(): same answers, less memory); the `$key` that
 * aggregateBy() hands to `$func` is, as always, the position of the item inside its group.
 * implode() joins the text of the items.
 *
 * Since 2.4.0: countBy() and aggregateBy() take an IALinqEqualityComparer for the keys (the
 * keys equal under it are one group, named by the first seen), and aggregateBy() takes a seed
 * selector `fn($key)` that returns the seed of each group (the `seedSelector` of .NET 9).
 *
 * @version    2.5.0
 * @package    antevemus
 * @subpackage alinq.traits
 * @author     Heliton Junior
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda. (https://antevemus.com.br)
 * @license    MIT License
 */
trait AggregationOperations
{
    /**
     * Check if any element satisfies predicate (Any in LINQ)
     * Without a predicate: whether the collection has at least one element.
     */
    #[\NoDiscard]
    public function any(?callable $predicate = null): bool
    {
        if ($predicate === null) {
            return count($this->items) > 0;
        }
        return array_any($this->items, ALinqCallable::withKey($predicate));
    }

    /**
     * The single element, or the single element that satisfies the predicate (Single in LINQ)
     *
     * singleOrDefault() is the tolerant variant (default instead of UnderflowException).
     *
     * @param callable|null $predicate `fn($item)` or `fn($item, $key)`
     * @throws UnderflowException when the collection is empty or no element matches
     * @throws OverflowException when more than one element (or matching element) exists
     */
    #[\NoDiscard]
    public function single(?callable $predicate = null): mixed
    {
        return ALinqContract::single($this->items, $predicate === null ? null : ALinqCallable::withKey($predicate));
    }

    /**
     * Check if all elements satisfy predicate (All in LINQ)
     * Without a predicate: whether every element is truthy. Vacuously true when empty.
     */
    #[\NoDiscard]
    public function all(?callable $predicate = null): bool
    {
        $predicate = $predicate === null ? static fn($item) => (bool) $item : ALinqCallable::withKey($predicate);
        return array_all($this->items, $predicate);
    }

    /**
     * Values produced by a selector, one per item, in order (the selector receives
     * `($item, $key)` when it accepts two parameters, review 2026-10-08, decision 4a).
     *
     * @param callable|null $selector
     * @return array<array-key, mixed> keyed by the item key
     */
    private function selectValues(?callable $selector): array
    {
        if ($selector === null) {
            return $this->items;
        }

        $selector = ALinqCallable::withKey($selector);
        $values = [];
        foreach ($this->items as $key => $item) {
            $values[$key] = $selector($item, $key);
        }
        return $values;
    }

    /**
     * Numeric values of the collection with nulls dropped (RN-15).
     *
     * @return list<int|float>
     * @throws InvalidArgumentException for a value that is not numeric
     */
    private function numericValues(?callable $selector, string $operation): array
    {
        $values = [];
        foreach ($this->selectValues($selector) as $key => $value) {
            $number = ALinqContract::numericValue($value, $key, $operation);
            if ($number !== null) {
                $values[] = $number;
            }
        }
        return $values;
    }

    /**
     * Get sum of elements (Sum in LINQ); 0 when there is nothing to add.
     *
     * @throws InvalidArgumentException for a value that is not numeric
     */
    #[\NoDiscard]
    public function sum(?callable $selector = null): int|float
    {
        return array_sum($this->numericValues($selector, 'sum'));
    }

    /**
     * Get average of elements (Average in LINQ)
     *
     * @throws UnderflowException when the collection is empty or holds only nulls
     * @throws InvalidArgumentException for a value that is not numeric
     */
    #[\NoDiscard]
    public function average(?callable $selector = null): int|float
    {
        return $this->mean($selector, false, null);
    }

    /**
     * Get average of elements, or the default when there is nothing to average
     * (AverageOrDefault: LINQ's nullable Average, with a chosen default instead of null)
     *
     * The same answer as average(), except that an empty collection (or one with only nulls)
     * returns $default instead of throwing.
     *
     * @param mixed $default Returned when there is no non-null value
     * @param callable|null $selector `fn($item)` or `fn($item, $key)`
     * @throws InvalidArgumentException for a value that is not numeric (as average())
     */
    #[\NoDiscard]
    public function averageOrDefault(mixed $default = null, ?callable $selector = null): mixed
    {
        return $this->mean($selector, true, $default);
    }

    /**
     * Arithmetic mean of the numeric values, nulls skipped; when there is none, $default
     * ($orDefault) or UnderflowException.
     */
    private function mean(?callable $selector, bool $orDefault, mixed $default): mixed
    {
        $values = $this->numericValues($selector, 'average');
        if ($values === []) {
            if ($orDefault) {
                return $default;
            }
            throw new UnderflowException('Cannot compute average() of an empty collection (null values are skipped).');
        }
        return array_sum($values) / count($values);
    }

    /**
     * Get minimum value (Min in LINQ)
     *
     * @param callable|null $selector `fn($item)` or `fn($item, $key)`
     * @param callable|null $comparer `fn($a, $b): int` in the `<=>` convention (since 2.2.0); `<=>` when null
     * @throws UnderflowException when the collection is empty or holds only nulls
     * @throws InvalidArgumentException for a value that is not comparable (without a comparer)
     */
    #[\NoDiscard]
    public function min(?callable $selector = null, ?callable $comparer = null)
    {
        return $this->extreme($selector, $comparer, 'min', -1, false, null);
    }

    /**
     * Get minimum value, or the default when there is none (MinOrDefault: LINQ's nullable
     * Min, with a chosen default instead of null)
     *
     * The same answer as min(), except that an empty collection (or one with only nulls)
     * returns $default instead of throwing. A `null` default is indistinguishable from
     * "nothing to compare", as in firstOrDefault().
     *
     * @param mixed $default Returned when there is no non-null value
     * @param callable|null $selector `fn($item)` or `fn($item, $key)`
     * @param callable|null $comparer `fn($a, $b): int` (since 2.2.0); `<=>` when null
     * @throws InvalidArgumentException for a value that is not comparable (as min())
     */
    #[\NoDiscard]
    public function minOrDefault(mixed $default = null, ?callable $selector = null, ?callable $comparer = null): mixed
    {
        return $this->extreme($selector, $comparer, 'min', -1, true, $default);
    }

    /**
     * Get maximum value (Max in LINQ)
     *
     * @param callable|null $selector `fn($item)` or `fn($item, $key)`
     * @param callable|null $comparer `fn($a, $b): int` in the `<=>` convention (since 2.2.0); `<=>` when null
     * @throws UnderflowException when the collection is empty or holds only nulls
     * @throws InvalidArgumentException for a value that is not comparable (without a comparer)
     */
    #[\NoDiscard]
    public function max(?callable $selector = null, ?callable $comparer = null)
    {
        return $this->extreme($selector, $comparer, 'max', 1, false, null);
    }

    /**
     * Get maximum value, or the default when there is none (MaxOrDefault: LINQ's nullable
     * Max, with a chosen default instead of null)
     *
     * The same answer as max(), except that an empty collection (or one with only nulls)
     * returns $default instead of throwing.
     *
     * @param mixed $default Returned when there is no non-null value
     * @param callable|null $selector `fn($item)` or `fn($item, $key)`
     * @param callable|null $comparer `fn($a, $b): int` (since 2.2.0); `<=>` when null
     * @throws InvalidArgumentException for a value that is not comparable (as max())
     */
    #[\NoDiscard]
    public function maxOrDefault(mixed $default = null, ?callable $selector = null, ?callable $comparer = null): mixed
    {
        return $this->extreme($selector, $comparer, 'max', 1, true, $default);
    }

    /**
     * Smallest ($direction -1) or largest (1) value, nulls skipped; without a comparer only
     * comparable values are accepted; when there is none, $default ($orDefault) or
     * UnderflowException.
     */
    private function extreme(?callable $selector, ?callable $comparer, string $operation, int $direction, bool $orDefault, mixed $default): mixed
    {
        $found = false;
        $extreme = null;
        foreach ($this->selectValues($selector) as $key => $value) {
            if ($comparer === null) {
                $value = ALinqContract::comparableValue($value, $key, $operation);
            }
            if ($value === null) {
                continue;
            }
            if (!$found || ALinqContract::isMoreExtreme($value, $extreme, $direction, $comparer)) {
                $extreme = $value;
                $found = true;
            }
        }

        if (!$found) {
            if ($orDefault) {
                return $default;
            }
            throw new UnderflowException(sprintf('Cannot compute %s() of an empty collection (null values are skipped).', $operation));
        }
        return $extreme;
    }

    /**
     * Get product of elements; 1 when there is nothing to multiply (empty product).
     *
     * @throws InvalidArgumentException for a value that is not numeric
     */
    #[\NoDiscard]
    public function product(?callable $selector = null): int|float
    {
        return array_product($this->numericValues($selector, 'product'));
    }

    /**
     * Count occurrences of values in the collection
     */
    #[\NoDiscard]
    public function countValues(): array
    {
        return array_count_values($this->items);
    }

    /**
     * Perform a custom aggregation operation (Aggregate in LINQ); `$func($carry, $item, $key)`
     */
    #[\NoDiscard]
    public function aggregate($seed, callable $func)
    {
        return array_reduce(
            array_keys($this->items),
            fn($carry, $key) => $func($carry, $this->items[$key], $key),
            $seed
        );
    }

    /**
     * Applies an accumulator function over each group of elements in a sequence (AggregateBy in .NET 9)
     *
     * `$func($carry, $item, $position)`: the third argument is the position of the item inside
     * its group (0, 1, ...), not its key in the source; every group starts from the same
     * $seed. Since 2.2.0 the groups are not built: one accumulator per key.
     *
     * $seed is the seed of every group whatever its type (a Closure seed is the accumulator
     * itself). Since 2.4.0 a seed selector `fn($key)` may give each group its own seed instead
     * (the `seedSelector` of .NET 9): it is called once per group, when the group starts, with
     * the key of the group, and $seed is then ignored (`aggregateBy($key, null, $func,
     * seedSelector: fn($k) => ...)`). A comparer may decide which keys are equal: the first key
     * seen names the group.
     *
     * @param callable $keySelector `fn($item)` or `fn($item, $key)`, returning int, string or BackedEnum
     * @param mixed $seed The initial accumulator value of every group (ignored when $seedSelector is given)
     * @param callable $func `fn($carry, $item, $position)`
     * @param IALinqEqualityComparer|null $comparer The identity of the keys (since 2.4.0)
     * @param callable|null $seedSelector `fn($key)`, the seed of each group (since 2.4.0)
     * @return self `key => accumulator`, keys in first-appearance order
     * @throws InvalidArgumentException when the selector returns a key that is not int, string or BackedEnum
     */
    #[\NoDiscard]
    public function aggregateBy(callable $keySelector, $seed, callable $func, ?IALinqEqualityComparer $comparer = null, ?callable $seedSelector = null): IALinqCollection
    {
        // The message of an invalid key names groupBy(), as it has since 1.3.0 (RN-01, 2.2.0).
        return new self(ALinqContract::aggregateByKey($this->items, ALinqCallable::withKey($keySelector), $seed, $func, 'groupBy', $comparer, $seedSelector));
    }

    /**
     * Groups elements by a specified key and counts the elements in each group (CountBy in .NET 9)
     *
     * Since 2.2.0 the groups are not built: one counter per key. Since 2.4.0 a comparer may
     * decide which keys are equal: the first key seen names the group.
     *
     * @param callable $keySelector `fn($item)` or `fn($item, $key)`, returning int, string or BackedEnum
     * @param IALinqEqualityComparer|null $comparer The identity of the keys (since 2.4.0)
     * @return self `key => count`, keys in first-appearance order
     * @throws InvalidArgumentException when the selector returns a key that is not int, string or BackedEnum
     */
    #[\NoDiscard]
    public function countBy(callable $keySelector, ?IALinqEqualityComparer $comparer = null): IALinqCollection
    {
        // The message of an invalid key names groupBy(), as it has since 1.3.0 (RN-01, 2.2.0).
        return new self(ALinqContract::countByKey($this->items, ALinqCallable::withKey($keySelector), 'groupBy', $comparer));
    }

    /**
     * Join the text of the items (or of the selected values) with a separator (since 2.2.0)
     *
     * A string, an int, a float (PHP's text) or a Stringable is accepted; null is the empty
     * text (as `string.Join` in .NET); a bool, an array or another object throws instead of
     * PHP's silent `"1"`/`""` or its "Array to string conversion" warning. An empty
     * collection gives ''.
     *
     * @param string $separator Placed between two items
     * @param callable|null $selector `fn($item)` or `fn($item, $key)`
     * @throws InvalidArgumentException for a value that has no text
     */
    #[\NoDiscard]
    public function implode(string $separator = '', ?callable $selector = null): string
    {
        return ALinqContract::implode($this->items, $separator, $selector === null ? null : ALinqCallable::withKey($selector));
    }

    /**
     * Returns the element with the largest key (MaxBy in LINQ)
     *
     * @param callable $keySelector A function to extract the comparison key from each element
     * @param callable|null $comparer `fn($keyA, $keyB): int` (since 2.2.0); `<=>` when null
     * @return mixed The first element whose key is the largest
     * @throws UnderflowException when the collection is empty
     */
    #[\NoDiscard]
    public function maxBy(callable $keySelector, ?callable $comparer = null): mixed
    {
        return $this->extremeBy($keySelector, $comparer, 'maxBy', 1, false, null);
    }

    /**
     * Returns the element with the largest key, or the default when the collection is empty
     * (MaxByOrDefault: LINQ's MaxBy over a nullable source, with a chosen default)
     *
     * The same answer as maxBy(), except that an empty collection returns $default instead
     * of throwing; like maxBy(), a null key is compared, not skipped.
     *
     * @param mixed $default Returned when the collection is empty
     * @param callable $keySelector `fn($item)` or `fn($item, $key)`
     * @param callable|null $comparer `fn($keyA, $keyB): int` (since 2.2.0); `<=>` when null
     * @return mixed The first element whose key is the largest, or $default
     */
    #[\NoDiscard]
    public function maxByOrDefault(mixed $default, callable $keySelector, ?callable $comparer = null): mixed
    {
        return $this->extremeBy($keySelector, $comparer, 'maxBy', 1, true, $default);
    }

    /**
     * Returns the element with the smallest key (MinBy in LINQ)
     *
     * @param callable $keySelector A function to extract the comparison key from each element
     * @param callable|null $comparer `fn($keyA, $keyB): int` (since 2.2.0); `<=>` when null
     * @return mixed The first element whose key is the smallest
     * @throws UnderflowException when the collection is empty
     */
    #[\NoDiscard]
    public function minBy(callable $keySelector, ?callable $comparer = null): mixed
    {
        return $this->extremeBy($keySelector, $comparer, 'minBy', -1, false, null);
    }

    /**
     * Returns the element with the smallest key, or the default when the collection is empty
     * (MinByOrDefault: LINQ's MinBy over a nullable source, with a chosen default)
     *
     * The same answer as minBy(), except that an empty collection returns $default instead
     * of throwing; like minBy(), a null key is compared, not skipped.
     *
     * @param mixed $default Returned when the collection is empty
     * @param callable $keySelector `fn($item)` or `fn($item, $key)`
     * @param callable|null $comparer `fn($keyA, $keyB): int` (since 2.2.0); `<=>` when null
     * @return mixed The first element whose key is the smallest, or $default
     */
    #[\NoDiscard]
    public function minByOrDefault(mixed $default, callable $keySelector, ?callable $comparer = null): mixed
    {
        return $this->extremeBy($keySelector, $comparer, 'minBy', -1, true, $default);
    }

    /**
     * First element whose key is the smallest ($direction -1) or the largest (1); when the
     * collection is empty, $default ($orDefault) or UnderflowException.
     */
    private function extremeBy(callable $keySelector, ?callable $comparer, string $operation, int $direction, bool $orDefault, mixed $default): mixed
    {
        if ($this->items === []) {
            if ($orDefault) {
                return $default;
            }
            throw new UnderflowException(sprintf('Cannot compute %s() of an empty collection.', $operation));
        }

        $keySelector = ALinqCallable::withKey($keySelector);
        $extremeItem = null;
        $extremeKey = null;
        $first = true;
        foreach ($this->items as $itemKey => $item) {
            $key = $keySelector($item, $itemKey);
            if ($first || ALinqContract::isMoreExtreme($key, $extremeKey, $direction, $comparer)) {
                $extremeItem = $item;
                $extremeKey = $key;
                $first = false;
            }
        }

        return $extremeItem;
    }
}
