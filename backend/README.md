# Video Streaming Application

ระบบ Video Streaming ที่รองรับการอัพโหลดไฟล์ขนาดใหญ่ และแปลงเป็น HLS format

## Features

- 📹 Upload video ขนาดใหญ่ได้ถึง 5GB
- 🎬 แปลงวิดีโอเป็น HLS format อัตโนมัติ
- 📊 Progress bar แสดงสถานะการอัพโหลดและประมวลผล
- 🎥 รองรับการแสดงผลสูงสุด 2K (1440p)
- 🔄 Chunked upload สำหรับไฟล์ขนาดใหญ่
- 📝 จัดการวิดีโอ (CRUD operations)

## Tech Stack

### Backend
- Laravel 12.x
- MySQL 8.0
- Redis (Queue & Cache)
- FFmpeg
- Docker

### Frontend (จะทำในขั้นตอนถัดไป)
- Nuxt 3.x
- Tailwind CSS
- Video.js

## Project Structure

```
video-streaming-app/
├── backend/                    # Laravel application
│   ├── app/
│   │   ├── Http/
│   │   │   └── Controllers/
│   │   │       ├── VideoController.php
│   │   │       ├── UploadController.php
│   │   │       └── StreamingController.php
│   │   ├── Models/
│   │   │   ├── Video.php
│   │   │   ├── UploadSession.php
│   │   │   └── VideoChunk.php
│   │   ├── Jobs/
│   │   │   └── ProcessVideoJob.php
│   │   └── Traits/
│   │       └── ApiResponse.php
│   ├── database/
│   │   └── migrations/
│   ├── routes/
│   │   └── api.php
│   └── storage/
│       └── app/
│           └── public/
│               └── videos/
├── docker/
│   ├── nginx/
│   │   └── default.conf
│   └── php/
│       ├── Dockerfile
│       └── php.ini
├── frontend/                    # Nuxt application (ยังไม่ได้สร้าง)
├── docker-compose.yml
├── Makefile
└── README.md
```

## Installation

### Requirements
- Docker & Docker Compose
- Make (optional, สำหรับใช้ shortcuts)

### Quick Start

1. Clone repository:
```bash
git clone <repository-url>
cd video-streaming-app
```

2. Run setup:
```bash
make setup
```

หรือถ้าไม่มี Make:
```bash
docker-compose build
docker-compose up -d
docker-compose exec php composer install
docker-compose exec php cp .env.example .env
docker-compose exec php php artisan key:generate
docker-compose exec php php artisan migrate
docker-compose exec php php artisan storage:link
```

3. เข้าใช้งาน:
- API: http://localhost:8080/api
- Health Check: http://localhost:8080/api/health

## API Endpoints

### Video Management
| Method | Endpoint | Description |
|--------|----------|-------------|
| GET | `/api/videos` | ดูรายการวิดีโอทั้งหมด |
| GET | `/api/videos/{id}` | ดูข้อมูลวิดีโอ |
| POST | `/api/videos` | สร้างวิดีโอใหม่ |
| PUT | `/api/videos/{id}` | แก้ไขข้อมูลวิดีโอ |
| DELETE | `/api/videos/{id}` | ลบวิดีโอ |
| GET | `/api/videos/{id}/status` | ดูสถานะการประมวลผล |

### Upload (จะทำในขั้นตอนถัดไป)
| Method | Endpoint | Description |
|--------|----------|-------------|
| POST | `/api/upload/init` | เริ่ม upload session |
| POST | `/api/upload/chunk` | อัพโหลด chunk |
| POST | `/api/upload/complete` | เสร็จสิ้นการอัพโหลด |
| GET | `/api/upload/progress/{sessionId}` | ดู progress |

### Streaming (จะทำในขั้นตอนถัดไป)
| Method | Endpoint | Description |
|--------|----------|-------------|
| GET | `/api/stream/{videoId}/master.m3u8` | HLS master playlist |
| GET | `/api/stream/{videoId}/{quality}/playlist.m3u8` | Quality playlist |
| GET | `/api/stream/{videoId}/{quality}/{segment}` | Video segment |

## Commands

```bash
# Docker commands
make up         # Start containers
make down       # Stop containers
make restart    # Restart containers
make logs       # View logs

# Database commands
make migrate    # Run migrations
make fresh      # Fresh migrate
make seed       # Run seeders

# Access containers
make php        # Access PHP shell
make mysql      # Access MySQL CLI

# Cache & Queue
make clear      # Clear all caches
make queue      # Run queue worker
```

## Environment Variables

สำคัญ! ตรวจสอบค่าเหล่านี้ใน `.env`:

```env
DB_CONNECTION=mysql
DB_HOST=mysql
DB_PORT=3306
DB_DATABASE=video_streaming
DB_USERNAME=video_user
DB_PASSWORD=video_password

REDIS_HOST=redis
REDIS_PASSWORD=null
REDIS_PORT=6379

QUEUE_CONNECTION=redis
FILESYSTEM_DISK=public
```

## Testing API

### สร้างวิดีโอใหม่
```bash
curl -X POST http://localhost:8080/api/videos \
  -H "Content-Type: application/json" \
  -d '{
    "title": "Test Video",
    "description": "This is a test video"
  }'
```

### ดูรายการวิดีโอ
```bash
curl http://localhost:8080/api/videos
```

### ดูวิดีโอตาม ID
```bash
curl http://localhost:8080/api/videos/1
```

### แก้ไขวิดีโอ
```bash
curl -X PUT http://localhost:8080/api/videos/1 \
  -H "Content-Type: application/json" \
  -d '{
    "title": "Updated Video Title",
    "description": "Updated description"
  }'
```

### ลบวิดีโอ
```bash
curl -X DELETE http://localhost:8080/api/videos/1
```

## Troubleshooting

### Permission Issues
```bash
docker-compose exec php chmod -R 777 storage bootstrap/cache
```

### Database Connection Error
```bash
# Check MySQL is running
docker-compose ps

# Check logs
docker-compose logs mysql
```

### Queue Not Processing
```bash
# Restart queue worker
docker-compose restart queue-worker

# Check queue logs
docker-compose logs queue-worker
```

## Next Steps

1. ✅ Setup Docker environment
2. ✅ Create Laravel project structure
3. ✅ Setup database & models
4. ✅ Create Video Management APIs
5. ⏳ Create Upload System (Chunked upload)
6. ⏳ Implement FFmpeg video processing
7. ⏳ Create Streaming APIs
8. ⏳ Setup Nuxt frontend
9. ⏳ Create video player component
10. ⏳ Implement upload UI with progress

## License

MIT