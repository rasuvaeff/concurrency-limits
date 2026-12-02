# Examples

Runnable scripts demonstrating `rasuvaeff/concurrency-limits`.

```bash
composer install
php examples/basic.php
```

| Script | Shows | Needs server? |
|---|---|---|
| `basic.php` | AIMD limit under a simulated clock: grows while healthy, shrinks when latency passes the timeout, grows back after recovery | no |
