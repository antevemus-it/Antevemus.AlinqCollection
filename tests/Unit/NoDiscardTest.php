<?php

declare(strict_types=1);

namespace Antevemus\ALinq\Tests\Unit;

use Antevemus\ALinq\ALinqCollection;
use Antevemus\ALinq\ALinqLazyCollection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * #[\NoDiscard] on the operators of both collections (2.5.0).
 *
 * Every public method that returns a value carries the attribute, so that PHP 8.5 warns about
 * `$c->where(...);` with the result thrown away, the classic mistake with a collection that
 * returns a new one. The exceptions exist for their side effect or are called by the language.
 * On PHP 8.4 the attribute is inert: it is only read by reflection, never instantiated.
 */
class NoDiscardTest extends TestCase
{
    /** Methods that are called for their side effect, or by the language. */
    public const EXEMPT = [
        'each', 'eachRecursive', 'tap',
        'current', 'key', 'next', 'prev', 'reset', 'end',
        'getIterator', 'jsonSerialize',
    ];

    /** @return array<string, array{class-string}> */
    public static function collections(): array
    {
        return ['eager' => [ALinqCollection::class], 'lazy' => [ALinqLazyCollection::class]];
    }

    /** @param class-string $class */
    #[DataProvider('collections')]
    public function testEveryPublicMethodThatReturnsAValueIsMarked(string $class): void
    {
        $missing = [];
        $exemptMarked = [];
        foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $name = $method->getName();
            if (str_starts_with($name, '__')) {
                continue;
            }
            $marked = $method->getAttributes('NoDiscard') !== [];
            if (in_array($name, self::EXEMPT, true)) {
                if ($marked) {
                    $exemptMarked[] = $name;
                }
                continue;
            }
            if (!$marked && (string) $method->getReturnType() !== 'void') {
                $missing[] = $name;
            }
        }

        $this->assertSame([], $missing, 'public methods without #[\\NoDiscard]');
        $this->assertSame([], $exemptMarked, 'side-effect methods must not carry #[\\NoDiscard]');
    }

    public function testDiscardingTheResultOfAnOperatorWarnsFromPhp85(): void
    {
        if (PHP_VERSION_ID < 80500) {
            $this->markTestSkipped('#[\\NoDiscard] is enforced from PHP 8.5.');
        }

        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        });
        try {
            $collection = ALinqCollection::from([1, 2, 3]);
            $collection->where(static fn(int $x): bool => $x > 1);
            $collection->each(static function (): void {
            });
            ALinqLazyCollection::from([1, 2, 3])->select(static fn(int $x): int => $x * 2);
        } finally {
            restore_error_handler();
        }

        $this->assertCount(2, $warnings, implode(' | ', $warnings));
        $this->assertStringContainsString('where', $warnings[0]);
        $this->assertStringContainsString('select', $warnings[1]);
    }
}
