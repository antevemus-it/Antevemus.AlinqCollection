<?php

declare(strict_types=1);

namespace Antevemus\ALinq\Traits;

use Antevemus\ALinq\Helpers\ALinqCallable;
use Antevemus\ALinq\Helpers\ALinqContract;
use Antevemus\ALinq\Interfaces\IALinqCollection;
use Antevemus\ALinq\Interfaces\IALinqEqualityComparer;

/**
 * JoiningOperations Trait
 *
 * Provides LINQ-style joining and set operations for collections.
 *
 * Contract since 1.3.0 (forward 015): every key and element comparison uses
 * ALinqCallable::hashKey(), strict and type-aware (`1`, `'1'`, `1.0` and `true` are four
 * different values; arrays compare by value, objects by identity), so `join` on an int key
 * does not match a string key coming from PDO: cast on the caller side (RN-06).
 * `intersect`/`except` are set operations (deduplicated) that keep the keys of a
 * dictionary and reindex a list (RN-02); `concat` is a sequence operation and always
 * returns a reindexed list (RN-17); a comparer may answer bool or `<=>` (RN-09).
 * leftJoin()/rightJoin()/fullJoin() (1.4.0) are the outer joins of .NET 10/11 LINQ, shared
 * with the lazy side (ALinqContract::outerJoin()).
 *
 * Since 2.2.0 (forward 047): join()/groupJoin() accept any iterable as the inner side (an
 * array, a generator, an ALinqCollection, an ALinqLazyCollection), read once; the answers
 * are those of the array form. exceptByKeys()/intersectByKeys() are the `ExceptBy`/
 * `IntersectBy` of .NET 6 (the second argument is a sequence of keys), on
 * ALinqContract::setByKeys(), shared with the lazy side. exceptBy()/intersectBy() keep their
 * MoreLINQ-style answer (a sequence of elements, the selector applied to both sides).
 *
 * Since 2.4.0 every join (join, groupJoin, leftJoin, rightJoin, fullJoin) and every set
 * operation by key or element (intersect, except, intersectBy, exceptBy, unionBy,
 * exceptByKeys, intersectByKeys) takes an IALinqEqualityComparer as its last parameter: its
 * hash() indexes, its equals() confirms (linear time, never a comparison of every pair), and in
 * a set the first item of each key is the one kept. join()/groupJoin() run on
 * ALinqContract::innerJoin()/groupJoin() under a comparer (shared with the lazy side, which
 * gained them in 2.4.0), and the set operations on ALinqContract::setByElements()/union()/
 * setByKeys(); without a comparer they keep the code of 2.3.1 (the same answers, and no cost
 * added to the path that does not use a comparer).
 *
 * @version    2.5.0
 * @package    antevemus
 * @subpackage alinq.traits
 * @author     Heliton Junior
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda. (https://antevemus.com.br)
 * @license    MIT License
 */
trait JoiningOperations
{
    /**
     * Join with another collection (Join in LINQ)
     *
     * The inner side is indexed once by key identity (O(n + m) instead of the nested loop
     * of 1.2.0, review 2026-10-08, 3.23). A null key on either side never matches, as in
     * LINQ and SQL. Since 2.2.0 the inner side may be any iterable (a generator, an
     * ALinqCollection, an ALinqLazyCollection over a cursor): it is read once.
     *
     * Since 2.4.0 a comparer may decide which keys match (for instance
     * `StringComparer::ordinalIgnoreCase()` for e-mails): the inner side is indexed by its
     * hash() and each match is confirmed by its equals(), so the join stays linear.
     *
     * @param iterable $inner The inner sequence (an array before 2.2.0)
     * @param IALinqEqualityComparer|null $comparer The identity of the keys (since 2.4.0); strict identity when null
     */
    #[\NoDiscard]
    public function join(iterable $inner, callable $outerKeySelector, callable $innerKeySelector, callable $resultSelector, ?IALinqEqualityComparer $comparer = null): IALinqCollection
    {
        if ($comparer !== null) {
            return new self(iterator_to_array(
                ALinqContract::innerJoin($this->items, $inner, $outerKeySelector, $innerKeySelector, $resultSelector, $comparer),
                false
            ));
        }

        $outerKeySelector = ALinqCallable::withKey($outerKeySelector);
        $innerGrouped = self::indexByKey($inner, $innerKeySelector);

        $result = [];
        foreach ($this->items as $outerKeyIndex => $outer) {
            $outerKey = $outerKeySelector($outer, $outerKeyIndex);
            if ($outerKey === null) {
                continue;
            }
            foreach ($innerGrouped[ALinqCallable::hashKey($outerKey)] ?? [] as $innerItem) {
                $result[] = $resultSelector($outer, $innerItem);
            }
        }
        return new self($result);
    }

