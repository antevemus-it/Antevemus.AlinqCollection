<?php

declare(strict_types=1);

namespace Antevemus\ALinq;

use Antevemus\ALinq\Helpers\ALinqCallable;
use Antevemus\ALinq\Helpers\ALinqContract;
use Antevemus\ALinq\Http\HttpPageOptions;
use Antevemus\ALinq\Http\HttpPageStream;
use Antevemus\ALinq\Interfaces\IALinqEqualityComparer;
use Antevemus\ALinq\Interfaces\IALinqLazyCollection;
use ArrayIterator;
use Closure;
use Generator;
use InvalidArgumentException;
use Iterator;
use IteratorAggregate;
use IteratorIterator;
use JsonSerializable;
use LogicException;
use OverflowException;
use PDOStatement;
use RuntimeException;
use stdClass;
use Traversable;
use UnderflowException;
use UnexpectedValueException;
use WeakMap;

/**
 * ALinqLazyCollection
 *
 * A generator-based streaming LINQ-style collection with deferred execution and constant
 * O(1) memory overhead, designed for multi-gigabyte files, CSV streams and unbuffered
 * database cursors, interoperable with the in-memory ALinqCollection.
 *
 * Contract shared with ALinqCollection since 1.3.0 (review 2026-10-08, forward 015):
 *
 * - Keys: "a list reindexes, a dictionary keeps its keys". The collection knows whether its
 *   source is a list (`from(array)` by array_is_list(); files, CSV, cursors, range(),
 *   repeat() and empty() are lists; a Generator, a Traversable or a factory closure is
 *   unknown). Filtering and projecting operators inherit that knowledge and, while
 *   streaming, a list emits renumbered keys and a dictionary (or an unknown source) emits
 *   the original key; chunk(), pad() padding, concat(), zip() and selectMany() produce
 *   lists. Materialization never loses an item: a known list is reindexed, a dictionary
 *   keeps its keys and appends on collision, an unknown source is a list when every key
 *   is an integer.
 * - Only a Closure is a re-iterable factory; an array (even a callable one) is data.
 * - Empty throws: first(), last(), min(), max(), minBy(), maxBy() and average() throw
 *   UnderflowException; the *OrDefault() variants return the default (for the
 *   aggregates since 2.1.0, forward 036, in the same single pass as their siblings).
 * - Numeric aggregations skip null and throw InvalidArgumentException on a non-numeric
 *   value; min()/max() compare scalars and DateTimeInterface.
 * - A negative take()/skip()/pad() size, chunk(0) or range step 0 throw
 *   InvalidArgumentException instead of being ignored.
 * - A comparer given to contains() may answer bool or `<=>` style int.
 *
 * Since 1.4.0 (forward 021): single(), whereIn()/whereNotIn()/whereBetween(), the outer joins
 * and the composite ordering share their implementation with the eager side
 * (ALinqContract::single(), fieldPredicate(), outerJoin(), orderPositions()). orderBy*()
 * returns a stage that keeps the ordering pending (its upstream and its criteria); thenBy*()
 * builds a new stage over the same upstream with one more criterion, and the whole sort runs
 * once, when the stage is traversed.
 *
 * Since 1.5.0 (forward 027): fromHttpPages() streams the items of a paginated HTTP API,
 * downloading page n+1 with curl_multi while the items of page n are consumed.
 *
 * Since 2.1.0 (forward 036): minOrDefault(), maxOrDefault(), averageOrDefault(),
 * minByOrDefault() and maxByOrDefault(), on the same private helpers as min(), max(),
 * average(), minBy() and maxBy(): one traversal, no buffering.
 *
 * Since 2.2.0 (forward 047), on the implementations shared with the eager side
 * (ALinqContract):
 *
 * - groupBy(), countBy() and aggregateBy() are deferred stages, like orderBy(): nothing runs
 *   until the first traversal, and each traversal reads the upstream once. groupBy() keeps
 *   every item (O(n)) and yields `key => ALinqCollection`; countBy() keeps one integer per key
 *   and aggregateBy() one accumulator per key (O(keys)). Their result is a dictionary keyed by
 *   the group key.
 * - toDictionary() (with a DuplicateKeyPolicy) and toLookup() are terminal: one pass.
 * - exceptByKeys()/intersectByKeys() are stages that read the keys first, then stream.
 * - orderBy*(), distinct*(), min*(), max*() accept a comparer; implode() joins the text of
 *   the items in one pass.
 * - fromCsv(separator: null) detects the separator from the first record.
 *
 * Since 2.3.0 (forward 052): from($factory, isList: true|false) declares the shape of a Closure
 * factory's stream (list or dictionary), so a stage built over a generator materializes and
 * streams as one built over an array of that shape; isList() answers the shape the collection knows
 * (true, false, or null when unknown); antevemus/alinq-revolt builds its stages with both.
 *
 * Since 2.4.0: join() and groupJoin() as deferred stages (the inner side read once and indexed
 * on traversal, this stream streamed, ALinqContract::innerJoin()/groupJoin() shared with the
 * eager side); an IALinqEqualityComparer on every join, on groupBy(), countBy(), aggregateBy(),
 * toDictionary(), toLookup(), exceptByKeys() and intersectByKeys(); a seed selector `fn($key)`
 * in aggregateBy(); and fromHttpPagesByIndex(), several pages in flight on one curl multi handle.
 *
 * @version    2.5.0
 * @package    antevemus
 * @subpackage alinq
 * @author     Heliton Junior
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda. (https://antevemus.com.br)
 * @license    MIT License
 */
final class ALinqLazyCollection implements IALinqLazyCollection, JsonSerializable
{
    /**
     * @var Closure(): iterable
     */
    private Closure $sourceFactory;

    /**
     * Whether the source is a list (true), a dictionary (false) or unknown (null): the key
     * rule of the 1.3.0 contract (RN-03). Set once at construction and propagated by every
     * operator through pipe().
     */
    private ?bool $sourceIsList = null;

    /**
     * The ordering pending on a stage returned by orderBy*()/thenBy*() (1.4.0): the upstream
     * collection and the criteria [key selector, direction, comparer]. Null on every other
     * stage, where thenBy*() throws LogicException.
     *
     * @var array{0: self, 1: list<array{0: Closure, 1: int, 2: callable|null}>}|null
     */
    private ?array $pendingOrdering = null;

    /**
     * PDOStatements already bound to a lazy collection (one statement, one collection).
     *
     * @var WeakMap<PDOStatement, true>|null
     */
    private static ?WeakMap $boundStatements = null;

    /**
     * Initialize lazy collection with an iterable or a generator factory closure.
     *
     * Only a Closure is treated as a re-iterable factory (RN-18): an array is data even when
     * it happens to be callable (`[$object, 'method']`), and a string or an invokable object
     * is refused, because neither can be iterated.
     *
     * @param iterable|callable $source
     * @throws InvalidArgumentException When the source is a callable that is not a Closure and not iterable
     */
    public function __construct(iterable|callable $source)
    {
        if ($source instanceof Closure) {
            $this->sourceFactory = $source;
            $this->sourceIsList = null;
        } elseif (is_array($source)) {
            $this->sourceFactory = static fn(): array => $source;
            $this->sourceIsList = array_is_list($source);
        } elseif ($source instanceof PDOStatement) {
            // A PDO cursor is single-pass: a second traversal would silently yield nothing.
            $this->sourceFactory = self::singlePassCursorFactory($source, null);
            $this->sourceIsList = true;
        } elseif ($source instanceof Traversable && !($source instanceof Generator)) {
            $this->sourceFactory = static fn(): Traversable => $source;
            $this->sourceIsList = null;
        } elseif (is_iterable($source)) {
            // For single-use Generators or raw iterables:
            $this->sourceFactory = static fn(): iterable => $source;
            $this->sourceIsList = null;
        } else {
            throw new InvalidArgumentException(sprintf(
                'ALinqLazyCollection accepts an iterable or a Closure factory, %s given; wrap a callable with Closure::fromCallable() or $callable(...) to use it as a factory',
                get_debug_type($source)
            ));
        }
    }

