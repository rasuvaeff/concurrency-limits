# Examples

Runnable scripts demonstrating `rasuvaeff/concurrency-limits`.

```bash
composer install
php examples/basic.php
```

| Script | Shows | Needs server? |
|---|---|---|
| `basic.php` | AIMD limit under a simulated clock: grows while healthy, shrinks when latency passes the timeout, grows back after recovery | no |
| `overload.php` | AIMD, Vegas and Gradient2 side by side through a capacity drop and recovery of a simulated downstream | no |
| `middleware.php` | `LoadSheddingMiddleware`: 200 with a free slot, 503 + `Retry-After` when full | no |
| `priorities.php` | `withShare()` and `WaitPolicy`: batch calls are shed first, a waiting call gets a freed slot | no |
| `apcu.php` | Two bulkheads sharing slots and the limit through APCu, as two FPM workers would | no (needs `ext-apcu`) |
| `redis.php` | Cluster-wide limit in Redis via predis; `LimitObserver` prints each change | yes |

`redis.php` self-skips unless `REDIS_HOST` is set; `apcu.php` self-skips unless
`ext-apcu` is loaded with `apc.enable_cli=1`:

```bash
REDIS_HOST=127.0.0.1 REDIS_PORT=6379 php examples/redis.php
php -d apc.enable_cli=1 examples/apcu.php
```
