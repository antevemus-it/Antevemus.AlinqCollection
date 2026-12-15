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
 * FilteringOperations Trait
 *
 * Provides filtering and element selection operations for collections.
 * Callbacks follow ALinqCallable::withKey(): `($item, $key)` when they accept two
 * parameters, the item alone otherwise (review 2026-10-08, decision 4a).
 *
 * Contract since 1.3.0 (forward 015): a list comes out reindexed and a dictionary keeps
 * its keys (RN-02); first()/last() throw UnderflowException when nothing matches and the
 * *OrDefault() variants return the default (RN-11); negative counts throw
 * InvalidArgumentException instead of slicing from the tail (RN-13); element identity is
 * ALinqCallable::hashKey() (RN-06); a comparer may answer bool or `<=>` (RN-09).
 * whereIn()/whereNotIn()/whereBetween() (1.4.0) are sugar over where(): the field is read by
 * the shared accessor (`PropertyAccess` of antevemus/adeep-property-access, since 2.0.0),
 * `in`/`notIn` are strict (`in_array(..., true)`), `between` is inclusive and a null value
 * is never between. Since 2.2.0 (forward 047) distinct()/distinctBy() accept an
 * IALinqEqualityComparer as the identity (ALinqContract::distinct(), shared with the lazy side).
 *
 * @version    2.5.0
 * @package    antevemus
 * @subpackage alinq.traits
 * @author     Heliton Junior
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda. (https://antevemus.com.br)
 * @license    MIT License
 */
trait FilteringOperations
{
    /**
     * Filter elements (Where in LINQ)
     * Reindexes numeric arrays (lists), preserves keys for associative arrays
     */
    #[\NoDiscard]
    public function where(callable $predicate): IALinqCollection
    {
        $filtered = array_filter($this->items, ALinqCallable::withKey($predicate), ARRAY_FILTER_USE_BOTH);

        return new self(ALinqContract::shapeLike($this->items, $filtered));
    }

    /**
     * Keep the items whose field is one of $values, by strict identity (`in_array(..., true)`)
     *
     * Sugar over where(): a list comes out reindexed, a dictionary keeps its keys.
     *
     * @param string $field Property name or dot-notation path, read by the shared accessor (PropertyAccess)
     * @param array $values The accepted values
     */
    #[\NoDiscard]
    public function whereIn(string $field, array $values): IALinqCollection
    {
        return $this->where(ALinqContract::fieldPredicate('in', $field, [$values]));
    }

    /**
     * Keep the items whose field is none of $values, by strict identity (`in_array(..., true)`)
     *
     * Sugar over where(): a list comes out reindexed, a dictionary keeps its keys.
     *
     * @param string $field Property name or dot-notation path, read by the shared accessor (PropertyAccess)
     * @param array $values The rejected values
     */
    #[\NoDiscard]
    public function whereNotIn(string $field, array $values): IALinqCollection
    {
        return $this->where(ALinqContract::fieldPredicate('notIn', $field, [$values]));
    }

    /**
     * Keep the items whose field lies in [$min, $max], bounds included; a null field is
     * never between (the query builder's rule)
     *
     * Sugar over where(): a list comes out reindexed, a dictionary keeps its keys.
     *
     * @param string $field Property name or dot-notation path, read by the shared accessor (PropertyAccess)
     */
    #[\NoDiscard]
    public function whereBetween(string $field, mixed $min, mixed $max): IALinqCollection
    {
        return $this->where(ALinqContract::fieldPredicate('between', $field, [$min, $max]));
    }

    /**
     * Take first n elements (Take in LINQ)
     *
     * @throws InvalidArgumentException when $count is negative
     */
    #[\NoDiscard]
    public function take(int $count): IALinqCollection
    {
        ALinqContract::requireAtLeast($count, 0, 'count', 'take');

        return new self(ALinqContract::shapeLike($this->items, array_slice($this->items, 0, $count, true)));
    }

    /**
     * Skip first n elements (Skip in LINQ)
     *
     * @throws InvalidArgumentException when $count is negative
     */
    #[\NoDiscard]
    public function skip(int $count): IALinqCollection
    {
        ALinqContract::requireAtLeast($count, 0, 'count', 'skip');

        return new self(ALinqContract::shapeLike($this->items, array_slice($this->items, $count, null, true)));
    }

    /**
     * Get distinct elements (Distinct in LINQ)
     *
     * Identity is ALinqCallable::hashKey(): strict and type-aware for scalars, by value for
     * arrays, by identity for objects. Since 2.2.0 an IALinqEqualityComparer (for instance
     * `StringComparer::culture('pt_BR', ignoreCase: true)`) may decide instead: its hash() is
     * the bucket and its equals() decides inside the bucket. The first occurrence wins; a
     * dictionary keeps the key of that occurrence.
     *
     * @param callable|null $keySelector `fn($item)` or `fn($item, $key)`; the item itself when null
     * @param IALinqEqualityComparer|null $comparer Identity of the item or of its selected key
     */
    #[\NoDiscard]
    public function distinct(?callable $keySelector = null, ?IALinqEqualityComparer $comparer = null): IALinqCollection
    {
        $selector = $keySelector === null ? null : ALinqCallable::withKey($keySelector);
        $result = iterator_to_array(ALinqContract::distinct($this->items, $selector, $comparer), true);

        return new self(ALinqContract::shapeLike($this->items, $result));
    }

    /**
     * Get first element matching predicate or the default (FirstOrDefault in LINQ)
     *
     * A stored null is an element like any other: only the absence of a match returns
     * the default (RN-05).
     */
    #[\NoDiscard]
    public function firstOrDefault($default = null, ?callable $predicate = null)
    {
        $key = $this->firstKey($predicate);
        return $key === null ? $default : $this->items[$key];
    }

    /**
     * Get last element matching predicate or the default (LastOrDefault in LINQ)
     */
    #[\NoDiscard]
    public function lastOrDefault($default = null, ?callable $predicate = null)
    {
        $key = $this->lastKey($predicate);
        return $key === null ? $default : $this->items[$key];
    }

    /**
     * Get first element matching predicate (First in LINQ)
     *
     * @throws UnderflowException when the collection is empty or no element matches
     */
    #[\NoDiscard]
    public function first(?callable $predicate = null)
    {
        $key = $this->firstKey($predicate);
        if ($key === null) {
            throw new UnderflowException(
                $predicate === null
                    ? 'Cannot take first() of an empty collection.'
                    : 'first(): no element matches the predicate.'
            );
        }
        return $this->items[$key];
    }

    /**
     * Get last element matching predicate (Last in LINQ)
     *
     * @throws UnderflowException when the collection is empty or no element matches
     */
    #[\NoDiscard]
    public function last(?callable $predicate = null)
    {
        $key = $this->lastKey($predicate);
        if ($key === null) {
            throw new UnderflowException(
                $predicate === null
                    ? 'Cannot take last() of an empty collection.'
                    : 'last(): no element matches the predicate.'
            );
        }
        return $this->items[$key];
    }

    /**
     * Key of the first matching element, null when there is none.
     */
    private function firstKey(?callable $predicate): int|string|null
    {
        if ($predicate === null) {
            return array_key_first($this->items);
        }

        return array_find_key($this->items, ALinqCallable::withKey($predicate));
    }

    /**
     * Key of the last matching element, null when there is none. The predicate sees the
     * real key (review 2026-10-08, 2.5).
     */
    private function lastKey(?callable $predicate): int|string|null
    {
        if ($predicate === null) {
            return array_key_last($this->items);
        }

        return array_find_key(array_reverse($this->items, true), ALinqCallable::withKey($predicate));
    }

    /**
     * Get single element matching predicate or the default if none (SingleOrDefault in LINQ)
     *
     * @throws OverflowException when more than one element matches
     */
    #[\NoDiscard]
    public function singleOrDefault($default = null, ?callable $predicate = null)
    {
        $filtered = $predicate === null
            ? $this->items
            : array_filter($this->items, ALinqCallable::withKey($predicate), ARRAY_FILTER_USE_BOTH);

        if (count($filtered) > 1) {
            // Same messages as single() and the lazy side (1.4.2).
            throw new OverflowException($predicate === null
                ? 'Sequence contains more than one element.'
                : 'Sequence contains more than one matching element.');
        }

        return count($filtered) === 0 ? $default : $filtered[array_key_first($filtered)];
    }

    /**
     * Find the first key that matches the predicate
     * Leverages PHP 8.4's array_find_key function
     */
    #[\NoDiscard]
    public function findKey(callable $predicate)
    {
        return array_find_key($this->items, ALinqCallable::withKey($predicate));
    }

    /**
     * Check if the given key exists in the collection.
     *
     * @param int|string $key The key to check for existence.
     * @return bool Returns true if the key exists, false otherwise.
     */
    #[\NoDiscard]
    public function keyExists(int|string $key): bool
    {
        return array_key_exists($key, $this->items);
    }

    /**
     * Chunk the collection into collections of at most $size items (Chunk in LINQ)
     *
     * The result is a list of ALinqCollection chunks, so each chunk stays queryable
     * (`chunk(100)->select(fn($c) => $c->sum())`); use `$chunk->toArray()` when a native
     * array is needed (no copy). Inside each chunk a list is reindexed and a dictionary
     * keeps its keys.
     *
     * @throws InvalidArgumentException when $size is below 1
     */
    #[\NoDiscard]
    public function chunk(int $size): IALinqCollection
    {
        ALinqContract::requireAtLeast($size, 1, 'size', 'chunk');

        $chunks = [];
        foreach (array_chunk($this->items, $size, !array_is_list($this->items)) as $chunk) {
            $chunks[] = new self($chunk);
        }
        return new self($chunks);
    }

    /**
     * Pad the collection to the specified length
     *
     * A dictionary keeps its keys and the padding is appended.
     *
     * @throws InvalidArgumentException when $size is negative
     */
    #[\NoDiscard]
    public function pad(int $size, $value): IALinqCollection
    {
        ALinqContract::requireAtLeast($size, 0, 'size', 'pad');

        $items = $this->items;
        for ($count = count($items); $count < $size; $count++) {
            $items[] = $value;
        }
        return new self($items);
    }

    /**
     * Randomize the order of items in the collection
     *
     * A dictionary keeps each item under its key; only the order changes.
     */
    #[\NoDiscard]
    public function shuffle(): IALinqCollection
    {
        if (array_is_list($this->items)) {
            $items = $this->items;
            shuffle($items);
            return new self($items);
        }

        $keys = array_keys($this->items);
        shuffle($keys);
        $items = [];
        foreach ($keys as $key) {
            $items[$key] = $this->items[$key];
        }
        return new self($items);
    }

    /**
     * Determines whether the collection contains a specified element
     *
     * @param mixed $value The value to locate in the collection
     * @param callable|null $comparer Optional `fn($item, $value): bool|int`; a bool answer is
     *                                taken as is, an int answer follows `<=>` (0 = equal)
     * @return bool True if the collection contains the specified element, otherwise false
     */
    #[\NoDiscard]
    public function contains($value, ?callable $comparer = null): bool
    {
        if ($comparer !== null) {
            $equals = ALinqContract::equality($comparer);
            return array_any($this->items, fn($item) => $equals($item, $value));
        }
        return in_array($value, $this->items, true);
    }

    /**
     * Returns distinct elements from a sequence based on a key selector function
     *
     * Same identity rule as distinct() (ALinqCallable::hashKey(), or the comparer since 2.2.0).
     *
     * @param callable $keySelector A function to extract the key for each element
     * @param IALinqEqualityComparer|null $comparer Identity of the selected key (since 2.2.0)
     * @return self A collection of distinct elements based on the key selector
     */
    #[\NoDiscard]
    public function distinctBy(callable $keySelector, ?IALinqEqualityComparer $comparer = null): IALinqCollection
    {
        return $this->distinct($keySelector, $comparer);
    }
}