    /**
     * Builds a downstream stage: a generator factory plus the list/dictionary knowledge it
     * inherits (or produces).
     *
     * @param Closure(): iterable $factory
     * @param bool|null $isList
     * @return self
     */
    private static function pipe(Closure $factory, ?bool $isList): self
    {
        $stage = new self($factory);
        $stage->sourceIsList = $isList;
        return $stage;
    }

    /**
     * {@inheritdoc}
     *
     * Since 2.3.0 (forward 052): `$isList` declares the shape of the stream a Closure factory
     * produces, which the collection cannot know otherwise. `true`: a list, so the streaming
     * operators that renumber a list (where(), select(), take(), ...) renumber and toArray() is a list
     * whatever keys the generator yields (the stage itself and remember() still stream the keys as
     * yielded: the declaration does not rewrite them); `false`: a
     * dictionary, so the keys are kept and toArray() keeps them (an integer-keyed dictionary
     * included), appending on a collision; `null` (default): the unknown shape of 2.2 (keys
     * streamed as yielded, toArray() a list when every key is an integer). The shape of an array
     * or a Traversable is known or inferred from the source itself, so a non-null `$isList` with
     * any source but a Closure is refused: the declaration can never contradict an array.
     *
     * @throws InvalidArgumentException When `$isList` is given for a source that is not a Closure
     */
    #[\NoDiscard]
    public static function from(iterable|callable $source, ?bool $isList = null): self
    {
        if ($isList !== null && !($source instanceof Closure)) {
            throw new InvalidArgumentException(sprintf(
                'ALinqLazyCollection::from() accepts $isList only with a Closure factory, %s given: the shape of an iterable is known or inferred from the iterable itself',
                get_debug_type($source)
            ));
        }

        $collection = new self($source);
        if ($isList !== null) {
            $collection->sourceIsList = $isList;
        }

        return $collection;
    }

    /**
     * {@inheritdoc}
     *
     * Irregular input (1.3.2): a UTF-8 BOM at the start of the file is removed from the
     * first line; a directory is refused instead of producing an empty stream.
     *
     * @throws InvalidArgumentException When the buffer size is not positive
     * @throws RuntimeException When the path is a directory or the file cannot be opened
     *                          (both deferred to the first traversal)
     */
    #[\NoDiscard]
    public static function fromFile(string $filePath, int $bufferSize = 4096, ?callable $lineParser = null): self
    {
        if ($bufferSize <= 0) {
            throw new InvalidArgumentException('Buffer size must be greater than zero.');
        }

        return self::pipe(function () use ($filePath, $bufferSize, $lineParser) {
            $handle = self::openForStreaming($filePath, 'Unable to open file for streaming: "%s"');

            try {
                // $bufferSize is the I/O chunk hint only. It must never bound the line length:
                // fgets() with a length argument splits lines longer than length-1 bytes into
                // several items, which corrupts the stream silently.
                @stream_set_chunk_size($handle, $bufferSize);

                $lineNumber = 0;
                while (($line = fgets($handle)) !== false) {
                    $trimmed = rtrim($line, "\r\n");
                    if ($lineNumber === 0) {
                        $trimmed = self::stripUtf8Bom($trimmed);
                    }
                    yield $lineNumber => ($lineParser !== null ? $lineParser($trimmed, $lineNumber) : $trimmed);
                    $lineNumber++;
                }
            } finally {
                if (is_resource($handle)) {
                    fclose($handle);
                }
            }
        }, true);
    }

    /**
     * {@inheritdoc}
     *
     * Irregular input (1.3.2):
     * - With a header and `$strict = true` (the default), a record whose field count differs
     *   from the header throws when it is read (the records before it were already yielded).
     *   `$strict = false` hands such a record over as a positional list (the 1.3.1 behaviour).
     *   Without a header there is no reference width and every record is a list.
     * - A blank line is not a record: it is skipped in every mode.
     * - A UTF-8 BOM is removed from the start of the file before parsing, so a quoted first
     *   field is parsed as such; on a stream that cannot seek it is removed from the first
     *   field of the first record (header or data) instead.
     * - A directory is refused instead of producing an empty stream.
     *
     * Separator detection (2.2.0): `$separator = null` detects it on every traversal, after
     * the BOM, from the first non-blank record read with the enclosure rules (a separator
     * between quotes does not count; a quoted field may span lines), sampled up to 64 KiB.
     * The candidates are `,` `;` tab `|`; the one counted most often outside quotes wins; a tie
     * between the most frequent throws; a record with none of them is read with `,` (one
     * field reads the same with any separator). An empty file is an empty stream.
     *
     * @throws RuntimeException When the path is a directory or the file cannot be opened
     *                          (both deferred to the first traversal), or, in strict mode,
     *                          when a record's width differs from the header's; with
     *                          `$separator = null`, when the separator is ambiguous, the
     *                          first record exceeds 64 KiB or the stream cannot seek
     */
    #[\NoDiscard]
    public static function fromCsv(
        string $filePath,
        ?string $separator = ',',
        string $enclosure = '"',
        string $escape = '\\',
        bool $hasHeader = true,
        bool $strict = true
    ): self {
        return self::pipe(function () use ($filePath, $separator, $enclosure, $escape, $hasHeader, $strict) {
            $handle = self::openForStreaming($filePath, 'Unable to open CSV file for streaming: "%s"');

            try {
                $headers = null;
                $headerWidth = 0;
                $recordNumber = 0;
                $rowNumber = 0;
                $canSeek = self::skipLeadingUtf8Bom($handle);
                // True while the first record still has to lose a BOM at field level.
                $stripFirstField = !$canSeek;
                if ($separator === null) {
                    if (!$canSeek) {
                        throw new RuntimeException(sprintf(
                            'Cannot detect the CSV separator on a stream that cannot seek: "%s"; pass $separator',
                            $filePath
                        ));
                    }
                    $fieldSeparator = self::detectCsvSeparator($handle, $filePath, $enclosure, $escape);
                } else {
                    $fieldSeparator = $separator;
                }

                if ($hasHeader) {
                    $headerRow = fgetcsv($handle, 0, $fieldSeparator, $enclosure, $escape);
                    if ($headerRow !== false) {
                        $headers = $stripFirstField ? self::stripCsvBom($headerRow) : $headerRow;
                        $headerWidth = count($headers);
                    }
                    $stripFirstField = false;
                }

                while (($row = fgetcsv($handle, 0, $fieldSeparator, $enclosure, $escape)) !== false) {
                    // fgetcsv() answers [null] for a blank line: it is not a record.
                    if ($row === [null]) {
                        continue;
                    }
                    // Records after the header, 1-based, blank lines excluded.
                    $recordNumber++;

                    if ($stripFirstField) {
                        $row = self::stripCsvBom($row);
                        $stripFirstField = false;
                    }

                    if ($headers === null) {
                        $data = $row;
                    } elseif (count($row) === $headerWidth) {
                        $data = array_combine($headers, $row);
                    } elseif ($strict) {
                        throw new RuntimeException(sprintf(
                            'CSV row %d has %d fields, header has %d',
                            $recordNumber,
                            count($row),
                            $headerWidth
                        ));
                    } else {
                        $data = $row;
                    }

                    yield $rowNumber => $data;
                    $rowNumber++;
                }
            } finally {
                if (is_resource($handle)) {
                    fclose($handle);
                }
            }
        }, true);
    }

    /**
     * The largest first record the separator detection reads (64 KiB).
     */
    private const CSV_SAMPLE_LIMIT = 65536;

