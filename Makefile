# —— Inspired by ———————————————————————————————————————————————————————————————
# http://fabien.potencier.org/symfony4-best-practices.html
# https://speakerdeck.com/mykiwi/outils-pour-ameliorer-la-vie-des-developpeurs-symfony?slide=47
# https://blog.theodo.fr/2018/05/why-you-need-a-makefile-on-your-project/
# https://www.strangebuzz.com/fr/snippets/le-makefile-parfait-pour-symfony
# Setup ————————————————————————————————————————————————————————————————————————

# Executables
EXEC_PHP      = php
COMPOSER      = composer

# Alias
SYMFONY       = $(EXEC_PHP) bin/console

# Executables: vendors
PHPUNIT       = ./vendor/bin/phpunit

# Executables: local only
DOCKER        = docker
# .env.local (réglages du poste, ex. BASE_IMAGE) est prioritaire sur .env
DOCKER_COMP   = docker compose --env-file .env $(if $(wildcard .env.local),--env-file .env.local)
DOCKER_PROD   = docker compose -f docker-compose.prod.yml --env-file calipso.env

# Misc
.DEFAULT_GOAL = help
.PHONY        : help install install-prod sf cc warmup fix-perms assets purge commands db-init sync-codes test test-all build-base up up-db down logs sh up-prod

## —— 🖨️ The CALIPSO Symfony Makefile 🖨️ ———————————————————————————————————
help: ## Outputs this help screen
	@grep -E '(^[a-zA-Z0-9_-]+:.*?##.*$$)|(^##)' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}{printf "\033[32m%-30s\033[0m %s\n", $$1, $$2}' | sed -e 's/\[32m##/[33m/'

## —— Composer 🧙‍♂️ ————————————————————————————————————————————————————————————
install: composer.lock ## Install vendors according to the current composer.lock file
	@$(COMPOSER) install --no-interaction --no-progress --prefer-dist --optimize-autoloader

install-prod: composer.lock ## Install vendors without dev tools, compile .env and warm up the cache (Dockerfile)
	@$(COMPOSER) install --no-dev --no-scripts --no-interaction --no-progress --prefer-dist --classmap-authoritative
	@$(COMPOSER) dump-env prod
	@$(SYMFONY) assets:install public/ --env=prod
	@$(SYMFONY) cache:warmup --env=prod

## —— Symfony 🎵 ———————————————————————————————————————————————————————————————
sf: ## List all Symfony commands
	@$(SYMFONY)

cc: ## Clear the cache. DID YOU CLEAR YOUR CACHE????
	@$(SYMFONY) c:c

warmup: ## Warmup the cache
	@$(SYMFONY) cache:warmup

fix-perms: ## Fix permissions of all var files
	@chmod -R 777 var/*

assets: purge ## Install the assets with symlinks in the public folder
	@$(SYMFONY) assets:install public/  # Don't use "--symlink --relative" with a Docker env

purge: ## Purge cache and logs
	@rm -rf var/cache/* var/log/*

## —— Project 🖨️ ———————————————————————————————————————————————————————————————
commands: ## Display the Calipso commands
	@$(SYMFONY) list calipso

db-init: ## Create the back-office tables (safe if they already exist)
	@$(SYMFONY) calipso:db:init --no-interaction

sync-codes: ## Fetch the catalogue codes from EasyVista
	@$(SYMFONY) calipso:catalogue:sync-codes

## —— Tests ✅ —————————————————————————————————————————————————————————————————
test: ## Run tests with optional filter (make test filter=PortalTest)
	@$(eval filter ?= '.')
	@$(PHPUNIT) --filter=$(filter) --stop-on-failure

test-all: ## Run all tests
	@$(PHPUNIT)

## —— Docker 🐳 ————————————————————————————————————————————————————————————————
build-base: ## Build a public equivalent of the php84 base image (outside the department network)
	@$(DOCKER) build -f docker/base/Dockerfile -t local/calipso-php84 .

up: ## Build and start the application (development)
	@$(DOCKER_COMP) up -d --build

up-db: ## Start the database only (PHP running on the host)
	@$(DOCKER_COMP) up -d database

down: ## Stop the application (data is kept)
	@$(DOCKER_COMP) down

logs: ## Follow the application logs
	@$(DOCKER_COMP) logs -f init app

sh: ## Open a shell in the application container
	@$(DOCKER_COMP) exec app bash

up-prod: ## Build and start the production stack (calipso.env)
	@$(DOCKER_PROD) up -d --build
