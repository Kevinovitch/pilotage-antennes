.PHONY: start stop test fixtures docs

# APP_ENV=test overrides the container's APP_ENV=dev; --env=test keeps
# every console command, starting with database:drop, off the dev database
TEST_EXEC = docker compose exec -T -e APP_ENV=test app

start:
	docker compose up -d --wait

stop:
	docker compose down

test:
	$(TEST_EXEC) php bin/console doctrine:database:drop --force --if-exists --env=test
	$(TEST_EXEC) php bin/console doctrine:database:create --env=test
	$(TEST_EXEC) php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration --env=test
	@$(TEST_EXEC) php bin/console nelmio:apidoc:dump --format=json --env=test | diff -u docs/openapi.json - \
		|| (echo "docs/openapi.json differs from the generated specification: run make docs" && exit 1)
	$(TEST_EXEC) php bin/phpunit
	$(TEST_EXEC) php bin/console cache:warmup --env=test
	$(TEST_EXEC) vendor/bin/phpstan analyse --no-progress
	$(TEST_EXEC) vendor/bin/php-cs-fixer check --diff --show-progress=none

# --env=dev keeps the purge of doctrine:fixtures:load on the development database
fixtures:
	docker compose exec -T app php bin/console doctrine:fixtures:load --no-interaction --env=dev

docs:
	docker compose exec -T app php bin/console nelmio:apidoc:dump --format=json > docs/openapi.json