    /**
     * Detects the CSV separator from the first non-blank record (fromCsv(separator: null),
     * 2.2.0): the candidates `,` `;` tab `|` are counted outside the enclosure (a quoted field
     * may span lines), the most frequent wins, a tie between the most frequent throws, none
     * at all is `,`. The stream is put back where it was.
     *
     * @param resource $handle A seekable stream, positioned after the BOM
     * @throws RuntimeException On a tie, or when the first record exceeds 64 KiB
     */
    private static function detectCsvSeparator($handle, string $filePath, string $enclosure, string $escape): string
    {
        $start = ftell($handle);
        $counts = [',' => 0, ';' => 0, "\t" => 0, '|' => 0];
        $sampled = 0;
        $inQuotes = false;

        while (($line = fgets($handle, self::CSV_SAMPLE_LIMIT + 2)) !== false) {
            if ($sampled === 0 && rtrim($line, "\r\n") === '') {
                continue; // a blank line before the first record is not a record
            }
            $sampled += strlen($line);
            if ($sampled > self::CSV_SAMPLE_LIMIT) {
                throw new RuntimeException(sprintf(
                    'Cannot detect the CSV separator of "%s": the first record is longer than %d bytes; pass $separator',
                    $filePath,
                    self::CSV_SAMPLE_LIMIT
                ));
            }

            $length = strlen($line);
            for ($i = 0; $i < $length; $i++) {
                $char = $line[$i];
                if ($inQuotes) {
                    if ($char === $escape && $escape !== $enclosure) {
                        $i++; // the escaped character cannot close the field
                    } elseif ($char === $enclosure) {
                        $inQuotes = false;
                    }
                } elseif ($char === $enclosure) {
                    $inQuotes = true;
                } elseif (isset($counts[$char])) {
                    $counts[$char]++;
                }
            }

            if (!$inQuotes) {
                break; // the record is complete
            }
        }

        fseek($handle, $start);

        $most = max($counts);
        if ($most === 0) {
            return ',';
        }
        $tied = array_keys(array_filter($counts, static fn(int $count): bool => $count === $most));
        if (count($tied) > 1) {
            $names = array_map(static fn(int|string $candidate): string => json_encode((string) $candidate), $tied);
            $last = array_pop($names);
            throw new RuntimeException(sprintf(
                'Cannot detect the CSV separator of "%s": %s and %s %s %d times in the first record; pass $separator',
                $filePath,
                implode(', ', $names),
                $last,
                count($tied) === 2 ? 'both appear' : 'all appear',
                $most
            ));
        }

        return (string) $tied[0];
    }

    /**
     * Open a file for one streaming pass, refusing a directory explicitly: fopen() on a
     * directory succeeds on some systems and the stream is then silently empty.
     *
     * @param string $filePath
     * @param string $openFailureFormat sprintf() format receiving the path
     * @return resource
     * @throws RuntimeException When the path is a directory or cannot be opened
     */
    private static function openForStreaming(string $filePath, string $openFailureFormat)
    {
        // @: a stream wrapper without url_stat() warns here; it is simply not a directory.
        if (@is_dir($filePath)) {
            throw new RuntimeException(sprintf('Path is a directory, not a file: "%s"', $filePath));
        }

        // The @ only silences the native warning: the failure is reported by the exception.
        $handle = @fopen($filePath, 'r');
        if ($handle === false) {
            throw new RuntimeException(sprintf($openFailureFormat, $filePath));
        }

        return $handle;
    }

    /**
     * Consume a UTF-8 byte order mark at the current (initial) position of the stream, before
     * any parser sees it: a BOM in front of a quoted field would otherwise make fgetcsv()
     * read the quotes as data. Bytes that are not a BOM are given back by seeking.
     *
     * @param resource $handle
     * @return bool True when the stream was checked (BOM consumed or absent); false when the
     *              stream cannot seek and the caller must strip the BOM at field level
     */
    private static function skipLeadingUtf8Bom($handle): bool
    {
        $start = @ftell($handle);
        if ($start === false || @fseek($handle, $start) !== 0) {
            return false;
        }

        if (fread($handle, 3) !== "\xEF\xBB\xBF") {
            fseek($handle, $start);
        }

        return true;
    }

    /**
     * Remove a UTF-8 byte order mark from the start of a string (a BOM is never data).
     */
    private static function stripUtf8Bom(string $value): string
    {
        return str_starts_with($value, "\xEF\xBB\xBF") ? substr($value, 3) : $value;
    }

    /**
     * Remove a UTF-8 byte order mark from the first field of a CSV record.
     *
     * @param array<int, string|null> $row
     * @return array<int, string|null>
     */
    private static function stripCsvBom(array $row): array
    {
        if (isset($row[0]) && is_string($row[0])) {
            $row[0] = self::stripUtf8Bom($row[0]);
        }

        return $row;
    }

    /**
     * Create a lazy collection from a PDOStatement cursor.
     *
     * One statement, one collection (1.3.2): a PDOStatement is a single cursor, so a second
     * fromCursor() (or from()) over the same statement object returns a collection whose
     * first traversal throws, instead of silently reading what the first one left behind.
     * remember() on the first collection is the way to traverse the rows more than once.
     *
     * @param PDOStatement $statement
     * @param callable|null $rowMapper fn($row, $index): mixed
     * @return self
     * @throws RuntimeException On a second traversal of the consumed cursor (use remember()),
     *                          or on the first traversal when the statement is already bound
     *                          to another lazy collection
     */
    #[\NoDiscard]
    public static function fromCursor(PDOStatement $statement, ?callable $rowMapper = null): self
    {
        return self::pipe(self::singlePassCursorFactory($statement, $rowMapper), true);
    }

    /**
     * Build the generator factory for a single-pass PDO cursor.
     *
     * A PDOStatement cannot be rewound: once fetched, a second traversal yields no rows.
     * Returning an empty stream in that case is a silent wrong result, so the second
     * traversal throws instead, pointing to remember() as the documented way to make
     * the stream re-traversable.
     *
     * The statement is bound to the first collection built over it (a WeakMap, so the
     * binding disappears with the statement); a later factory over the same object throws
     * on its first traversal, because two collections would share one cursor.
     *
     * @param PDOStatement $statement
     * @param callable|null $rowMapper fn($row, $index): mixed
     * @return Closure(): Generator
     */
    private static function singlePassCursorFactory(PDOStatement $statement, ?callable $rowMapper): Closure
    {
        $bound = self::$boundStatements ??= new WeakMap();
        if (isset($bound[$statement])) {
            return static function (): Generator {
                throw new RuntimeException('PDOStatement already bound to another lazy collection');
                yield; // unreachable: makes the closure a generator, so the throw is deferred
            };
        }
        $bound[$statement] = true;

        $consumed = false;

        return function () use ($statement, $rowMapper, &$consumed): Generator {
            if ($consumed) {
                throw new RuntimeException(
                    'A PDO cursor is single-pass and has already been traversed. ' .
                    'Call ->remember() before the first complete traversal to re-traverse the stream, ' .
                    'or run the query again on a new statement.'
                );
            }
            $consumed = true;

            $index = 0;
            while (($row = $statement->fetch(\PDO::FETCH_ASSOC)) !== false) {
                yield $index => ($rowMapper !== null ? $rowMapper($row, $index) : $row);
                $index++;
            }
        };
    }

    /**
     * {@inheritdoc}
     *
     * Since 2.3.0 (forward 052): the shape this collection propagates through pipe(), as set by its
     * source (from(), the factories) or by the operator that built it.
     */
    #[\NoDiscard]
    public function isList(): ?bool
    {
        return $this->sourceIsList;
    }

    /**
     * {@inheritdoc}
     *
     * Since 1.5.0 (forward 027). The loop lives in Http\HttpPageStream: one curl multi handle
     * per traversal, prefetch depth 1, the request in flight cancelled by the generator's
     * `finally` on early termination, every traversal starting again from the first page.
     *
     * @throws LogicException When ext-curl is not loaded
     */
    #[\NoDiscard]
    public static function fromHttpPages(callable $requestFor, callable $parsePage, ?HttpPageOptions $options = null): self
    {
        if (!function_exists('curl_multi_init')) {
            throw new LogicException('fromHttpPages() requires the curl extension (ext-curl).');
        }

        $requestFor = ALinqCallable::withKey($requestFor);
        $parsePage = $parsePage instanceof Closure ? $parsePage : Closure::fromCallable($parsePage);
        $options ??= new HttpPageOptions();

        return self::pipe(
            static fn(): Generator => HttpPageStream::items($requestFor, $parsePage, $options),
            true
        );
    }