    /**
     * Left join with another collection (GroupJoin in LINQ)
     *
     * The matched group handed to the result selector is an ALinqCollection (docs/en/api/joining.md),
     * empty when nothing matches. A null key on either side never matches, as in LINQ and
     * SQL: an outer item with a null key gets an empty group. Since 2.2.0 the inner side may
     * be any iterable, read once; since 2.4.0 a comparer may decide which keys match, as in join().
     *
     * @param iterable $inner The inner sequence (an array before 2.2.0)
     * @param IALinqEqualityComparer|null $comparer The identity of the keys (since 2.4.0); strict identity when null
     */
    #[\NoDiscard]
    public function groupJoin(iterable $inner, callable $outerKeySelector, callable $innerKeySelector, callable $resultSelector, ?IALinqEqualityComparer $comparer = null): IALinqCollection
    {
        if ($comparer !== null) {
            return new self(iterator_to_array(
                ALinqContract::groupJoin($this->items, $inner, $outerKeySelector, $innerKeySelector, $resultSelector, $comparer),
                false
            ));
        }

        $outerKeySelector = ALinqCallable::withKey($outerKeySelector);
        $innerGrouped = self::indexByKey($inner, $innerKeySelector);

        $result = [];
        foreach ($this->items as $outerKeyIndex => $outer) {
            $outerKey = $outerKeySelector($outer, $outerKeyIndex);
            $matches = $outerKey === null ? [] : ($innerGrouped[ALinqCallable::hashKey($outerKey)] ?? []);
            $result[] = $resultSelector($outer, new self($matches));
        }

        return new self($result);
    }

    /**
     * Left outer join (LeftJoin in .NET 10/11 LINQ)
     *
     * Every outer item appears: once per matching inner item, or once with `null` as the
     * inner side when nothing matches (a null key never matches). The result selector
     * receives `($outer, $inner|null)`; without it each result is the pair
     * `[$outer, $inner|null]`. Always a list, in outer order.
     *
     * @param iterable $inner
     * @param callable $outerKeySelector `fn($outer)` or `fn($outer, $key)`
     * @param callable $innerKeySelector `fn($inner)` or `fn($inner, $key)`
     * @param callable|null $resultSelector `fn($outer, $inner)`
     * @param IALinqEqualityComparer|null $comparer The identity of the keys (since 2.4.0); strict identity when null
     */
    #[\NoDiscard]
    public function leftJoin(iterable $inner, callable $outerKeySelector, callable $innerKeySelector, ?callable $resultSelector = null, ?IALinqEqualityComparer $comparer = null): IALinqCollection
    {
        return new self(iterator_to_array(
            ALinqContract::outerJoin('left', $this->items, $inner, $outerKeySelector, $innerKeySelector, $resultSelector, $comparer),
            false
        ));
    }

