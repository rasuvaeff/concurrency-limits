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

> **Статус: 0.x, в разработке.** Готовы AIMD, Vegas, Gradient2 и хранилище
> состояния в памяти; в планах хранилища состояния на APCu/Redis и PSR-15
> middleware для сброса нагрузки. До 1.0 API может меняться в минорных релизах.

## Требования

- PHP 8.3+
- [`rasuvaeff/bulkhead`](https://github.com/rasuvaeff/bulkhead) ^1.4 — учёт слотов между процессами
- [`rasuvaeff/duration`](https://github.com/rasuvaeff/duration) ^1.1

## Установка

```bash
composer require rasuvaeff/concurrency-limits
```

## Использование

```php
use Rasuvaeff\Bulkhead\InMemoryBulkheadStore;
use Rasuvaeff\ConcurrencyLimits\AdaptiveBulkhead;
use Rasuvaeff\ConcurrencyLimits\AimdLimit;
use Rasuvaeff\ConcurrencyLimits\InMemoryLimitStateStore;
use Rasuvaeff\Duration\Duration;

// Долгоживущий воркер (RoadRunner, Swoole) или CLI-консьюмер: состояние в памяти
// переживает вызовы. Под PHP-FPM оно сбрасывалось бы в каждом запросе —
// межпроцессное хранилище состояния в планах (см. «Безопасность»).
$bulkhead = new AdaptiveBulkhead(
    name: 'payments-api',
    algorithm: new AimdLimit(timeout: Duration::millis(300)),
    slots: new InMemoryBulkheadStore(),
    states: new InMemoryLimitStateStore(),
    lease: Duration::seconds(30),
    isDrop: static fn(\Throwable $e): bool => $e instanceof TimeoutException,
);

$result = $bulkhead->call(static fn() => $client->charge($order));
```

Каждый вызов читает текущий лимит, берёт слот в его пределах (сразу отказ, без
ожидания) и записывает сэмпл. Когда окно закрывается, алгоритм сдвигает лимит:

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
| | `clock` | `hrtime()` | монотонные микросекунды; в тестах подставить свои |

### С rasuvaeff/resilience

`AdaptiveBulkhead` реализует `Rasuvaeff\Bulkhead\Bulkhead` и бросает
`BulkheadFullException`, поэтому встаёт в pipeline без изменений:

```php
$pipeline = Pipeline::for('payments-api')->bulkhead($bulkhead)->build();
```

### Публичный API

| Класс | Описание |
|---|---|
| `AdaptiveBulkhead` | `call()`, `availableSlots()`, `limit()`, `name()` |
| `LimitAlgorithm` | интерфейс: `initial(): LimitEstimate`, `update(LimitEstimate, Sample): LimitEstimate` |
| `LimitEstimate` | дробный лимит плюс собственное состояние алгоритма (baseline Vegas, среднее Gradient2); `limit()` — применяемое целое |
| `AimdLimit` | аддитивный рост, мультипликативное снижение |
| `VegasLimit` | оценка очереди относительно минимального наблюдённого времени вызова |
| `Gradient2Limit` | градиент короткого и долгого среднего времени вызова |
| `Sample` | время вызова (мкс), inflight на старте, drop |
| `SampleWindow` | сэмплы до следующего пересчёта; `aggregate()` = среднее время, пиковый inflight, любой drop |
| `WindowPolicy` | когда закрывается окно |
| `LimitState` | текущая оценка + окно; `limit()` |
| `LimitStateStore` | интерфейс: `get()`, атомарный `update()` |
| `InMemoryLimitStateStore` | хранилище одного процесса |

## Безопасность

- **Лимит учится только на пропущенных вызовах.** Отклонённые вызовы ничего
  не пишут, поэтому если `minLimit` не больше числа слотов, занятых долгими
  вызовами, каждый новый вызов отклоняется, и лимит не восстановится, пока эти
  слоты не освободятся или не истечёт их аренда. Держите `minLimit` выше числа
  слотов, которые остаются занятыми.
- **`InMemoryLimitStateStore` не адаптируется под PHP-FPM**: каждый запрос
  начинает с пустого хранилища. Он для тестов, CLI и долгоживущих воркеров
  (RoadRunner, Swoole); межпроцессное хранилище состояния в планах.
- `name` проверяется до того, как станет ключом Redis/APCu.

## Примеры

Исполняемые скрипты — в [examples/](examples/).
Примеры должны выполняться без фатальных ошибок и соответствовать
документированному публичному API.

| Скрипт | Что показывает | Нужен сервер? |
|---|---|---|
| `basic.php` | AIMD на симулированных часах: рост без перегрузки, снижение при задержке выше таймаута, восстановление | нет |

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
make mutation
make release-check
```

`make test-coverage` и `make mutation` ставят `pcov` внутри контейнера
`composer:2`: в базовом образе нет драйвера покрытия.

## Лицензия

[BSD-3-Clause](LICENSE.md)