    /**
     * {@inheritdoc}
     *
     * Since 2.4.0. The loop lives in Http\HttpPageStream::itemsByIndex(): one curl multi handle
     * per traversal, the page being awaited and up to $prefetch pages after it in flight, every
     * request still in flight cancelled by the generator's `finally` when the stream ends (an
     * empty page, `$until`, early termination or an error).
     *
     * @throws InvalidArgumentException When $prefetch is below 1
     * @throws LogicException When ext-curl is not loaded
     */
    #[\NoDiscard]
    public static function fromHttpPagesByIndex(
        callable $requestFor,
        callable $parsePage,
        int $prefetch = 2,
        ?callable $until = null,
        ?HttpPageOptions $options = null
    ): self {
        ALinqContract::requireAtLeast($prefetch, 1, 'prefetch', 'fromHttpPagesByIndex');
        if (!function_exists('curl_multi_init')) {
            throw new LogicException('fromHttpPagesByIndex() requires the curl extension (ext-curl).');
        }

        $requestFor = $requestFor instanceof Closure ? $requestFor : Closure::fromCallable($requestFor);
        $parsePage = $parsePage instanceof Closure ? $parsePage : Closure::fromCallable($parsePage);
        $until = $until === null || $until instanceof Closure ? $until : Closure::fromCallable($until);
        $options ??= new HttpPageOptions();

        return self::pipe(
            static fn(): Generator => HttpPageStream::itemsByIndex($requestFor, $parsePage, $prefetch, $until, $options),
            true
        );
    }

    /**
     * {@inheritdoc}
     */
    #[\NoDiscard]
    public static function empty(): self
    {
        return self::pipe(static fn() => [], true);
    }

    /**
     * {@inheritdoc}
     *
     * @throws InvalidArgumentException When the step is below 1
     */
    #[\NoDiscard]
    public static function range(int $start, int $end, int $step = 1): self
    {
        ALinqContract::requireAtLeast($step, 1, 'step', 'range');

        return self::pipe(function () use ($start, $end, $step) {
            if ($start <= $end) {
                for ($i = $start; $i <= $end; $i += $step) {
                    yield $i;
                }
            } else {
                for ($i = $start; $i >= $end; $i -= $step) {
                    yield $i;
                }
            }
        }, true);
    }

    /**
     * {@inheritdoc}
     *
     * @throws InvalidArgumentException When the count is negative
     */
    #[\NoDiscard]
    public static function repeat(mixed $element, int $count): self
    {
        ALinqContract::requireAtLeast($count, 0, 'count', 'repeat');

        return self::pipe(function () use ($element, $count) {
            for ($i = 0; $i < $count; $i++) {
                yield $i => $element;
            }
        }, true);
    }

    /**
     * {@inheritdoc}
     */
    public function getIterator(): Traversable
    {
        $source = ($this->sourceFactory)();
        if ($source instanceof Traversable) {
            return $source;
        }

        return new ArrayIterator($source);
    }

    /**
     * {@inheritdoc}
     */
    #[\NoDiscard]
    public function where(callable $predicate): self
    {
        $predicate = ALinqCallable::withKey($predicate);
        $isList = $this->sourceIsList;
        return self::pipe(function () use ($predicate, $isList) {
            foreach ($this as $key => $item) {
                if ($predicate($item, $key)) {
                    if ($isList) {
                        yield $item;
                    } else {
                        yield $key => $item;
                    }
                }
            }
        }, $isList);
    }

    /**
     * {@inheritdoc}
     */
    #[\NoDiscard]
    public function whereNot(callable $predicate): self
    {
        $predicate = ALinqCallable::withKey($predicate);
        return $this->where(fn($item, $key) => !$predicate($item, $key));
    }

    /**
     * {@inheritdoc}
     */
    #[\NoDiscard]
    public function whereIn(string $field, array $values): self
    {
        return $this->where(ALinqContract::fieldPredicate('in', $field, [$values]));
    }

    /**
     * {@inheritdoc}
     */
    #[\NoDiscard]
    public function whereNotIn(string $field, array $values): self
    {
        return $this->where(ALinqContract::fieldPredicate('notIn', $field, [$values]));
    }

    /**
     * {@inheritdoc}
     */
    #[\NoDiscard]
    public function whereBetween(string $field, mixed $min, mixed $max): self
    {
        return $this->where(ALinqContract::fieldPredicate('between', $field, [$min, $max]));
    }

    /**
     * {@inheritdoc}
     */
    #[\NoDiscard]
    public function select(callable $selector): self
    {
        $selector = ALinqCallable::withKey($selector);
        $isList = $this->sourceIsList;
        return self::pipe(function () use ($selector, $isList) {
            foreach ($this as $key => $item) {
                if ($isList) {
                    yield $selector($item, $key);
                } else {
                    yield $key => $selector($item, $key);
                }
            }
        }, $isList);
    }

    /**
     * {@inheritdoc}
     *
     * Any iterable returned by the selector is flattened; a non-iterable return is an
     * error, not an item (RN-16). The result is a list.
     *
     * @throws UnexpectedValueException When the selector returns a non-iterable value (at traversal)
     */
    #[\NoDiscard]
    public function selectMany(callable $selector): self
    {
        $selector = ALinqCallable::withKey($selector);
        return self::pipe(function () use ($selector) {
            foreach ($this as $key => $item) {
                $inner = $selector($item, $key);
                if (!is_iterable($inner)) {
                    throw new UnexpectedValueException(sprintf(
                        'selectMany() expects the selector to return an iterable, %s returned for key %s',
                        get_debug_type($inner),
                        var_export($key, true)
                    ));
                }
                foreach ($inner as $innerItem) {
                    yield $innerItem;
                }
            }
        }, true);
    }

    /**
     * {@inheritdoc}
     *
     * @throws InvalidArgumentException When the count is negative
     */
    #[\NoDiscard]
    public function take(int $count): self
    {
        ALinqContract::requireAtLeast($count, 0, 'count', 'take');
        $isList = $this->sourceIsList;

        return self::pipe(function () use ($count, $isList) {
            if ($count === 0) {
                return;
            }

            $taken = 0;
            foreach ($this as $key => $item) {
                if ($isList) {
                    yield $item;
                } else {
                    yield $key => $item;
                }
                $taken++;
                if ($taken >= $count) {
                    break;
                }
            }
        }, $isList);
    }

    /**
     * {@inheritdoc}
     *
     * @throws InvalidArgumentException When the count is negative
     */
    #[\NoDiscard]
    public function skip(int $count): self
    {
        ALinqContract::requireAtLeast($count, 0, 'count', 'skip');
        $isList = $this->sourceIsList;

        return self::pipe(function () use ($count, $isList) {
            $skipped = 0;
            foreach ($this as $key => $item) {
                if ($skipped < $count) {
                    $skipped++;
                    continue;
                }
                if ($isList) {
                    yield $item;
                } else {
                    yield $key => $item;
                }
            }
        }, $isList);
    }

    /**
     * {@inheritdoc}
     */
    #[\NoDiscard]
    public function takeWhile(callable $predicate): self
    {
        $predicate = ALinqCallable::withKey($predicate);
        $isList = $this->sourceIsList;
        return self::pipe(function () use ($predicate, $isList) {
            foreach ($this as $key => $item) {
                if (!$predicate($item, $key)) {
                    break;
                }
                if ($isList) {
                    yield $item;
                } else {
                    yield $key => $item;
                }
            }
        }, $isList);
    }

    /**
     * {@inheritdoc}
     */
    #[\NoDiscard]
    public function skipWhile(callable $predicate): self
    {
        $predicate = ALinqCallable::withKey($predicate);
        $isList = $this->sourceIsList;
        return self::pipe(function () use ($predicate, $isList) {
            $skipping = true;
            foreach ($this as $key => $item) {
                if ($skipping) {
                    if ($predicate($item, $key)) {
                        continue;
                    }
                    $skipping = false;
                }
                if ($isList) {
                    yield $item;
                } else {
                    yield $key => $item;
                }
            }
        }, $isList);
    }

