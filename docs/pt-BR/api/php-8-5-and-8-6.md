# PHP 8.5 e 8.6: o operador pipe, a aplicação parcial e o `#[\NoDiscard]`

A ALinq roda sem mudança no PHP 8.4, 8.5 e 8.6, e o CI roda a suíte inteira nas três versões. Esta página mostra o que as duas versões mais novas acrescentam ao jeito de escrever uma coleção.

## O operador pipe `|>` (PHP 8.5)

O `|>` passa o valor da esquerda como único argumento do callable da direita. Um método da coleção não é um callable por si só, então cada passo é um callable de primeira classe de uma função que recebe o valor (`ALinqCollection::from(...)`) ou uma arrow function entre parênteses que chama o método. A cadeia de métodos continua sendo a forma mais curta; o pipe compensa quando os passos são funções suas que você quer compor.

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
// Resultado: 165.5
```

No PHP 8.4, o `|>` é erro de sintaxe: deixe esses trechos em arquivos que só o PHP 8.5 em diante carrega.

## Aplicação parcial (PHP 8.6)

Uma chamada com `?` no lugar de um argumento devolve uma closure que espera por ele: `str_pad(?, 3, '0', STR_PAD_LEFT)` é uma função de um texto. A ALinq entrega a chave do item como segundo argumento ao callback que aceita um (desde a 1.3.0: os parâmetros declarados das suas closures, os parâmetros obrigatórios de uma função interna como `intval()`). Uma closure feita por aplicação parcial é lida como a função interna: recebe a chave só quando o segundo parâmetro é obrigatório. Assim o `...`, que traz de volta os parâmetros opcionais da função, nunca transforma um deles na chave (`trim(?, ...)` apara os espaços, como `trim(...)`), e um `?` escrito para o segundo argumento pede a chave (desde a 2.5.0).

<!-- tested: 11-partial -->
```php
use Antevemus\ALinq\ALinqCollection;

$trimmed = ALinqCollection::from(['a' => ' Ana ', 'b' => ' Bia '])->select(trim(?, ...))->toArray();
// Resultado: ['a' => 'Ana', 'b' => 'Bia']

$padded = ALinqCollection::from(['x' => '7'])->select(str_pad(?, 3, '0', STR_PAD_LEFT))->toArray();
// Resultado: ['x' => '007']

$label = fn(string $value, string $key, string $prefix): string => "$prefix$key=$value";
$labelled = ALinqCollection::from(['x' => 'v'])->select($label(?, ?, '#'))->toArray();
// Resultado: ['x' => '#x=v']
```

No PHP 8.5 e anteriores, os marcadores são erro de sintaxe.

## Resultado que precisa ser usado: `#[\NoDiscard]` (desde a 2.5.0)

Os operadores nunca mudam a coleção em que são chamados: `where()`, `select()`, `orderBy()` e os outros devolvem uma nova. Escrever `$orders->where(...);` e ler `$orders` depois é o erro clássico. Desde a 2.5.0, todo método público que devolve valor tem `#[\NoDiscard]`, e o PHP 8.5 em diante avisa quando o resultado é jogado fora:

```php
$orders->where(fn($order) => $order['status'] === 'paid');
// Warning: The return value of method Antevemus\ALinq\ALinqCollection::where() should either be used
// or intentionally ignored by casting it as (void)
```

- Os métodos chamados pelo efeito colateral não têm o atributo: `each()`, `eachRecursive()` e `tap()`, os do ponteiro interno (`current()`, `key()`, `next()`, `prev()`, `reset()`, `end()`) e os que a linguagem chama (`getIterator()`, `jsonSerialize()`).
- O aviso sai na chamada, antes de o método rodar, também quando ele depois lança exceção. Um tratador de erro que transforma aviso em exceção (o PHPUnit com `failOnWarning`, a maioria dos frameworks) transforma a chamada descartada em exceção: guarde o resultado, ou use o cast `(void)` no PHP 8.5 em diante.
- Para rodar um pipeline lazy só pelo efeito colateral, termine com `each()`, ou escreva `(void) $lazy->toArray();`.
- No PHP 8.4, o atributo não faz nada.
