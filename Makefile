# Host-side wrappers around the ddev commands. Nothing but ddev (and Docker)
# has to be installed on the host; PHP, Composer, Node and the database all run
# inside the containers.

DDEV := ddev
SOURCE ?= ../wocheneinkauf-api-docker
# The staging project (deploy/stage/config.yaml) serves var/release with Apache and php-fpm.
STAGE_DIR ?= var/stage
STAGE_PROJECT = wocheneinkauf-api-stage
STAGE_URL = https://$(STAGE_PROJECT).ddev.site
E2E_URL ?= $(STAGE_URL)
E2E_WRITE_LIMIT ?=
E2E_FILTER ?= ## optional --filter for the workflow tests (for example parallel)

.DEFAULT_GOAL := help

.PHONY: help start stop restart logs ssh test test-prepare phpstan phpmd qa coverage build release release-stage release-unstage install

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

test-e2e: ## Workflow tests over HTTP against a running server (E2E_URL, default: the staging project)
	@token=$$(sed -n 's/^WOCHENEINKAUF_SETUP_TOKEN=//p' deploy/.env.production.local | sed -E "s/^(['\"])(.*)\1$$/\2/"); \
	$(DDEV) exec "WOCHENEINKAUF_E2E_URL='$(E2E_URL)' WOCHENEINKAUF_E2E_TOKEN='$$token' WOCHENEINKAUF_E2E_WRITE_LIMIT='$(E2E_WRITE_LIMIT)' vendor/bin/pest --group e2e$(if $(E2E_FILTER), --filter '$(E2E_FILTER)',)"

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

release-stage: release ## Serve var/release with Apache and php-fpm in the staging project and run the first setup (https://wocheneinkauf-api-stage.ddev.site)
	@mkdir -p $(STAGE_DIR)/.ddev
	@if command -v rsync >/dev/null 2>&1; then rsync -a --delete var/release/ $(STAGE_DIR)/app/; \
	else rm -rf $(STAGE_DIR)/app && cp -a var/release $(STAGE_DIR)/app; fi
	cp deploy/stage/config.yaml $(STAGE_DIR)/.ddev/config.yaml
# ddev asks whether to use the nested project in var/stage until it is registered, so the answer is piped in.
	cd $(STAGE_DIR) && echo y | $(DDEV) start
	@$(DDEV) describe $(STAGE_PROJECT) >/dev/null 2>&1 || { echo "ddev did not start $(STAGE_PROJECT) in $(STAGE_DIR), see the output above." >&2; exit 1; }
	@for i in $$(seq 1 30); do $(DDEV) exec -p $(STAGE_PROJECT) -s db mysqladmin ping -uroot -proot --silent >/dev/null 2>&1 && break; \
		[ "$$i" -lt 30 ] || { echo "The database of $(STAGE_PROJECT) did not answer." >&2; exit 1; }; sleep 2; done
	$(DDEV) exec -p $(STAGE_PROJECT) -s db 'MYSQL_PWD=root mysql -uroot -e "DROP DATABASE IF EXISTS db; CREATE DATABASE db CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;"'
# ddev start restarts Apache and php-fpm of a running project a few seconds after it reports ready,
# so wait for an answer from PHP (the router answers 502 meanwhile).
	@for i in $$(seq 1 60); do \
		case $$(curl -s --max-time 10 $(STAGE_URL)/healthz 2>/dev/null) in *'"detail"'*) break;; esac; sleep 1; \
	done; [ "$$i" -lt 60 ] || { echo "$(STAGE_URL)/healthz did not answer from PHP within 60s." >&2; exit 1; }
	@token=$$(sed -n 's/^WOCHENEINKAUF_SETUP_TOKEN=//p' deploy/.env.production.local | sed -E "s/^(['\"])(.*)\1$$/\2/"); \
	[ -n "$$token" ] || { echo "WOCHENEINKAUF_SETUP_TOKEN is empty in deploy/.env.production.local, so setup/migrate is disabled." >&2; exit 1; }; \
	expect() { \
		want=$$1; label=$$2; shift 2; \
		got=$$(curl -s --max-time 120 -o /dev/null -w '%{http_code}' "$$@"); \
		echo "  $$label -> $$got ($$( [ "$$got" = "$$want" ] && echo ok || echo "expected $$want" ))"; \
		[ "$$got" = "$$want" ]; \
	}; \
	echo "Checking $(STAGE_URL):" && \
	expect 503 "curl $(STAGE_URL)/healthz" $(STAGE_URL)/healthz && \
	printf '{"token":"%s"}' "$$token" | expect 200 "printf '{\"token\": \"<WOCHENEINKAUF_SETUP_TOKEN>\"}' | curl -X POST -H 'Content-Type: application/json' -d @- $(STAGE_URL)/setup/migrate" \
		-X POST -H 'Content-Type: application/json' -d @- $(STAGE_URL)/setup/migrate && \
	expect 200 "curl $(STAGE_URL)/healthz   (after the setup)" $(STAGE_URL)/healthz
	@$(DDEV) exec -p $(STAGE_PROJECT) 'v=$$(php -r "echo PHP_MAJOR_VERSION, \".\", PHP_MINOR_VERSION;"); \
	apache2 -v | sed -n "s/^Server version: //p"; \
	grep -hE "^\s*pm\.max_children " /etc/php/$$v/fpm/pool.d/www.conf; \
	php-fpm$$v -i | grep -E "^(upload_max_filesize|post_max_size|max_execution_time) " | sed -E "s/^(\S+) => (\S+).*$$/\1 = \2/"; \
	grep -hE "^\s*Timeout " /etc/apache2/apache2.conf' | sed 's/^/  /'
	@echo "Stage: $(STAGE_URL)   (stop it with: make release-unstage)"

release-unstage: ## Stop the staging project and remove its containers
	-$(DDEV) stop $(STAGE_PROJECT)