    /**
     * {@inheritdoc}
     *
     * Identity by ALinqCallable::hashKey(): typed and strict for scalars, by value for
     * arrays, by identity for objects (RN-06); or, since 2.2.0, by an IALinqEqualityComparer
     * (ALinqContract::distinct(), shared with the eager side).
     */
    #[\NoDiscard]
    public function distinct(?callable $keySelector = null, ?IALinqEqualityComparer $comparer = null): self
    {
        $keySelector = $keySelector === null ? null : ALinqCallable::withKey($keySelector);
        $isList = $this->sourceIsList;
        return self::pipe(function () use ($keySelector, $comparer, $isList) {
            foreach (ALinqContract::distinct($this, $keySelector, $comparer) as $key => $item) {
                if ($isList) {
                    yield $item;
                } else {
                    yield $key => $item;
                }
            }
        }, $isList);
    }

    /**
     * {@inheritdoc}
     */
    #[\NoDiscard]
    public function distinctBy(callable $keySelector, ?IALinqEqualityComparer $comparer = null): self
    {
        return $this->distinct($keySelector, $comparer);
    }

    /**
     * {@inheritdoc}
     *
     * The result is a list of eager ALinqCollection chunks (each chunk is materialized by
     * nature, and stays queryable). Inside each chunk the key rule of the source applies:
     * a list is reindexed, a dictionary (or an unknown source) keeps its keys and appends on
     * collision, so a repeated key never overwrites an item (review 2026-10-08, 4.3).
     *
     * @throws InvalidArgumentException When the size is below 1
     */
    #[\NoDiscard]
    public function chunk(int $size): self
    {
        ALinqContract::requireAtLeast($size, 1, 'size', 'chunk');
        $isList = $this->sourceIsList;

        return self::pipe(function () use ($size, $isList) {
            $pairs = [];
            foreach ($this as $key => $item) {
                $pairs[] = [$key, $item];
                if (count($pairs) === $size) {
                    yield new ALinqCollection(self::materializePairs($pairs, $isList));
                    $pairs = [];
                }
            }

            if ($pairs !== []) {
                yield new ALinqCollection(self::materializePairs($pairs, $isList));
            }
        }, true);
    }

    /**
     * {@inheritdoc}
     *
     * Follows the key rule of the source: a list is reindexed, a dictionary keeps its keys;
     * the padding is appended without an explicit key, so it never collides with a real
     * item (review 2026-10-08, 4.4).
     *
     * @throws InvalidArgumentException When the size is negative
     */
    #[\NoDiscard]
    public function pad(int $size, mixed $value): self
    {
        ALinqContract::requireAtLeast($size, 0, 'size', 'pad');
        $isList = $this->sourceIsList;

        return self::pipe(function () use ($size, $value, $isList) {
            $count = 0;
            foreach ($this as $key => $item) {
                if ($isList) {
                    yield $item;
                } else {
                    yield $key => $item;
                }
                $count++;
            }

            while ($count < $size) {
                yield $value;
                $count++;
            }
        }, $isList);
    }

    /**
     * {@inheritdoc}
     *
     * A sequence operation (RN-17): the result is always a reindexed list, nothing is
     * overwritten.
     */
    #[\NoDiscard]
    public function concat(iterable|callable $second): self
    {
        return self::pipe(function () use ($second) {
            foreach ($this as $item) {
                yield $item;
            }

            $secondIterable = is_callable($second) && !is_array($second) ? $second() : $second;
            foreach ($secondIterable as $item) {
                yield $item;
            }
        }, true);
    }

    /**
     * {@inheritdoc}
     */
    #[\NoDiscard]
    public function zip(iterable|callable $second, ?callable $resultSelector = null): self
    {
        return self::pipe(function () use ($second, $resultSelector) {
            $secondIterable = is_callable($second) && !is_array($second) ? $second() : $second;
            $secondIterator = is_array($secondIterable)
                ? new ArrayIterator($secondIterable)
                : ($secondIterable instanceof Traversable ? $secondIterable : new ArrayIterator(iterator_to_array($secondIterable)));

            if ($secondIterator instanceof IteratorAggregate) {
                $secondIterator = $secondIterator->getIterator();
            }

            $secondIterator->rewind();

            foreach ($this as $firstItem) {
                if (!$secondIterator->valid()) {
                    break;
                }

                $secondItem = $secondIterator->current();
                yield $resultSelector !== null ? $resultSelector($firstItem, $secondItem) : [$firstItem, $secondItem];
                $secondIterator->next();
            }
        }, true);
    }

    /**
     * {@inheritdoc}
     *
     * A deferred stage (2.4.0): on traversal the inner side is read once and indexed, then this
     * stream flows (O(inner) memory, as leftJoin()); a list, in outer order.
     */
    #[\NoDiscard]
    public function join(iterable $inner, callable $outerKeySelector, callable $innerKeySelector, callable $resultSelector, ?IALinqEqualityComparer $comparer = null): self
    {
        return self::pipe(
            fn() => ALinqContract::innerJoin($this, $inner, $outerKeySelector, $innerKeySelector, $resultSelector, $comparer),
            true
        );
    }

    /**
     * {@inheritdoc}
     *
     * A deferred stage (2.4.0), as join(): one result per outer item, its matches an ALinqCollection.
     */
    #[\NoDiscard]
    public function groupJoin(iterable $inner, callable $outerKeySelector, callable $innerKeySelector, callable $resultSelector, ?IALinqEqualityComparer $comparer = null): self
    {
        return self::pipe(
            fn() => ALinqContract::groupJoin($this, $inner, $outerKeySelector, $innerKeySelector, $resultSelector, $comparer),
            true
        );
    }

    /**
     * {@inheritdoc}
     */
    #[\NoDiscard]
    public function leftJoin(iterable $inner, callable $outerKeySelector, callable $innerKeySelector, ?callable $resultSelector = null, ?IALinqEqualityComparer $comparer = null): self
    {
        return self::pipe(
            fn() => ALinqContract::outerJoin('left', $this, $inner, $outerKeySelector, $innerKeySelector, $resultSelector, $comparer),
            true
        );
    }

    /**
     * {@inheritdoc}
     */
    #[\NoDiscard]
    public function rightJoin(iterable $inner, callable $outerKeySelector, callable $innerKeySelector, ?callable $resultSelector = null, ?IALinqEqualityComparer $comparer = null): self
    {
        return self::pipe(
            fn() => ALinqContract::outerJoin('right', $this, $inner, $outerKeySelector, $innerKeySelector, $resultSelector, $comparer),
            true
        );
    }

    /**
     * {@inheritdoc}
     */
    #[\NoDiscard]
    public function fullJoin(iterable $inner, callable $outerKeySelector, callable $innerKeySelector, ?callable $resultSelector = null, ?IALinqEqualityComparer $comparer = null): self
    {
        return self::pipe(
            fn() => ALinqContract::outerJoin('full', $this, $inner, $outerKeySelector, $innerKeySelector, $resultSelector, $comparer),
            true
        );
    }

    /**
     * {@inheritdoc}
     */
    #[\NoDiscard]
    public function orderBy(callable $keySelector, ?callable $comparer = null): self
    {
        return self::orderedStage($this, [[ALinqCallable::withKey($keySelector), 1, $comparer]]);
    }

    /**
     * {@inheritdoc}
     */
    #[\NoDiscard]
    public function orderByDescending(callable $keySelector, ?callable $comparer = null): self
    {
        return self::orderedStage($this, [[ALinqCallable::withKey($keySelector), -1, $comparer]]);
    }

    /**
     * {@inheritdoc}
     *
     * A deferred stage (2.2.0): on traversal it reads the upstream once, keeps every item
     * grouped (O(n)) and yields `key => ALinqCollection` (eager groups, as chunk() does), keys
     * in first-appearance order. The result is a dictionary keyed by the group key.
     *
     * @throws InvalidArgumentException When a key is not int, string or BackedEnum (at traversal)
     */
    #[\NoDiscard]
    public function groupBy(callable $keySelector, ?IALinqEqualityComparer $comparer = null): self
    {
        $keySelector = ALinqCallable::withKey($keySelector);
        return self::pipe(function () use ($keySelector, $comparer) {
            foreach (ALinqContract::groupItems($this, $keySelector, null, 'groupBy', $comparer) as $key => $items) {
                yield $key => new ALinqCollection($items);
            }
        }, false);
    }