    /**
     * Right outer join (RightJoin in .NET 10/11 LINQ)
     *
     * Every inner item appears: once per matching outer item (in outer order), or once with
     * `null` as the outer side when nothing matches (a null key never matches). The result
     * selector receives `($outer|null, $inner)`; without it each result is the pair
     * `[$outer|null, $inner]`. Always a list, in inner order.
     *
     * @param iterable $inner
     * @param callable $outerKeySelector `fn($outer)` or `fn($outer, $key)`
     * @param callable $innerKeySelector `fn($inner)` or `fn($inner, $key)`
     * @param callable|null $resultSelector `fn($outer, $inner)`
     * @param IALinqEqualityComparer|null $comparer The identity of the keys (since 2.4.0); strict identity when null
     */
    #[\NoDiscard]
    public function rightJoin(iterable $inner, callable $outerKeySelector, callable $innerKeySelector, ?callable $resultSelector = null, ?IALinqEqualityComparer $comparer = null): IALinqCollection
    {
        return new self(iterator_to_array(
            ALinqContract::outerJoin('right', $this->items, $inner, $outerKeySelector, $innerKeySelector, $resultSelector, $comparer),
            false
        ));
    }

    /**
     * Full outer join (FullJoin in .NET 10/11 LINQ)
     *
     * First the outer items in outer order (paired with each match, or with `null`), then the
     * inner items that matched nothing, in inner order (with `null` as the outer side). A
     * null key never matches. The result selector receives `($outer|null, $inner|null)`;
     * without it each result is the pair. Always a list.
     *
     * @param iterable $inner
     * @param callable $outerKeySelector `fn($outer)` or `fn($outer, $key)`
     * @param callable $innerKeySelector `fn($inner)` or `fn($inner, $key)`
     * @param callable|null $resultSelector `fn($outer, $inner)`
     * @param IALinqEqualityComparer|null $comparer The identity of the keys (since 2.4.0); strict identity when null
     */
    #[\NoDiscard]
    public function fullJoin(iterable $inner, callable $outerKeySelector, callable $innerKeySelector, ?callable $resultSelector = null, ?IALinqEqualityComparer $comparer = null): IALinqCollection
    {
        return new self(iterator_to_array(
            ALinqContract::outerJoin('full', $this->items, $inner, $outerKeySelector, $innerKeySelector, $resultSelector, $comparer),
            false
        ));
    }

    /**
     * Groups the items of $inner by the identity (hashKey) of their selected key; items
     * whose key is null are left out (they can never match).
     *
     * @return array<string, array<int, mixed>>
     */
    private static function indexByKey(iterable $inner, callable $keySelector): array
    {
        $keySelector = ALinqCallable::withKey($keySelector);
        $grouped = [];
        foreach ($inner as $innerKeyIndex => $innerItem) {
            $innerKey = $keySelector($innerItem, $innerKeyIndex);
            if ($innerKey !== null) {
                $grouped[ALinqCallable::hashKey($innerKey)][] = $innerItem;
            }
        }
        return $grouped;
    }

    /**
     * Concatenate with another collection (Concat in LINQ)
     *
     * A sequence operation: the result is always a reindexed list and nothing is
     * overwritten. Use replace() or unionBy() for a merge by key.
     */
    #[\NoDiscard]
    public function concat(array $second): IALinqCollection
    {
        return new self(array_merge(array_values($this->items), array_values($second)));
    }

    /**
     * Get elements that exist in both collections (Intersect in LINQ)
     *
     * A set operation: deduplicated, strict identity, keys of a dictionary preserved. Since
     * 2.4.0 a comparer may decide which items are equal; the first of each is kept.
     *
     * @param IALinqEqualityComparer|null $comparer The identity of the items (since 2.4.0)
     */
    #[\NoDiscard]
    public function intersect(array $second, ?IALinqEqualityComparer $comparer = null): IALinqCollection
    {
        return $this->setOperation($second, fn($item) => $item, true, $comparer);
    }

    /**
     * Get elements from this collection that don't exist in second (Except in LINQ)
     *
     * A set operation: deduplicated, strict identity, keys of a dictionary preserved. Since
     * 2.4.0 a comparer may decide which items are equal; the first of each is kept.
     *
     * @param IALinqEqualityComparer|null $comparer The identity of the items (since 2.4.0)
     */
    #[\NoDiscard]
    public function except(array $second, ?IALinqEqualityComparer $comparer = null): IALinqCollection
    {
        return $this->setOperation($second, fn($item) => $item, false, $comparer);
    }

