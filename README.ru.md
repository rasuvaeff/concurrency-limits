# rasuvaeff/concurrency-limits

[![Latest Stable Version](https://poser.pugx.org/rasuvaeff/concurrency-limits/v)](https://packagist.org/packages/rasuvaeff/concurrency-limits)
[![Total Downloads](https://poser.pugx.org/rasuvaeff/concurrency-limits/downloads)](https://packagist.org/packages/rasuvaeff/concurrency-limits)
[![Build](https://github.com/rasuvaeff/concurrency-limits/actions/workflows/build.yml/badge.svg)](https://github.com/rasuvaeff/concurrency-limits/actions/workflows/build.yml)
[![Static analysis](https://github.com/rasuvaeff/concurrency-limits/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/rasuvaeff/concurrency-limits/actions/workflows/static-analysis.yml)
[![Psalm level](https://img.shields.io/badge/psalm-level_1-blue.svg)](https://github.com/rasuvaeff/concurrency-limits/actions/workflows/static-analysis.yml)
[![PHP](https://img.shields.io/packagist/dependency-v/rasuvaeff/concurrency-limits/php)](https://packagist.org/packages/rasuvaeff/concurrency-limits)
[![License](https://img.shields.io/badge/license-BSD--3--Clause-blue.svg)](LICENSE.md)
[English version](README.md)

Адаптивный ограничитель параллелизма для PHP: bulkhead, у которого лимит не
задан руками, а следует за задержкой и перегрузкой. Порт алгоритма AIMD из
Netflix [concurrency-limits](https://github.com/Netflix/concurrency-limits).

> Используете AI-ассистента? В [llms.txt](llms.txt) — компактный справочник по API, его можно передать модели.

> **Статус: 0.x, в разработке.** Готовы AIMD, Vegas, Gradient2, хранилища в
> памяти, на APCu и Redis и PSR-15 middleware для сброса нагрузки. До 1.0 API
> может меняться в минорных релизах.

## Требования

- PHP 8.3+
- [`rasuvaeff/bulkhead`](https://github.com/rasuvaeff/bulkhead) ^1.5 — интерфейс `Bulkhead` и `BulkheadFullException`
- [`rasuvaeff/context`](https://github.com/rasuvaeff/context) ^1.0 — бюджет, который ограничивает ожидание
- по желанию: `ext-apcu` (`ApcuAdaptiveStore`), `ext-redis` или `predis/predis` (`RedisAdaptiveStore`), `psr/http-server-middleware` + фабрика PSR-17 (`LoadSheddingMiddleware`)
- [`rasuvaeff/duration`](https://github.com/rasuvaeff/duration) ^1.1

## Установка

```bash
composer require rasuvaeff/concurrency-limits
```

## Использование

```php
use Rasuvaeff\ConcurrencyLimits\AdaptiveBulkhead;
use Rasuvaeff\ConcurrencyLimits\AimdLimit;
use Rasuvaeff\ConcurrencyLimits\ApcuAdaptiveStore;
use Rasuvaeff\Duration\Duration;

// PHP-FPM: один лимит на хост, общий для всех воркеров через APCu.
$bulkhead = new AdaptiveBulkhead(
    name: 'payments-api',
    algorithm: new AimdLimit(timeout: Duration::millis(300)),
    store: new ApcuAdaptiveStore(),
    lease: Duration::seconds(30),
    isDrop: static fn(\Throwable $e): bool => $e instanceof TimeoutException,
);

$result = $bulkhead->call(static fn() => $client->charge($order));
```

Каждый вызов берёт слот в пределах текущего лимита и освобождает его вместе с
сэмплом. Если слота нет, вызов отклоняется сразу или [ждёт](#ожидание-слота). Тот, чей сэмпл закрыл окно, применяет
алгоритм и публикует новый лимит:

| Итог окна | AIMD |
|---|---|
| хоть один вызов — drop, или среднее время выше `timeout` | `limit = floor(limit × backoffRatio)` |
| без перегрузки, занята хотя бы половина лимита | `limit + 1` |
| без перегрузки, занято меньше половины | без изменений — простаивающий лимит не растёт |

Результат всегда зажат в `[minLimit, maxLimit]`.

### Что считается сэмплом

| Вызов | Сэмпл |
|---|---|
| вернул результат | `dropped = false` |
| бросил исключение, `isDrop` вернул true (таймауты, 503 от зависимости) | `dropped = true` |
| бросил что-то другое (валидация, 404) | нет — о нагрузке это ничего не говорит |
| пережил свою аренду `lease` (с результатом или без) | `dropped = true` с настоящим временем — его слот уже отобран |
| отклонён с `BulkheadFullException` | нет |

### Приоритеты

`withShare()` возвращает тот же bulkhead — то же имя, лимит и слоты — для
вызовов, которым доступна только часть лимита. При перегрузке их отклоняют
первыми:

```php
$batch = $bulkhead->withShare(percent: 60);

$bulkhead->call($charge);  // проходит, пока занято меньше лимита
$batch->call($syncReport); // проходит, пока занято меньше 60% лимита
```

Доля округляется вниз, но не меньше одного слота, и сравнивается со **всеми**
занятыми слотами имени, а не только со слотами своего приоритета. Повторный
`withShare()` заменяет прежнюю долю. `limit()` остаётся полным лимитом, а
`availableSlots()` и `BulkheadFullException::$maxConcurrent` учитывают долю.

- **Это потолок, а не бронь.** Важные вызовы могут занять все слоты, и тогда
  фоновые не пройдут совсем. (Разделы Netflix устроены наоборот: гарантируют
  минимум и ради него превышают общий лимит.)
- **При малом лимите доля грубая.** При лимите 1 все доли равны.
- **Доля 50 и меньше сама лимит не поднимет.** Алгоритмы поднимают его, только
  пока занята хотя бы половина: при лимите 21 доля 50% останавливается на 10
  слотах, а нужно 11. Пока не придут более важные вызовы, лимит не растёт.
- **Одна фоновая нагрузка завышает лимит.** AIMD поднимает его, пока сами вызовы
  не займут около двух ёмкостей C, поэтому при доле `s` лимит устанавливается
  около `2C / s`: примерно 3,3C при 60% вместо 2C (по симуляции). Пришедшие
  затем важные вызовы допускаются до этого лимита, пока AIMD его не снизит.
  Задайте `maxLimit` по тому, что выдержит зависимость.

### Ожидание слота

```php
use Rasuvaeff\ConcurrencyLimits\WaitPolicy;

$bulkhead = new AdaptiveBulkhead(
    name: 'payments-api',
    algorithm: new AimdLimit(timeout: Duration::millis(300)),
    store: new ApcuAdaptiveStore(),
    lease: Duration::seconds(30),
    wait: new WaitPolicy(maxWait: Duration::millis(200)),
);
```

Вызов без слота повторяет попытку каждые `pollInterval` ± разброс, а через
`maxWait` отклоняется с `BulkheadFullException` (`$waited` — сколько он ждал).

- **Очереди и порядка нет.** Освободившийся слот достаётся тому, кто спросил
  первым, и замечается с задержкой до одного `pollInterval`. Каждая попытка —
  ещё одно обращение к хранилищу.
- **Ждущий вызов занимает PHP-воркер.** Под PHP-FPM держите `maxWait` коротким,
  иначе очередь просто переедет от зависимости в ваш пул воркеров.
- **Ожидание не входит во время вызова**, поэтому лимит не снижает.
- **`InMemoryAdaptiveStore` требует параллельности внутри процесса** (файберы,
  корутины Swoole с подходящим `sleeper`). В обычном синхронном процессе слот
  освободить некому, пока единственный поток спит.
- `withContext()` (его вызывает pipeline из `rasuvaeff/resilience` с `context:`)
  ограничивает ожидание остатком бюджета. Истёкший или отменённый контекст слот
  не берёт и бросает `ContextExpiredException` или `ContextCancelledException`,
  но не `BulkheadFullException`.
- `onAccepted` и `onRejected` получают имя, время ожидания и долю: видно,
  помогает ли ожидание и какой приоритет отклоняют.

### Выбор хранилища

| Хранилище | Лимит на | Обращений на вызов | Время окна | Для чего |
|---|---|---|---|---|
| `InMemoryAdaptiveStore` | процесс | нет | `hrtime()` | RoadRunner, Swoole, CLI-воркеры, тесты — под PHP-FPM каждый запрос начинает заново |
| `ApcuAdaptiveStore` | хост | нет (спинлок на `apcu_add`) | `hrtime()` | PHP-FPM; лимит на узел, как у Netflix |
| `RedisAdaptiveStore` | кластер | 2 (acquire, release) + 1 на закрытое окно | Redis `TIME` | один общий лимит на все хосты |

Все три держат слоты, открытое окно и оценку одного имени вместе, поэтому один
атомарный шаг пропускает вызов, а другой освобождает его вместе с сэмплом. Окно
забирает ровно один вызывающий; новая оценка публикуется с проверкой версии и,
если гонку выиграл другой, применяется заново до трёх раз. Отказ в сторону
закрытия: занятый замок APCu отклоняет вызов, недоступный Redis бросает
исключение. Ключи Redis помечены hash tag (`{name}`) для Redis Cluster.

```php
use Rasuvaeff\ConcurrencyLimits\Redis\PhpRedisScriptRunner;
use Rasuvaeff\ConcurrencyLimits\RedisAdaptiveStore;

$store = new RedisAdaptiveStore(new PhpRedisScriptRunner($redis)); // или PredisScriptRunner
```

### Выбор алгоритма

| Алгоритм | Реагирует на | Устанавливается на (симулированный сервер, ёмкость C, timeout 2× базовой задержки) | Когда брать |
|---|---|---|---|
| `AimdLimit` (по умолчанию) | drop и `rtt > timeout` | ≈ 2C: растёт, пока вызовы не упрутся в timeout | есть бюджет задержки; проще всего объяснить |
| `VegasLimit` | оценку очереди `limit × (1 − baseline / rtt)` | ≈ C … C + 26 | задержка растёт с нагрузкой раньше, чем что-то падает |
| `Gradient2Limit` | короткое против долгого среднего времени вызова | следует за изменением задержки, не ёмкости | задержка дрейфует; при постоянной очереди к C не сходится |

Диапазоны взяты из `tests/SimulatedServerTest.php` (серверы ёмкостью 2–300,
базовая задержка 0,5–50 мс, спрос 10×C). AIMD и Vegas снижают лимит до новой
ёмкости, когда она падает вдвое, и восстанавливаются, когда она возвращается.
Gradient2 за ёмкостью не следит: он снижает лимит при скачке задержки и
возвращает его, когда задержка вернулась. При стабильной задержке градиент
равен 1, и лимит растёт на `queueSize` каждое окно, пока `inflight < limit / 2`, —
примерно до двойного спроса, но не выше `maxLimit`, независимо от ёмкости
(у Netflix так же).

### Настройки

| Класс | Параметр | По умолчанию | Примечание |
|---|---|---|---|
| `AimdLimit` | `timeout` | обязателен | бюджет задержки; у Netflix 5 с, PHP-обработчик почти никогда до них не доходит, и лимит стоял бы на `maxLimit` |
| | `initialLimit` | 20 | как у Netflix |
| | `minLimit` | 1 | у Netflix 20; 1 позволяет опуститься ниже стартового |
| | `maxLimit` | 200 | как у Netflix |
| | `backoffRatio` | 0.9 | `[0.5, 1)`, как у Netflix |
| `VegasLimit` | `initialLimit` / `minLimit` / `maxLimit` | 20 / 1 / 1000 | как у Netflix, кроме `minLimit` |
| | `smoothing` | 1.0 | `(0, 1]`; 1 = без сглаживания |
| | `probeMultiplier` | 30 | базовое время вызова перемеряется каждые `jitter × probeMultiplier × limit` окон |
| | `jitter` | `Randomizer::getFloat(0.5, 1.0)` | в тестах передайте фиксированное значение |
| `Gradient2Limit` | `initialLimit` / `minLimit` / `maxLimit` | 20 / 1 / 200 | как у Netflix, кроме `minLimit` |
| | `smoothing` | 0.2 | `(0, 1]` |
| | `queueSize` | 4 | запас сверх градиента |
| | `longWindow` | 600 | окон в долгом среднем (первые 10 — обычное среднее) |
| | `rttTolerance` | 1.5 | ≥ 1; во сколько раз медленнее долгого среднего ещё считается нормой |
| `WindowPolicy` | `size` | 10 | окно закрывается после `size` сэмплов **и** `minDuration` |
| | `minDuration` | 1 с | |
| `AdaptiveBulkhead` | `name` | обязателен | `/^[A-Za-z0-9_.:-]+\z/` — становится ключом хранилища |
| | `lease` | обязателен | TTL занятого слота |
| | `isDrop` | ничего | какие исключения означают перегрузку |
| | `clock` | `hrtime()` | монотонные микросекунды для времени вызова и ожидания; в тестах подставить свои |
| | `observer` | ничего | `LimitObserver::limitChanged(name, previous, current)` при каждом изменении применяемого лимита |
| | `wait` | ничего | `WaitPolicy`; без неё отказ сразу |
| | `sleeper` | `usleep()` | `Rasuvaeff\Bulkhead\Sleeper\SleeperInterface`; в тестах `FakeSleeper` |
| | `onAccepted` / `onRejected` | ничего | `Closure(string $name, Duration $waited, int $sharePercent)` |
| `WaitPolicy` | `maxWait` | обязателен | > 0 |
| | `pollInterval` | 50 мс | > 0 |
| | `pollJitter` | 0.5 | `[0, 1]`; каждая пауза меняется в пределах ±(разброс × интервал) |
| `InMemoryAdaptiveStore` | `clock` | `hrtime()` | время окна и аренды; в тестах передайте те же поддельные часы, что и bulkhead |
| `ApcuAdaptiveStore` | `keyPrefix` | `concurrency-limits:` | |
| | `lockMaxAttempts` / `lockRetryMicros` | 100 / 1000 | бюджет ожидания замка ~100 мс, как у `ApcuBulkheadStore` |
| | `stateTtl` | 1 день | ≥ 1 с; после него простаивающее имя забывает свой лимит; запись с идущими вызовами живёт хотя бы до конца их аренды |
| `RedisAdaptiveStore` | `keyPrefix` | `concurrency-limits:` | |
| | `stateTtl` | 1 день | ≥ 1 мс |
| `LoadSheddingMiddleware` | `retryAfterSeconds` | 1 | ≥ 0 |

### С rasuvaeff/resilience

`AdaptiveBulkhead` реализует `Rasuvaeff\Bulkhead\Bulkhead` и бросает
`BulkheadFullException`, поэтому встаёт в pipeline без изменений:

```php
$pipeline = Pipeline::for('payments-api')->bulkhead($bulkhead)->build();
```

### Сброс нагрузки в PSR-15

```php
use Rasuvaeff\ConcurrencyLimits\LoadSheddingMiddleware;

$middleware = new LoadSheddingMiddleware($bulkhead, $responseFactory, retryAfterSeconds: 2);
```

Замыкание выбирает bulkhead для каждого запроса:

```php
$middleware = new LoadSheddingMiddleware(
    static fn(ServerRequestInterface $request): Bulkhead => str_starts_with($request->getUri()->getPath(), '/export') ? $batch : $bulkhead,
    $responseFactory,
);
```

Нет слота → `503 Service Unavailable` с `Retry-After`. Как и сервлет-фильтр
Netflix, смотрит только на исключения: обработчик, вернувший ответ 5xx, — это
успешный вызов; исключения пробрасываются, а `isDrop` bulkhead решает, считать
ли их перегрузкой. Подходит любой `Bulkhead`, не только адаптивный.

### Публичный API

| Класс | Описание |
|---|---|
| `AdaptiveBulkhead` | `call()`, `withShare()`, `withContext()`, `availableSlots()`, `limit()`, `name()` |
| `WaitPolicy` | сколько и как часто вызов повторяет попытку взять слот; `pause()` |
| `LimitAlgorithm` | интерфейс: `initial(): LimitEstimate`, `update(LimitEstimate, Sample): LimitEstimate` |
| `LimitEstimate` | дробный лимит плюс собственное состояние алгоритма (baseline Vegas, среднее Gradient2); `limit()` — применяемое целое |
| `AimdLimit` | аддитивный рост, мультипликативное снижение |
| `VegasLimit` | оценка очереди относительно минимального наблюдённого времени вызова |
| `Gradient2Limit` | градиент короткого и долгого среднего времени вызова |
| `Sample` | время вызова (мкс), inflight на старте, drop |
| `SampleWindow` | сэмплы до следующего пересчёта; `aggregate()` = среднее время, пиковый inflight, любой drop |
| `WindowPolicy` | когда закрывается окно |
| `AdaptiveStore` | интерфейс: `acquire()`, `release()` (забирает закрытое окно), `publish()` (проверка версии), `limit()`, `activeCount()` |
| `InMemoryAdaptiveStore` | хранилище одного процесса |
| `ApcuAdaptiveStore` | хранилище одного хоста; `isAvailable()` |
| `RedisAdaptiveStore` | хранилище на весь кластер поверх `Redis\RedisScriptRunner` |
| `Redis\PhpRedisScriptRunner`, `Redis\PredisScriptRunner` | Lua-раннеры для ext-redis и predis |
| `AdmissionRequest` | что просят у `acquire()`: `initialLimit`, `lease`, `sharePercent`; `allowed(limit)` — сколько слотов доступно этой доле |
| `Admission` | `token` (null — отказ), применяемый `limit`, `inflight` вместе с этим вызовом, `allowed` для его доли |
| `ClosedWindow` | агрегированный сэмпл + `EstimateSnapshot`, к которому его применить |
| `EstimateSnapshot` | сохранённая оценка (null до первой публикации) + версия |
| `LimitObserver` | интерфейс: `limitChanged(name, previous, current)` |
| `LoadSheddingMiddleware` | PSR-15: 503 + `Retry-After`, когда слотов нет; принимает `Bulkhead` или замыкание, выбирающее его для запроса |

## Безопасность

- **Лимит учится только на пропущенных вызовах.** Отклонённые вызовы ничего
  не пишут, поэтому если `minLimit` не больше числа слотов, занятых долгими
  вызовами, каждый новый вызов отклоняется, и лимит не восстановится, пока эти
  слоты не освободятся или не истечёт их аренда. Держите `minLimit` выше числа
  слотов, которые остаются занятыми.
- **`InMemoryAdaptiveStore` не адаптируется под PHP-FPM**: каждый запрос
  начинает с пустого хранилища. Под FPM берите `ApcuAdaptiveStore` (на хост)
  или `RedisAdaptiveStore` (на кластер).
- **Хранилища отказывают в сторону закрытия.** Занятый замок APCu отклоняет
  вызов (а release под занятым замком теряет сэмпл; слот истечёт вместе с
  арендой). Ошибки Redis пробрасываются из `call()`. Они возможны и после того,
  как callback отработал: при освобождении слота или публикации лимита. Обёртка,
  которая в ответ на ошибку вызывает callback сама, выполнит его дважды. Если
  бросил сам callback, наружу идёт его исключение, а ошибка хранилища лежит в
  `getPrevious()`.
- **Слоты и лимит живут только в хранилище.** Если Redis перезапустился без
  сохранения на диск, переключился на реплику раньше репликации или вытеснил
  ключи, идущие вызовы забываются, и новые принимаются поверх них с начального
  лимита. С APCu то же происходит при перезапуске PHP-FPM или очистке кеша.
- **Время окна в Redis — это Redis `TIME`** (настенные часы): скачок часов на
  хосте Redis может закрыть окно раньше или позже. Время вызова всегда
  меряется в PHP через `hrtime()`.
- **Приоритет, который прислал клиент, — не приоритет.** Выбирайте долю по тому,
  что знает сервер (маршрут, проверенный клиент), а не по заголовку, который
  может прислать кто угодно.
- `name` проверяется до того, как станет ключом Redis/APCu.

## Примеры

Исполняемые скрипты — в [examples/](examples/).
Примеры должны выполняться без фатальных ошибок и соответствовать
документированному публичному API.

| Скрипт | Что показывает | Нужен сервер? |
|---|---|---|
| `basic.php` | AIMD на симулированных часах: рост без перегрузки, снижение при задержке выше таймаута, восстановление | нет |
| `overload.php` | AIMD, Vegas и Gradient2 рядом: падение ёмкости симулированной зависимости и восстановление | нет |
| `middleware.php` | `LoadSheddingMiddleware`: 200 при свободном слоте, 503 + `Retry-After`, когда слотов нет | нет |
| `priorities.php` | `withShare()` и `WaitPolicy`: фоновые вызовы отклоняют первыми, ждущий получает освободившийся слот | нет |
| `apcu.php` | Два bulkhead делят слоты и лимит через APCu, как два воркера FPM | нет (нужен `ext-apcu`) |
| `redis.php` | Общий лимит на кластер в Redis через predis; `LimitObserver` печатает каждое изменение | да |

## Разработка

PHP/Composer на хосте нет — запуск в Docker через образ `composer:2`:

```bash
docker run --rm -v "$PWD":/app -w /app composer:2 composer install
docker run --rm -v "$PWD":/app -w /app composer:2 composer build
docker run --rm -v "$PWD":/app -w /app composer:2 composer cs:fix
docker run --rm -v "$PWD":/app -w /app composer:2 composer test
docker run --rm -v "$PWD":/app -w /app composer:2 composer release-check
```

Или через Make:

```bash
make install
make build
make cs-fix
make test
make test-coverage
make integration
make mutation
make release-check
```

`make test-coverage` и `make mutation` ставят `pcov` внутри контейнера
`composer:2`: в базовом образе нет драйвера покрытия.

`make integration` гоняет `tests/Integration` против одноразового Redis и
ext-apcu/redis/pcntl. Без них набор падает, а не пропускается. `make mutation`
требует того же: Infection запускает suite `Mutation` (Unit + Integration),
потому что хранилище APCu и Redis-раннеры исполняются только против настоящих
бэкендов.

## Лицензия

[BSD-3-Clause](LICENSE.md)