    /**
     * {@inheritdoc}
     *
     * A deferred stage (2.2.0) that keeps one integer per key, not the items (O(keys)).
     *
     * @throws InvalidArgumentException When a key is not int, string or BackedEnum (at traversal)
     */
    #[\NoDiscard]
    public function countBy(callable $keySelector, ?IALinqEqualityComparer $comparer = null): self
    {
        $keySelector = ALinqCallable::withKey($keySelector);
        return self::pipe(function () use ($keySelector, $comparer) {
            // The message of an invalid key names groupBy(), as on the eager side since 1.3.0.
            yield from ALinqContract::countByKey($this, $keySelector, 'groupBy', $comparer);
        }, false);
    }

    /**
     * {@inheritdoc}
     *
     * A deferred stage (2.2.0) that keeps one accumulator and one position counter per key,
     * not the items (O(keys)); `$func($carry, $item, $position)` receives the position of the
     * item inside its group, as on the eager side.
     *
     * @throws InvalidArgumentException When a key is not int, string or BackedEnum (at traversal)
     */
    #[\NoDiscard]
    public function aggregateBy(callable $keySelector, mixed $seed, callable $func, ?IALinqEqualityComparer $comparer = null, ?callable $seedSelector = null): self
    {
        $keySelector = ALinqCallable::withKey($keySelector);
        return self::pipe(function () use ($keySelector, $seed, $func, $comparer, $seedSelector) {
            yield from ALinqContract::aggregateByKey($this, $keySelector, $seed, $func, 'groupBy', $comparer, $seedSelector);
        }, false);
    }

    /**
     * {@inheritdoc}
     *
     * Terminal (2.2.0): one pass over the stream.
     *
     * @throws InvalidArgumentException When a key is not valid, or (Throw) is produced twice
     */
    #[\NoDiscard]
    public function toDictionary(callable $keySelector, ?callable $elementSelector = null, DuplicateKeyPolicy $onDuplicate = DuplicateKeyPolicy::Throw, ?IALinqEqualityComparer $comparer = null): array
    {
        return ALinqContract::dictionary(
            $this,
            ALinqCallable::withKey($keySelector),
            $elementSelector === null ? null : ALinqCallable::withKey($elementSelector),
            $onDuplicate,
            $comparer
        );
    }

    /**
     * {@inheritdoc}
     *
     * Terminal (2.2.0): one pass over the stream; every element is kept (O(n)).
     *
     * @throws InvalidArgumentException When a key is not int, string or BackedEnum
     */
    #[\NoDiscard]
    public function toLookup(callable $keySelector, ?callable $elementSelector = null, ?IALinqEqualityComparer $comparer = null): ALinqLookup
    {
        return ALinqContract::lookup(
            $this,
            ALinqCallable::withKey($keySelector),
            $elementSelector === null ? null : ALinqCallable::withKey($elementSelector),
            $comparer
        );
    }

    /**
     * {@inheritdoc}
     *
     * A deferred stage (2.2.0): on traversal the keys are read first (O(keys)), then the
     * stream flows, remembering the keys already emitted.
     */
    #[\NoDiscard]
    public function exceptByKeys(iterable $keys, callable $keySelector, ?IALinqEqualityComparer $comparer = null): self
    {
        return $this->keyedSetStage($keys, $keySelector, false, $comparer);
    }

    /**
     * {@inheritdoc}
     *
     * A deferred stage (2.2.0), as exceptByKeys().
     */
    #[\NoDiscard]
    public function intersectByKeys(iterable $keys, callable $keySelector, ?IALinqEqualityComparer $comparer = null): self
    {
        return $this->keyedSetStage($keys, $keySelector, true, $comparer);
    }

    private function keyedSetStage(iterable $keys, callable $keySelector, bool $keepWhenPresent, ?IALinqEqualityComparer $comparer): self
    {
        $keySelector = ALinqCallable::withKey($keySelector);
        $isList = $this->sourceIsList;
        return self::pipe(function () use ($keys, $keySelector, $keepWhenPresent, $comparer, $isList) {
            foreach (ALinqContract::setByKeys($this, $keys, $keySelector, $keepWhenPresent, $comparer) as $key => $item) {
                if ($isList) {
                    yield $item;
                } else {
                    yield $key => $item;
                }
            }
        }, $isList);
    }

    /**
     * {@inheritdoc}
     *
     * @throws LogicException When this stage does not come straight from orderBy*()/thenBy*()
     */
    #[\NoDiscard]
    public function thenBy(callable $keySelector, ?callable $comparer = null): self
    {
        return $this->appendOrdering('thenBy', $keySelector, $comparer, 1);
    }

    /**
     * {@inheritdoc}
     *
     * @throws LogicException When this stage does not come straight from orderBy*()/thenBy*()
     */
    #[\NoDiscard]
    public function thenByDescending(callable $keySelector, ?callable $comparer = null): self
    {
        return $this->appendOrdering('thenByDescending', $keySelector, $comparer, -1);
    }

    /**
     * A new ordered stage over the upstream of the pending ordering, with one more criterion.
     *
     * @throws LogicException When no ordering is pending on this stage
     */
    private function appendOrdering(string $operation, callable $keySelector, ?callable $comparer, int $direction): self
    {
        if ($this->pendingOrdering === null) {
            throw new LogicException(sprintf('%s() requires a preceding orderBy().', $operation));
        }

        [$upstream, $criteria] = $this->pendingOrdering;
        $criteria[] = [ALinqCallable::withKey($keySelector), $direction, $comparer];

        return self::orderedStage($upstream, $criteria);
    }

    /**
     * The sorting stage: on traversal it buffers the upstream, computes every criterion's
     * key once per item, sorts stably by all criteria (ALinqContract::orderPositions()) and
     * yields by the key rule of the upstream (a list reindexed, a dictionary or an unknown
     * source with its keys). The ordering stays pending on the stage for thenBy*().
     *
     * @param self $upstream
     * @param list<array{0: Closure, 1: int, 2: callable|null}> $criteria
     * @return self
     */
    private static function orderedStage(self $upstream, array $criteria): self
    {
        $isList = $upstream->sourceIsList;

        $stage = self::pipe(function () use ($upstream, $criteria, $isList) {
            $keys = [];
            $items = [];
            foreach ($upstream as $key => $item) {
                $keys[] = $key;
                $items[] = $item;
            }

            $columns = [];
            foreach ($criteria as [$keySelector, $direction, $comparer]) {
                $column = [];
                foreach ($items as $position => $item) {
                    $column[] = $keySelector($item, $keys[$position]);
                }
                $columns[] = [$column, $direction, $comparer];
            }

            foreach (ALinqContract::orderPositions(count($items), $columns) as $position) {
                if ($isList) {
                    yield $items[$position];
                } else {
                    yield $keys[$position] => $items[$position];
                }
            }
        }, $isList);

        $stage->pendingOrdering = [$upstream, $criteria];
        return $stage;
    }

    /**
     * {@inheritdoc}
     */
    public function tap(callable $callback): self
    {
        $callback = ALinqCallable::withKey($callback);
        $isList = $this->sourceIsList;
        return self::pipe(function () use ($callback, $isList) {
            foreach ($this as $key => $item) {
                $callback($item, $key);
                if ($isList) {
                    yield $item;
                } else {
                    yield $key => $item;
                }
            }
        }, $isList);
    }

    /**
     * {@inheritdoc}
     */
    #[\NoDiscard]
    public function remember(): self
    {
        // Resumable memoization (review 2026-10-08, 4.2 and 4.12). The buffer holds
        // [key, item] pairs, so a source with repeated keys is replayed item by item
        // instead of collapsing on the key; and the upstream iterator is kept alive between
        // passes: a short-circuited pass (first(), any(), take(n)) caches what it consumed,
        // and the next pass replays the buffer and then keeps pulling from where the
        // upstream stopped. The upstream runs once, whatever the shape of the passes; a
        // single-pass PDO cursor can therefore be followed by first() and then toArray().
        $buffer   = [];
        $upstream = null;
        $complete = false;

        return self::pipe(function () use (&$buffer, &$upstream, &$complete): Generator {
            $index = 0;
            while (true) {
                if ($index < count($buffer)) {
                    [$key, $item] = $buffer[$index++];
                    yield $key => $item;
                    continue;
                }

                if ($complete) {
                    return;
                }

                if ($upstream === null) {
                    $source   = $this->getIterator();
                    $upstream = $source instanceof Iterator ? $source : new IteratorIterator($source);
                    $upstream->rewind();
                }

                if (!$upstream->valid()) {
                    $complete = true;
                    $upstream = null;
                    return;
                }

                $buffer[] = [$upstream->key(), $upstream->current()];
                $upstream->next();
            }
        }, $this->sourceIsList);
    }

