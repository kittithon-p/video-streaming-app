#!/bin/bash

echo "🚀 Video Streaming App - Complete Setup"
echo "======================================="

# Step 1: Create directory structure
echo ""
echo "📁 Step 1: Creating directory structure..."
mkdir -p video-streaming-app
cd video-streaming-app
mkdir -p docker/nginx
mkdir -p docker/php
mkdir -p backend

# Step 2: Start Docker
echo ""
echo "🐳 Step 2: Starting Docker containers..."
docker-compose up -d

# Wait for MySQL
echo "⏳ Waiting for MySQL to be ready..."
sleep 15

# Step 3: Install Laravel
echo ""
echo "📦 Step 3: Installing Laravel..."
docker-compose exec php composer create-project laravel/laravel . "12.*" --prefer-dist

# Step 4: Install packages
echo ""
echo "📚 Step 4: Installing additional packages..."
docker-compose exec php composer require predis/predis
docker-compose exec php composer require pbmedia/laravel-ffmpeg
docker-compose exec php composer require intervention/image

# Step 5: Configure .env
echo ""
echo "⚙️ Step 5: Configuring .env file..."
docker-compose exec php cp .env.example .env
docker-compose exec php sed -i 's/DB_CONNECTION=sqlite/DB_CONNECTION=mysql/g' .env
docker-compose exec php sed -i 's/DB_HOST=127.0.0.1/DB_HOST=mysql/g' .env
docker-compose exec php sed -i 's/DB_DATABASE=laravel/DB_DATABASE=video_streaming/g' .env
docker-compose exec php sed -i 's/DB_USERNAME=root/DB_USERNAME=video_user/g' .env
docker-compose exec php sed -i 's/DB_PASSWORD=/DB_PASSWORD=video_password/g' .env

# Add Redis config
echo "" >> backend/.env
echo "REDIS_HOST=redis" >> backend/.env
echo "REDIS_PASSWORD=null" >> backend/.env
echo "REDIS_PORT=6379" >> backend/.env
echo "QUEUE_CONNECTION=redis" >> backend/.env
echo "FILESYSTEM_DISK=public" >> backend/.env

# Generate key
docker-compose exec php php artisan key:generate

# Step 6: Create Laravel files using artisan
echo ""
echo "🎨 Step 6: Creating Laravel files..."

# Create Models
docker-compose exec php php artisan make:model Video
docker-compose exec php php artisan make:model UploadSession
docker-compose exec php php artisan make:model VideoChunk

# Create Migrations - ใช้ชื่อที่ชัดเจน
docker-compose exec php php artisan make:migration create_videos_table
docker-compose exec php php artisan make:migration create_upload_sessions_table
docker-compose exec php php artisan make:migration create_video_chunks_table

# Create Controllers
docker-compose exec php php artisan make:controller VideoController --api
docker-compose exec php php artisan make:controller UploadController --api
docker-compose exec php php artisan make:controller StreamingController

# Create Traits directory
docker-compose exec php mkdir -p app/Traits

# Step 7: Copy code to files
echo ""
echo "📝 Step 7: Note - You need to manually copy the code from artifacts to these files:"
echo ""
echo "Models:"
echo "  - backend/app/Models/Video.php"
echo "  - backend/app/Models/UploadSession.php"
echo "  - backend/app/Models/VideoChunk.php"
echo ""
echo "Controllers:"
echo "  - backend/app/Http/Controllers/VideoController.php"
echo ""
echo "Migrations:"
echo "  - backend/database/migrations/*_create_videos_table.php"
echo "  - backend/database/migrations/*_create_upload_sessions_table.php"
echo "  - backend/database/migrations/*_create_video_chunks_table.php"
echo ""
echo "Other files:"
echo "  - backend/app/Traits/ApiResponse.php (create manually)"
echo "  - backend/routes/api.php"

# Step 8: Create storage directories
echo ""
echo "📁 Step 8: Creating storage directories..."
docker-compose exec php mkdir -p storage/app/public/videos
docker-compose exec php mkdir -p storage/app/public/thumbnails
docker-compose exec php mkdir -p storage/app/temp/chunks
docker-compose exec php mkdir -p storage/app/temp/processing

# Step 9: Set permissions
echo ""
echo "🔐 Step 9: Setting permissions..."
docker-compose exec php chmod -R 777 storage
docker-compose exec php chmod -R 777 bootstrap/cache

# Step 10: Run migrations
echo ""
echo "🗄️ Step 10: Running migrations..."
docker-compose exec php php artisan migrate

# Step 11: Create storage link
echo ""
echo "🔗 Step 11: Creating storage link..."
docker-compose exec php php artisan storage:link

echo ""
echo "✅ Setup completed!"
echo ""
echo "📌 Important URLs:"
echo "  - API: http://localhost:8080/api"
echo "  - Health Check: http://localhost:8080/api/health"
echo ""
echo "📋 Available Make commands:"
echo "  make up              - Start containers"
echo "  make down            - Stop containers"
echo "  make logs            - View logs"
echo "  make php             - Access PHP shell"
echo "  make mysql           - Access MySQL"
echo "  make migrate         - Run migrations"
echo "  make make-model      - Create a new model"
echo "  make make-controller - Create a new controller"
echo "  make make-migration  - Create a new migration"
echo ""
echo "🎯 Next: Copy the code from artifacts to the created files, then test the API!"