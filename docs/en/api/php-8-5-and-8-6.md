# PHP 8.5 and 8.6: the pipe operator, partial application and `#[\NoDiscard]`

ALinq runs unchanged on PHP 8.4, 8.5 and 8.6, and the CI runs the whole suite on the three of them. This page shows what the two newer versions add to the way a collection is written.

## The pipe operator `|>` (PHP 8.5)

`|>` passes the value on its left as the only argument of the callable on its right. A method of a collection is not a callable by itself, so each step is either a first-class callable of a function that takes the value (`ALinqCollection::from(...)`) or an arrow function between parentheses that calls the method. The chain of methods is still the shorter form; the pipe pays off when the steps are functions of your own that you want to compose.

<!-- tested: 11-pipe -->
```php
use Antevemus\ALinq\ALinqCollection;

$orders = [
    ['id' => 1, 'status' => 'paid', 'total' => 120.0],
    ['id' => 2, 'status' => 'open', 'total' => 80.0],
    ['id' => 3, 'status' => 'paid', 'total' => 45.5],
];

$paidTotal = $orders
    |> ALinqCollection::from(...)
    |> (fn($orders) => $orders->where(fn($order) => $order['status'] === 'paid'))
    |> (fn($paid) => $paid->sum(fn($order) => $order['total']));
// Result: 165.5
```

On PHP 8.4, `|>` is a syntax error: keep these blocks in files that only PHP 8.5 and later load.

## Partial application (PHP 8.6)

A call with `?` in place of an argument returns a closure that waits for it: `str_pad(?, 3, '0', STR_PAD_LEFT)` is a function of one string. ALinq hands the key of the item as a second argument to a callback that accepts one (since 1.3.0: the declared parameters of your own closures, the required parameters of an internal function such as `intval()`). A closure built by partial application is read like the internal function: it gets the key only when its second parameter is required. So `...`, which brings back the optional parameters of the function, never turns one of them into the key (`trim(?, ...)` trims spaces, as `trim(...)` does), and a `?` written for the second argument asks for it (since 2.5.0).

<!-- tested: 11-partial -->
```php
use Antevemus\ALinq\ALinqCollection;

$trimmed = ALinqCollection::from(['a' => ' Ana ', 'b' => ' Bia '])->select(trim(?, ...))->toArray();
// Result: ['a' => 'Ana', 'b' => 'Bia']

$padded = ALinqCollection::from(['x' => '7'])->select(str_pad(?, 3, '0', STR_PAD_LEFT))->toArray();
// Result: ['x' => '007']

$label = fn(string $value, string $key, string $prefix): string => "$prefix$key=$value";
$labelled = ALinqCollection::from(['x' => 'v'])->select($label(?, ?, '#'))->toArray();
// Result: ['x' => '#x=v']
```

On PHP 8.5 and older, the placeholders are a syntax error.

## Results that must be used: `#[\NoDiscard]` (since 2.5.0)

The operators never change the collection they are called on: `where()`, `select()`, `orderBy()` and the others return a new one. Writing `$orders->where(...);` and reading `$orders` afterwards is the classic mistake. Since 2.5.0 every public method that returns a value carries `#[\NoDiscard]`, so PHP 8.5 and later warn when its result is thrown away:

```php
$orders->where(fn($order) => $order['status'] === 'paid');
// Warning: The return value of method Antevemus\ALinq\ALinqCollection::where() should either be used
// or intentionally ignored by casting it as (void)
```

- The methods called for their side effect do not carry it: `each()`, `eachRecursive()` and `tap()`, the methods of the internal pointer (`current()`, `key()`, `next()`, `prev()`, `reset()`, `end()`) and the ones the language calls (`getIterator()`, `jsonSerialize()`).
- The warning comes when the method is called, before it runs, also when it then throws. An error handler that turns warnings into exceptions (PHPUnit with `failOnWarning`, most frameworks) turns a discarded call into an exception: assign the result, or cast it with `(void)` on PHP 8.5 and later.
- To run a lazy pipeline only for its side effects, end it with `each()`, or write `(void) $lazy->toArray();`.
- On PHP 8.4 the attribute does nothing.