    /**
     * {@inheritdoc}
     *
     * @throws UnderflowException When the collection is empty or no element matches
     */
    #[\NoDiscard]
    public function first(?callable $predicate = null): mixed
    {
        $predicate = $predicate === null ? null : ALinqCallable::withKey($predicate);
        foreach ($this as $key => $item) {
            if ($predicate === null || $predicate($item, $key)) {
                return $item;
            }
        }

        throw new UnderflowException(
            $predicate === null
                ? 'Cannot take first() of an empty collection.'
                : 'first(): no element matches the predicate.'
        );
    }

    /**
     * {@inheritdoc}
     */
    #[\NoDiscard]
    public function firstOrDefault(mixed $default = null, ?callable $predicate = null): mixed
    {
        $predicate = $predicate === null ? null : ALinqCallable::withKey($predicate);
        foreach ($this as $key => $item) {
            if ($predicate === null || $predicate($item, $key)) {
                return $item;
            }
        }

        return $default;
    }

    /**
     * {@inheritdoc}
     *
     * @throws UnderflowException When the collection is empty or no element matches
     */
    #[\NoDiscard]
    public function last(?callable $predicate = null): mixed
    {
        $predicate = $predicate === null ? null : ALinqCallable::withKey($predicate);
        $found = false;
        $last = null;

        foreach ($this as $key => $item) {
            if ($predicate === null || $predicate($item, $key)) {
                $last = $item;
                $found = true;
            }
        }

        if (!$found) {
            throw new UnderflowException(
                $predicate === null
                    ? 'Cannot take last() of an empty collection.'
                    : 'last(): no element matches the predicate.'
            );
        }

        return $last;
    }

    /**
     * {@inheritdoc}
     */
    #[\NoDiscard]
    public function lastOrDefault(mixed $default = null, ?callable $predicate = null): mixed
    {
        $predicate = $predicate === null ? null : ALinqCallable::withKey($predicate);
        $last = $default;

        foreach ($this as $key => $item) {
            if ($predicate === null || $predicate($item, $key)) {
                $last = $item;
            }
        }

        return $last;
    }

    /**
     * {@inheritdoc}
     *
     * @throws UnderflowException When the collection is empty or no element matches
     * @throws OverflowException When more than one element (or matching element) exists
     */
    #[\NoDiscard]
    public function single(?callable $predicate = null): mixed
    {
        return ALinqContract::single($this, $predicate === null ? null : ALinqCallable::withKey($predicate));
    }

    /**
     * {@inheritdoc}
     *
     * @throws OverflowException When more than one element matches
     */
    #[\NoDiscard]
    public function singleOrDefault(mixed $default = null, ?callable $predicate = null): mixed
    {
        $predicate = $predicate === null ? null : ALinqCallable::withKey($predicate);
        $match = null;
        $found = false;

        foreach ($this as $key => $item) {
            if ($predicate === null || $predicate($item, $key)) {
                if ($found) {
                    // Same messages as single() and the eager side (1.4.2).
                    throw new OverflowException($predicate === null
                        ? 'Sequence contains more than one element.'
                        : 'Sequence contains more than one matching element.');
                }
                $match = $item;
                $found = true;
            }
        }

        return $found ? $match : $default;
    }

    /**
     * {@inheritdoc}
     *
     * Without a predicate, answers whether the collection has at least one item (LINQ Any()).
     */
    #[\NoDiscard]
    public function any(?callable $predicate = null): bool
    {
        $predicate = $predicate === null ? null : ALinqCallable::withKey($predicate);
        foreach ($this as $key => $item) {
            if ($predicate === null || $predicate($item, $key)) {
                return true;
            }
        }

        return false;
    }

    /**
     * {@inheritdoc}
     *
     * Vacuous truth: an empty collection satisfies every predicate (RN-14). Without a
     * predicate, answers whether every item is truthy.
     */
    #[\NoDiscard]
    public function all(?callable $predicate = null): bool
    {
        $predicate = $predicate === null
            ? static fn(mixed $item): bool => (bool) $item
            : ALinqCallable::withKey($predicate);

        foreach ($this as $key => $item) {
            if (!$predicate($item, $key)) {
                return false;
            }
        }

        return true;
    }

    /**
     * {@inheritdoc}
     *
     * Without a comparer the match is strict (===). A comparer may answer bool (true =
     * equal) or an int in the `<=>` convention (0 = equal), RN-09.
     */
    #[\NoDiscard]
    public function contains(mixed $value, ?callable $comparer = null): bool
    {
        $equals = $comparer === null ? null : ALinqContract::equality($comparer);
        foreach ($this as $item) {
            if ($equals !== null ? $equals($item, $value) : $item === $value) {
                return true;
            }
        }

        return false;
    }