    /**
     * Intersect with another collection using a custom comparer
     *
     * @param callable $comparer `fn($a, $b): bool|int` (bool: true = equal; int: `<=>`, 0 = equal)
     */
    #[\NoDiscard]
    public function intersectWith(array $second, callable $comparer): IALinqCollection
    {
        $equals = ALinqContract::equality($comparer);
        $result = [];
        foreach ($this->items as $key => $item) {
            foreach ($second as $other) {
                if ($equals($item, $other)) {
                    $result[$key] = $item;
                    break;
                }
            }
        }
        return new self(ALinqContract::shapeLike($this->items, $result));
    }

    /**
     * Difference with another collection using a custom comparer
     *
     * @param callable $comparer `fn($a, $b): bool|int` (bool: true = equal; int: `<=>`, 0 = equal)
     */
    #[\NoDiscard]
    public function exceptWith(array $second, callable $comparer): IALinqCollection
    {
        $equals = ALinqContract::equality($comparer);
        $result = [];
        foreach ($this->items as $key => $item) {
            $found = false;
            foreach ($second as $other) {
                if ($equals($item, $other)) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $result[$key] = $item;
            }
        }
        return new self(ALinqContract::shapeLike($this->items, $result));
    }

    /**
     * Combine collections using keys from one and values from another
     */
    #[\NoDiscard]
    public function combine(array $values): IALinqCollection
    {
        return new self(array_combine($this->items, $values));
    }

    /**
     * Replace elements in the collection with elements from another collection
     */
    #[\NoDiscard]
    public function replace(array $replacements): IALinqCollection
    {
        return new self(array_replace($this->items, $replacements));
    }

    /**
     * Replace elements in the collection recursively with elements from another collection
     */
    #[\NoDiscard]
    public function replaceRecursive(array $replacements): IALinqCollection
    {
        return new self(array_replace_recursive($this->items, $replacements));
    }

    /**
     * Produces the set difference of two sequences based on a key selector function
     *
     * Not the `ExceptBy` of .NET 6: here $second is a sequence of ELEMENTS of the same shape
     * and the key selector is applied to both sides (as in MoreLINQ). For the .NET 6 form,
     * whose second argument is a sequence of keys, use exceptByKeys().
     *
     * @param array $second The sequence to compare to the first sequence (elements, not keys)
     * @param callable $keySelector A function to extract the key for each element of both sequences
     * @param IALinqEqualityComparer|null $comparer The identity of the keys (since 2.4.0)
     * @return self A collection containing elements from the first sequence not in the second
     */
    #[\NoDiscard]
    public function exceptBy(array $second, callable $keySelector, ?IALinqEqualityComparer $comparer = null): IALinqCollection
    {
        return $this->setOperation($second, $keySelector, false, $comparer);
    }

    /**
     * Produces the set intersection of two sequences based on a key selector function
     *
     * Not the `IntersectBy` of .NET 6: here $second is a sequence of ELEMENTS and the key
     * selector is applied to both sides (as in MoreLINQ). For the .NET 6 form, whose second
     * argument is a sequence of keys, use intersectByKeys().
     *
     * @param array $second The sequence to compare to the first sequence (elements, not keys)
     * @param callable $keySelector A function to extract the key for each element of both sequences
     * @param IALinqEqualityComparer|null $comparer The identity of the keys (since 2.4.0)
     * @return self A collection containing shared elements based on the key selector
     */
    #[\NoDiscard]
    public function intersectBy(array $second, callable $keySelector, ?IALinqEqualityComparer $comparer = null): IALinqCollection
    {
        return $this->setOperation($second, $keySelector, true, $comparer);
    }

    /**
     * The items whose selected key is NOT in $keys (ExceptBy of .NET 6, since 2.2.0)
     *
     * $keys is a sequence of keys (an array, a generator, an ALinqCollection, an
     * ALinqLazyCollection), read once; the selector runs on the items of this collection only.
     * A set operation: each key comes out once (the first occurrence), strict identity
     * (`1` and `'1'` differ), a null key matches a null in $keys, a list is reindexed and a
     * dictionary keeps its keys.
     *
     * Since 2.4.0 a comparer may decide which keys are equal (the first item of each key is kept).
     *
     * @param iterable $keys The keys to remove
     * @param callable $keySelector `fn($item)` or `fn($item, $key)`
     * @param IALinqEqualityComparer|null $comparer The identity of the keys (since 2.4.0)
     */
    #[\NoDiscard]
    public function exceptByKeys(iterable $keys, callable $keySelector, ?IALinqEqualityComparer $comparer = null): IALinqCollection
    {
        return $this->keyedSetOperation($keys, $keySelector, false, $comparer);
    }

