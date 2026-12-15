<?php

declare(strict_types=1);

/**
 * Closures built by partial application (PHP 8.6). This file is only loaded from PHP 8.6: on older
 * versions the placeholder syntax does not parse. It sits outside tests/Unit and tests/Contract, so
 * PHPUnit never opens it by itself.
 *
 * @return array<string, Closure>
 */

$label = static fn(string $value, string $key, string $prefix): string => "$prefix$key=$value";

return [
    'trim(?, ...)' => trim(?, ...),
    'intval(?, ...)' => intval(?, ...),
    'str_pad(?, 3, "0", STR_PAD_LEFT)' => str_pad(?, 3, '0', STR_PAD_LEFT),
    'label(?, ?, "#")' => $label(?, ?, '#'),
];
