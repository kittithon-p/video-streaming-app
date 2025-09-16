# Video Streaming App - Makefile

.PHONY: help
help:
	@echo "Video Streaming App - Available Commands:"
	@echo "  make setup          - Initial setup (build, install Laravel, migrations)"
	@echo "  make up             - Start all containers"
	@echo "  make down           - Stop all containers"
	@echo "  make restart        - Restart all containers"
	@echo "  make logs           - Show logs from all containers"
	@echo "  make php-logs       - Show PHP container logs"
	@echo "  make nginx-logs     - Show Nginx container logs"
	@echo "  make mysql          - Access MySQL CLI"
	@echo "  make php            - Access PHP container shell"
	@echo "  make migrate        - Run database migrations"
	@echo "  make fresh          - Fresh migrate (drop all tables and re-run)"
	@echo "  make seed           - Run database seeders"
	@echo "  make test           - Run tests"
	@echo "  make clear          - Clear all caches"
	@echo "  make queue          - Monitor queue jobs"
	@echo "  make storage-link   - Create storage symlink"

.PHONY: setup
setup:
	@echo "Setting up Video Streaming App..."
	docker-compose build
	docker-compose up -d
	@echo "Waiting for MySQL to be ready..."
	sleep 15
	docker-compose exec php composer install
	docker-compose exec php cp .env.example .env
	docker-compose exec php php artisan key:generate
	make env-setup
	make migrate
	make storage-link
	@echo "Setup complete! App is running at http://localhost:8080"

.PHONY: env-setup
env-setup:
	docker-compose exec php sed -i 's/DB_CONNECTION=sqlite/DB_CONNECTION=mysql/g' .env
	docker-compose exec php sed -i 's/# DB_HOST/DB_HOST/g' .env
	docker-compose exec php sed -i 's/DB_HOST=127.0.0.1/DB_HOST=mysql/g' .env
	docker-compose exec php sed -i 's/# DB_PORT/DB_PORT/g' .env
	docker-compose exec php sed -i 's/# DB_DATABASE/DB_DATABASE/g' .env
	docker-compose exec php sed -i 's/DB_DATABASE=laravel/DB_DATABASE=video_streaming/g' .env
	docker-compose exec php sed -i 's/# DB_USERNAME/DB_USERNAME/g' .env
	docker-compose exec php sed -i 's/DB_USERNAME=root/DB_USERNAME=video_user/g' .env
	docker-compose exec php sed -i 's/# DB_PASSWORD/DB_PASSWORD/g' .env
	docker-compose exec php sed -i 's/DB_PASSWORD=/DB_PASSWORD=video_password/g' .env
	@echo "" >> backend/.env
	@echo "REDIS_HOST=redis" >> backend/.env
	@echo "REDIS_PASSWORD=null" >> backend/.env
	@echo "REDIS_PORT=6379" >> backend/.env
	@echo "" >> backend/.env
	@echo "QUEUE_CONNECTION=redis" >> backend/.env
	@echo "FILESYSTEM_DISK=public" >> backend/.env

.PHONY: up
up:
	docker-compose up -d

.PHONY: down
down:
	docker-compose down

.PHONY: restart
restart:
	docker-compose restart

.PHONY: logs
logs:
	docker-compose logs -f

.PHONY: php-logs
php-logs:
	docker-compose logs -f php

.PHONY: nginx-logs
nginx-logs:
	docker-compose logs -f nginx

.PHONY: mysql
mysql:
	docker-compose exec mysql mysql -u video_user -pvideo_password video_streaming

.PHONY: php
php:
	docker-compose exec php bash

.PHONY: migrate
migrate:
	docker-compose exec php php artisan migrate

.PHONY: fresh
fresh:
	docker-compose exec php php artisan migrate:fresh

.PHONY: seed
seed:
	docker-compose exec php php artisan db:seed

.PHONY: test
test:
	docker-compose exec php php artisan test

.PHONY: clear
clear:
	docker-compose exec php php artisan cache:clear
	docker-compose exec php php artisan config:clear
	docker-compose exec php php artisan route:clear
	docker-compose exec php php artisan view:clear

.PHONY: queue
queue:
	docker-compose exec php php artisan queue:listen --timeout=3600

.PHONY: storage-link
storage-link:
	docker-compose exec php php artisan storage:link

# Laravel Artisan Commands
.PHONY: make-model
make-model:
	@read -p "Enter model name: " name; \
	docker-compose exec php php artisan make:model $name

.PHONY: make-controller
make-controller:
	@read -p "Enter controller name: " name; \
	docker-compose exec php php artisan make:controller $name --api

.PHONY: make-migration
make-migration:
	@read -p "Enter migration name: " name; \
	docker-compose exec php php artisan make:migration $name

.PHONY: make-job
make-job:
	@read -p "Enter job name: " name; \
	docker-compose exec php php artisan make:job $name

.PHONY: make-trait
make-trait:
	@read -p "Enter trait name: " name; \
	docker-compose exec php mkdir -p app/Traits && \
	docker-compose exec php touch app/Traits/$name.php

.PHONY: make-service
make-service:
	@read -p "Enter service name: " name; \
	docker-compose exec php mkdir -p app/Services && \
	docker-compose exec php touch app/Services/$name.php

.PHONY: tinker
tinker:
	docker-compose exec php php artisan tinker

.PHONY: route-list
route-list:
	docker-compose exec php php artisan route:list

.PHONY: optimize
optimize:
	docker-compose exec php php artisan optimize

.PHONY: composer-install
composer-install:
	docker-compose exec php composer install

.PHONY: composer-update
composer-update:
	docker-compose exec php composer update