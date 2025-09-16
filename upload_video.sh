#!/usr/bin/env bash
# upload_video.sh
# ใช้อัปโหลดวิดีโอแบบ chunked จากโฟลเดอร์ที่มี chunk_*.bin + md5sums.txt + manifest.json
# ต้องมี: curl, jq

set -euo pipefail

if [ $# -lt 1 ] || [ $# -gt 3 ]; then
  echo "Usage: API_BASE=<base_url> $0 <chunks_dir> [title] [description]" >&2
  echo "Example: API_BASE=http://localhost:8080/api $0 out_chunks 'My Title' 'Description...'" >&2
  exit 1
fi

API_BASE="${API_BASE:-http://localhost:8080/api}"
CHUNKS_DIR="$1"
TITLE="${2:-Demo upload}"
DESC="${3:-Chunked upload test}"

MANIFEST="$CHUNKS_DIR/manifest.json"
MD5FILE="$CHUNKS_DIR/md5sums.txt"

if [ ! -f "$MANIFEST" ]; then
  echo "ERROR: $MANIFEST not found. Use split_video.sh first." >&2
  exit 1
fi
if [ ! -f "$MD5FILE" ]; then
  echo "ERROR: $MD5FILE not found. Use split_video.sh first." >&2
  exit 1
fi

# อ่าน manifest
FILENAME=$(jq -r '.filename' "$MANIFEST")
FILESIZE=$(jq -r '.fileSize' "$MANIFEST")
CHUNK_SIZE=$(jq -r '.chunkSize' "$MANIFEST")
TOTAL_CHUNKS=$(jq -r '.totalChunks' "$MANIFEST")

echo "API_BASE     : $API_BASE"
echo "Chunks dir   : $CHUNKS_DIR"
echo "Filename     : $FILENAME"
echo "File size    : $FILESIZE"
echo "Chunk size   : $CHUNK_SIZE"
echo "Total chunks : $TOTAL_CHUNKS"
echo "Title        : $TITLE"
echo

# 1) INIT
INIT_PAYLOAD=$(jq -n \
  --arg filename "$FILENAME" \
  --argjson fileSize "$FILESIZE" \
  --argjson chunkSize "$CHUNK_SIZE" \
  --argjson totalChunks "$TOTAL_CHUNKS" \
  --arg title "$TITLE" \
  --arg description "$DESC" \
  '{filename:$filename,fileSize:$fileSize,chunkSize:$chunkSize,totalChunks:$totalChunks,title:$title,description:$description}')

echo "Initializing upload session..."
INIT_RESP=$(curl -sS -X POST "$API_BASE/upload/init" -H "Content-Type: application/json" -d "$INIT_PAYLOAD")
echo "$INIT_RESP" | jq
SESSION_ID=$(echo "$INIT_RESP" | jq -r '.data.sessionId')
VIDEO_ID=$(echo "$INIT_RESP" | jq -r '.data.videoId')
if [ "$SESSION_ID" = "null" ] || [ -z "$SESSION_ID" ]; then
  echo "ERROR: Cannot get sessionId from init response" >&2
  exit 1
fi
echo "SESSION_ID=$SESSION_ID  VIDEO_ID=$VIDEO_ID"
echo

# ฟังก์ชันดึง MD5 ของชิ้น
get_md5_for_chunk() {
  local idx="$1"
  local file="chunk_${idx}.bin"
  # ค้นหาแถวที่สองคอลัมน์เป็นชื่อไฟล์
  awk -v f="$file" '$2==f {print $1}' "$MD5FILE" | head -n1
}

# 2) อัปโหลดชังค์ (รองรับ resume: ถ้าบางชิ้นหาย จะลองถาม /upload/resume)
upload_chunks_range() {
  local start="$1"
  local end="$2"
  for ((i=start; i<end; i++)); do
    local part="$CHUNKS_DIR/chunk_${i}.bin"
    if [ ! -f "$part" ]; then
      echo "ERROR: Missing file $part" >&2
      exit 1
    fi
    local md5sum
    md5sum=$(get_md5_for_chunk "$i")
    if [ -z "$md5sum" ]; then
      echo "WARN: MD5 not found for chunk $i, will upload without checksum"
    fi

    echo "Uploading chunk $i ..."
    # ยิงแบบ form-data
    RESP=$(curl -sS -X POST "$API_BASE/upload/chunk" \
      -F "sessionId=$SESSION_ID" \
      -F "chunkNumber=$i" \
      -F "chunk=@$part" \
      ${md5sum:+ -F "checksum=$md5sum"} )
    echo "$RESP" | jq

    # ถ้าซ้ำหรืออัปสำเร็จจะไม่ error (API ของคุณ handle อยู่แล้ว)
  done
}

# ลองถามว่ามีชิ้นไหนที่ยังไม่ขึ้น (กรณี retry)
echo "Checking resume/missing chunks (if any)..."
RESUME_RESP=$(curl -sS "$API_BASE/upload/resume/$SESSION_ID" || true)
if echo "$RESUME_RESP" | jq . >/dev/null 2>&1; then
  MISSING=$(echo "$RESUME_RESP" | jq -r '.data.missingChunks | @sh' 2>/dev/null || echo "")
  if [ -n "$MISSING" ] && [ "$MISSING" != "null" ]; then
    # แปลงกลับเป็นอาเรย์ bash
    eval "arr=$MISSING"
    if [ "${#arr[@]}" -gt 0 ]; then
      echo "Missing chunks: ${arr[*]}"
      for idx in "${arr[@]}"; do
        upload_chunks_range "$idx" "$((idx+1))"
      done
    else
      echo "No missing chunks reported."
    fi
  else
    echo "Resume endpoint not available or no missing chunks. Proceed to upload all."
    upload_chunks_range 0 "$TOTAL_CHUNKS"
  fi
else
  echo "Resume not reachable. Upload all chunks…"
  upload_chunks_range 0 "$TOTAL_CHUNKS"
fi

# 3) COMPLETE
echo
echo "Completing upload..."
COMPLETE_RESP=$(curl -sS -X POST "$API_BASE/upload/complete" \
  -H "Content-Type: application/json" \
  -d "{\"sessionId\":\"$SESSION_ID\"}")
echo "$COMPLETE_RESP" | jq

STATUS=$(echo "$COMPLETE_RESP" | jq -r '.data.status // .status // empty')
echo
echo "Video ID: $VIDEO_ID"
echo "Complete status: ${STATUS:-unknown}"

# 4) โพลล์ progress เบื้องต้น
echo
echo "Polling progress (5 times)..."
for n in {1..5}; do
  sleep 2
  curl -sS "$API_BASE/upload/progress/$SESSION_ID" | jq
done

echo
echo "Done. You can continue polling:"
echo "  curl -sS \"$API_BASE/upload/progress/$SESSION_ID\" | jq"
echo "Or check video status:"
echo "  curl -sS \"$API_BASE/videos/$VIDEO_ID/status\" | jq"
