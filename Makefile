# Host-side wrappers around the ddev commands. Nothing but ddev (and Docker)
# has to be installed on the host; PHP, Composer, Node and the database all run
# inside the containers.

DDEV := ddev
SOURCE ?= ../wocheneinkauf-api-docker

.DEFAULT_GOAL := help

.PHONY: help start stop restart logs ssh test test-prepare phpstan phpmd qa coverage build release release-serve install

help: ## Show this help
	@grep -hE '^[a-z-]+:.*?## ' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}; {printf "  %-14s %s\n", $$1, $$2}'

start: ## Start the containers (http://wocheneinkauf-api.ddev.site)
	$(DDEV) start

stop: ## Stop the containers
	$(DDEV) stop

restart: ## Restart the containers
	$(DDEV) restart

logs: ## Follow the web container logs
	$(DDEV) logs -f web

ssh: ## Open a shell in the web container
	$(DDEV) ssh

install: ## Install PHP and frontend dependencies
	$(DDEV) composer install
	$(DDEV) exec npm ci --prefix web

test: ## Create the test database and run the test suite (Pest)
	$(DDEV) composer test

test-prepare: ## Create the test database
	$(DDEV) composer test:prepare

phpstan: ## Run PHPStan (level 10)
	$(DDEV) composer phpstan

phpmd: ## Run PHPMD
	$(DDEV) composer phpmd

qa: ## Run tests, PHPStan and PHPMD
	$(DDEV) composer qa


coverage: ## Map the Pest cases to the pytest functions (needs SOURCE=<python checkout>, default ../wocheneinkauf-api-docker)
	@trap 'rm -rf var/source-tests' EXIT; \
	if [ -d "$(SOURCE)/tests" ]; then \
		rm -rf var/source-tests && cp -R "$(SOURCE)/tests" var/source-tests \
			&& $(DDEV) exec php tools/test-coverage.php var/source-tests; \
	else \
		echo "$(SOURCE)/tests not found: SOURCE must point to the wocheneinkauf-api-docker checkout on the host" >&2; exit 2; \
	fi
build: ## Build the web client into app/web
	$(DDEV) exec npm run build --prefix web

release: ## Build the release for the FTP upload into var/release (docs/08-deployment.md)
	$(DDEV) exec php tools/build-release.php

release-serve: ## Serve var/release/public inside the container at http://127.0.0.1:8094
	$(DDEV) exec "php -S 127.0.0.1:8094 -t var/release/public"
