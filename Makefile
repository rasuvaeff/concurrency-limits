# Persistent COMPOSER_HOME: without it the cache lives in the container's /tmp
# and dies with the container, so every install re-downloads all dist archives
# (~18s vs ~2.5s warm for a full package). Plain dist cache, no hardlinks —
# no same-filesystem constraints on the mount. The directory is created here:
# a missing bind-mount source is created by the Docker daemon, owned by root.
# `$(shell)` keeps DOCKER a single command that composes in any recipe.
DOCKER := $(shell mkdir -p "$(HOME)/.composer-docker")docker run --rm -v "$(PWD)":/app -w /app -v "$(HOME)/.composer-docker":/composer-home -e COMPOSER_HOME=/composer-home composer:2
DOCKER_HOST := docker run --rm --network host -v "$(PWD)":/app -w /app
# Integration and mutation need a Redis and ext-apcu/redis/pcntl (the Mutation suite runs
# tests/Integration too). WITH_REDIS starts a throwaway Redis and removes it when the recipe
# line ends; the PHP container joins its network namespace, so no host port is taken.
DOCKER_IT := docker run --rm --network container:concurrency-limits-redis -v "$(PWD)":/app -w /app -v "$(HOME)/.composer-docker":/composer-home -e COMPOSER_HOME=/composer-home -e REDIS_HOST=127.0.0.1 -e REDIS_PORT=6379 composer:2
WITH_REDIS := docker rm -f concurrency-limits-redis >/dev/null 2>&1; docker run -d --rm --name concurrency-limits-redis redis:7-alpine >/dev/null && trap 'docker rm -f concurrency-limits-redis >/dev/null' EXIT && sleep 1 &&
IT_BOOTSTRAP := apk add --no-cache $$PHPIZE_DEPS >/dev/null && pecl install pcov apcu redis >/dev/null && docker-php-ext-enable pcov apcu redis && docker-php-ext-install pcntl >/dev/null && echo apc.enable_cli=1 > /usr/local/etc/php/conf.d/zz-apcu-cli.ini
PCOV_BOOTSTRAP := apk add --no-cache $$PHPIZE_DEPS >/dev/null && pecl install pcov >/dev/null && docker-php-ext-enable pcov

.PHONY: bench build cs cs-fix psalm test mutation integration rector rector-fix install normalize require-checker \
       test-coverage test-coverage-ci update-deps release-check bc-check audit-package help

install:
	$(DOCKER) composer install --no-interaction --no-progress --prefer-dist

bench:
	$(DOCKER) composer bench

build:
	$(DOCKER) composer build

cs:
	$(DOCKER) composer cs

cs-fix:
	$(DOCKER) composer cs:fix

psalm:
	$(DOCKER) composer psalm

test:
	$(DOCKER) composer test

test-coverage:
	$(DOCKER) sh -lc '$(PCOV_BOOTSTRAP) && composer test:coverage'

test-coverage-ci:
	$(DOCKER) sh -lc '$(PCOV_BOOTSTRAP) && composer test:coverage:ci'

mutation:
	$(WITH_REDIS) $(DOCKER_IT) sh -lc '$(IT_BOOTSTRAP) && composer mutation'

integration:
	$(WITH_REDIS) $(DOCKER_IT) sh -lc '$(IT_BOOTSTRAP) && vendor/bin/testo --suite=Integration'

rector:
	$(DOCKER) composer rector

rector-fix:
	$(DOCKER) composer rector:fix

normalize:
	$(DOCKER) sh -c 'git config --global --add safe.directory /app && composer normalize'

require-checker:
	$(DOCKER) composer require-checker

update-deps:
	$(DOCKER) sh -c 'git config --global --add safe.directory /app && composer update -q && composer normalize'

# composer's release-check chain ends in bc-check, which shells out to git —
# without safe.directory the container's git refuses the bind-mounted repo
# ("dubious ownership") and the whole target dies with exit 128
release-check:
	$(DOCKER) sh -c 'git config --global --add safe.directory "*" && composer release-check'
	$(MAKE) mutation

bc-check:
	$(DOCKER) sh -c 'git config --global --add safe.directory "*" || exit 1; \
	  LATEST=$$(git describe --tags --abbrev=0 2>/dev/null || true); \
	  if [ -n "$$LATEST" ]; then \
	    composer bc-check -- --from=$$LATEST; \
	  else \
	    echo "No previous tag - skipping BC check"; \
	  fi'

help:
	@echo "Usage: make <target>"
	@echo ""
	@echo "Targets:"
	@echo "  install          composer install"
	@echo "  bench            run benchmarks (Benchmarks suite)"
	@echo "  build            full gate (validate + normalize + cs + psalm + test)"
	@echo "  cs               check code style (dry-run)"
	@echo "  cs-fix           fix code style"
	@echo "  psalm            static analysis"
	@echo "  test             run testo (Unit suite)"
	@echo "  test-coverage    run testo with coverage"
	@echo "  test-coverage-ci run testo coverage for CI artifacts"
	@echo "  mutation         mutation testing"
	@echo "  rector           check rector (dry-run)"
	@echo "  rector-fix       apply rector fixes"
	@echo "  normalize        normalize composer.json"
	@echo "  require-checker  check composer dependencies"
	@echo "  update-deps      composer update + normalize"
	@echo "  bc-check         check backward compatibility against latest tag"
	@echo "  release-check    build + rector + bc-check + mutation"

audit-package:
	@if [ -f ../bin/package-audit ]; then bash ../bin/package-audit "$(CURDIR)"; else echo "package-audit: available only inside the monorepo"; fi