    /**
     * The items whose selected key IS in $keys (IntersectBy of .NET 6, since 2.2.0)
     *
     * Same rules as exceptByKeys().
     *
     * @param iterable $keys The keys to keep
     * @param callable $keySelector `fn($item)` or `fn($item, $key)`
     * @param IALinqEqualityComparer|null $comparer The identity of the keys (since 2.4.0)
     */
    #[\NoDiscard]
    public function intersectByKeys(iterable $keys, callable $keySelector, ?IALinqEqualityComparer $comparer = null): IALinqCollection
    {
        return $this->keyedSetOperation($keys, $keySelector, true, $comparer);
    }

    private function keyedSetOperation(iterable $keys, callable $keySelector, bool $keepWhenPresent, ?IALinqEqualityComparer $comparer): IALinqCollection
    {
        $kept = ALinqContract::setByKeys($this->items, $keys, ALinqCallable::withKey($keySelector), $keepWhenPresent, $comparer);

        return new self(ALinqContract::shapeLike($this->items, iterator_to_array($kept, true)));
    }

    /**
     * Keeps the items of this collection whose key is (intersect) or is not (except) the key
     * of an item of $second, each key at most once, keys of a dictionary preserved; strict
     * identity, or the comparer (2.4.0).
     */
    private function setOperation(array $second, callable $keySelector, bool $keepWhenPresent, ?IALinqEqualityComparer $comparer): IALinqCollection
    {
        $keySelector = ALinqCallable::withKey($keySelector);
        if ($comparer !== null) {
            $kept = ALinqContract::setByElements($this->items, $second, $keySelector, $keepWhenPresent, $comparer);

            return new self(ALinqContract::shapeLike($this->items, iterator_to_array($kept, true)));
        }

        $secondKeys = [];
        foreach ($second as $key => $item) {
            $secondKeys[ALinqCallable::hashKey($keySelector($item, $key))] = true;
        }

        $result = [];
        $seen = [];
        foreach ($this->items as $key => $item) {
            $identity = ALinqCallable::hashKey($keySelector($item, $key));
            if (isset($seen[$identity]) || isset($secondKeys[$identity]) !== $keepWhenPresent) {
                continue;
            }
            $seen[$identity] = true;
            $result[$key] = $item;
        }
        return new self(ALinqContract::shapeLike($this->items, $result));
    }

    /**
     * Produces the set union of two sequences based on a key selector function
     *
     * The result is a list: first the distinct items of this collection, then the items
     * of $second whose key was not seen yet. Since 2.4.0 a comparer may decide which keys are
     * equal; the first item of each key is kept.
     *
     * @param array $second The sequence to combine with the first sequence
     * @param callable $keySelector A function to extract the key for each element
     * @param IALinqEqualityComparer|null $comparer The identity of the keys (since 2.4.0)
     * @return self A collection containing unique elements from both sequences
     */
    #[\NoDiscard]
    public function unionBy(array $second, callable $keySelector, ?IALinqEqualityComparer $comparer = null): IALinqCollection
    {
        $keySelector = ALinqCallable::withKey($keySelector);
        if ($comparer !== null) {
            return new self(iterator_to_array(ALinqContract::union([$this->items, $second], $keySelector, $comparer), false));
        }

        $result = [];
        $keys = [];

        foreach ([$this->items, $second] as $sequence) {
            foreach ($sequence as $key => $item) {
                $identity = ALinqCallable::hashKey($keySelector($item, $key));
                if (!isset($keys[$identity])) {
                    $keys[$identity] = true;
                    $result[] = $item;
                }
            }
        }
        return new self($result);
    }
}