    /**
     * {@inheritdoc}
     *
     * With a predicate, counts the items that satisfy it (RN-23).
     */
    #[\NoDiscard]
    public function count(?callable $predicate = null): int
    {
        $predicate = $predicate === null ? null : ALinqCallable::withKey($predicate);
        $count = 0;
        foreach ($this as $key => $item) {
            if ($predicate === null || $predicate($item, $key)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * {@inheritdoc}
     *
     * null values are skipped; an empty collection sums to 0 (RN-15).
     *
     * @throws InvalidArgumentException When a value is not numeric
     */
    #[\NoDiscard]
    public function sum(?callable $selector = null): int|float
    {
        $selector = $selector === null ? null : ALinqCallable::withKey($selector);
        $sum = 0;
        foreach ($this as $key => $item) {
            $value = ALinqContract::numericValue($selector !== null ? $selector($item, $key) : $item, $key, 'sum');
            if ($value !== null) {
                $sum += $value;
            }
        }

        return $sum;
    }

    /**
     * {@inheritdoc}
     *
     * null values are skipped and do not count in the denominator (RN-15).
     *
     * @throws UnderflowException When the collection is empty or holds only null
     * @throws InvalidArgumentException When a value is not numeric
     */
    #[\NoDiscard]
    public function average(?callable $selector = null): int|float
    {
        return $this->mean($selector, false, null);
    }

    /**
     * {@inheritdoc}
     *
     * One traversal, like average(): null values are skipped; nothing to average returns
     * $default.
     *
     * @throws InvalidArgumentException When a value is not numeric
     */
    #[\NoDiscard]
    public function averageOrDefault(mixed $default = null, ?callable $selector = null): mixed
    {
        return $this->mean($selector, true, $default);
    }

    /**
     * Running mean in one traversal, nulls skipped; when there is no value, $default
     * ($orDefault) or UnderflowException.
     */
    private function mean(?callable $selector, bool $orDefault, mixed $default): mixed
    {
        $selector = $selector === null ? null : ALinqCallable::withKey($selector);
        $sum = 0;
        $count = 0;

        foreach ($this as $key => $item) {
            $value = ALinqContract::numericValue($selector !== null ? $selector($item, $key) : $item, $key, 'average');
            if ($value !== null) {
                $sum += $value;
                $count++;
            }
        }

        if ($count === 0) {
            if ($orDefault) {
                return $default;
            }
            throw new UnderflowException('Cannot compute average() of an empty collection (null values are skipped).');
        }

        return $sum / $count;
    }

    /**
     * {@inheritdoc}
     *
     * null values are skipped (RN-15).
     *
     * @throws UnderflowException When the collection is empty or holds only null
     * @throws InvalidArgumentException When a value is not comparable (array, non-DateTime object)
     */
    #[\NoDiscard]
    public function min(?callable $selector = null, ?callable $comparer = null): mixed
    {
        return $this->extreme($selector, $comparer, 'min', -1, false, null);
    }

    /**
     * {@inheritdoc}
     *
     * One traversal, like min(): null values are skipped; nothing to compare returns $default.
     *
     * @throws InvalidArgumentException When a value is not comparable (array, non-DateTime object)
     */
    #[\NoDiscard]
    public function minOrDefault(mixed $default = null, ?callable $selector = null, ?callable $comparer = null): mixed
    {
        return $this->extreme($selector, $comparer, 'min', -1, true, $default);
    }

    /**
     * {@inheritdoc}
     *
     * null values are skipped (RN-15).
     *
     * @throws UnderflowException When the collection is empty or holds only null
     * @throws InvalidArgumentException When a value is not comparable (array, non-DateTime object)
     */
    #[\NoDiscard]
    public function max(?callable $selector = null, ?callable $comparer = null): mixed
    {
        return $this->extreme($selector, $comparer, 'max', 1, false, null);
    }

    /**
     * {@inheritdoc}
     *
     * One traversal, like max(): null values are skipped; nothing to compare returns $default.
     *
     * @throws InvalidArgumentException When a value is not comparable (array, non-DateTime object)
     */
    #[\NoDiscard]
    public function maxOrDefault(mixed $default = null, ?callable $selector = null, ?callable $comparer = null): mixed
    {
        return $this->extreme($selector, $comparer, 'max', 1, true, $default);
    }

    /**
     * Smallest ($direction -1) or largest (1) value in one traversal, nulls skipped; without a
     * comparer only comparable values are accepted; the comparison is
     * ALinqContract::isMoreExtreme(), shared with the eager side (2.2.0); when there is none,
     * $default ($orDefault) or UnderflowException.
     */
    private function extreme(?callable $selector, ?callable $comparer, string $operation, int $direction, bool $orDefault, mixed $default): mixed
    {
        $selector = $selector === null ? null : ALinqCallable::withKey($selector);
        $best = null;
        $first = true;

        foreach ($this as $key => $item) {
            $val = $selector !== null ? $selector($item, $key) : $item;
            if ($comparer === null) {
                $val = ALinqContract::comparableValue($val, $key, $operation);
            }
            if ($val === null) {
                continue;
            }
            if ($first || ALinqContract::isMoreExtreme($val, $best, $direction, $comparer)) {
                $best = $val;
                $first = false;
            }
        }

        if ($first) {
            if ($orDefault) {
                return $default;
            }
            throw new UnderflowException(sprintf('Cannot compute %s() of an empty collection (null values are skipped).', $operation));
        }

        return $best;
    }

    /**
     * {@inheritdoc}
     *
     * @throws UnderflowException When the collection is empty
     */
    #[\NoDiscard]
    public function minBy(callable $keySelector, ?callable $comparer = null): mixed
    {
        return $this->extremeBy($keySelector, $comparer, 'minBy', -1, false, null);
    }

    /**
     * {@inheritdoc}
     *
     * One traversal, like minBy(); an empty collection returns $default.
     */
    #[\NoDiscard]
    public function minByOrDefault(mixed $default, callable $keySelector, ?callable $comparer = null): mixed
    {
        return $this->extremeBy($keySelector, $comparer, 'minBy', -1, true, $default);
    }

    /**
     * {@inheritdoc}
     *
     * @throws UnderflowException When the collection is empty
     */
    #[\NoDiscard]
    public function maxBy(callable $keySelector, ?callable $comparer = null): mixed
    {
        return $this->extremeBy($keySelector, $comparer, 'maxBy', 1, false, null);
    }

    /**
     * {@inheritdoc}
     *
     * One traversal, like maxBy(); an empty collection returns $default.
     */
    #[\NoDiscard]
    public function maxByOrDefault(mixed $default, callable $keySelector, ?callable $comparer = null): mixed
    {
        return $this->extremeBy($keySelector, $comparer, 'maxBy', 1, true, $default);
    }

    /**
     * First element whose key is the smallest ($direction -1) or the largest (1), in one
     * traversal (ALinqContract::isMoreExtreme(), shared with the eager side since 2.2.0); when
     * the collection is empty, $default ($orDefault) or UnderflowException.
     */
    private function extremeBy(callable $keySelector, ?callable $comparer, string $operation, int $direction, bool $orDefault, mixed $default): mixed
    {
        $keySelector = ALinqCallable::withKey($keySelector);
        $bestItem = null;
        $bestKey = null;
        $first = true;

        foreach ($this as $key => $item) {
            $val = $keySelector($item, $key);
            if ($first || ALinqContract::isMoreExtreme($val, $bestKey, $direction, $comparer)) {
                $bestKey = $val;
                $bestItem = $item;
                $first = false;
            }
        }

        if ($first) {
            if ($orDefault) {
                return $default;
            }
            throw new UnderflowException(sprintf('Cannot compute %s() of an empty collection.', $operation));
        }

        return $bestItem;
    }

    /**
     * {@inheritdoc}
     */
    #[\NoDiscard]
    public function aggregate(mixed $seed, callable $func): mixed
    {
        $acc = $seed;
        foreach ($this as $key => $item) {
            $acc = $func($acc, $item, $key);
        }

        return $acc;
    }

    /**
     * {@inheritdoc}
     *
     * Terminal (2.2.0): one pass; the memory is the text being built.
     *
     * @throws InvalidArgumentException For a value that has no text
     */
    #[\NoDiscard]
    public function implode(string $separator = '', ?callable $selector = null): string
    {
        return ALinqContract::implode($this, $separator, $selector === null ? null : ALinqCallable::withKey($selector));
    }

    /**
     * {@inheritdoc}
     */
    public function each(callable $callback): self
    {
        $callback = ALinqCallable::withKey($callback);
        foreach ($this as $key => $item) {
            $callback($item, $key);
        }

        return $this;
    }

    /**
     * {@inheritdoc}
     */
    #[\NoDiscard]
    public function toArray(): array
    {
        return self::materialize($this, $this->sourceIsList);
    }

    /**
     * JsonSerializable: a list becomes a JSON array, a dictionary a JSON object (RN-24).
     *
     * @return array
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * Materializes a stream without ever losing an item (key rule, RN-04).
     *
     * A known list is reindexed; a known dictionary keeps its keys and appends an item
     * whose key collides instead of overwriting it; an unknown source (Generator, factory)
     * is a list when every key is an integer and a dictionary otherwise (the 1.1.2 rule).
     * Before 1.1.2 every materializer did `$result[$key] = $item`: a source built from two
     * `yield from`, or any where()/skip() over a plain list, reported count() = 4 and
     * returned two items from toArray().
     *
     * @param iterable $items
     * @param bool|null $isList
     * @return array
     */
    private static function materialize(iterable $items, ?bool $isList): array
    {
        if ($isList === true) {
            $result = [];
            foreach ($items as $item) {
                $result[] = $item;
            }
            return $result;
        }

        $pairs = [];
        foreach ($items as $key => $item) {
            $pairs[] = [$key, $item];
        }

        return self::materializePairs($pairs, $isList);
    }

    /**
     * The key rule applied to a buffered run of [key, item] pairs (materialize() and the
     * chunks of chunk()).
     *
     * @param array<int, array{0: mixed, 1: mixed}> $pairs
     * @param bool|null $isList
     * @return array
     */
    private static function materializePairs(array $pairs, ?bool $isList): array
    {
        if ($isList === true) {
            return array_column($pairs, 1);
        }

        if ($isList === null) {
            $allIntegerKeys = true;
            foreach ($pairs as [$key]) {
                if (!is_int($key)) {
                    $allIntegerKeys = false;
                    break;
                }
            }
            if ($allIntegerKeys) {
                return array_column($pairs, 1);
            }
        }

        $result = [];
        foreach ($pairs as [$key, $item]) {
            if (array_key_exists($key, $result)) {
                $result[] = $item;
            } else {
                $result[$key] = $item;
            }
        }

        return $result;
    }

    /**
     * {@inheritdoc}
     */
    #[\NoDiscard]
    public function toCollection(): ALinqCollection
    {
        return ALinqCollection::from($this->toArray());
    }

    /**
     * {@inheritdoc}
     */
    #[\NoDiscard]
    public function toObject(): stdClass
    {
        return (object)$this->toArray();
    }
}
