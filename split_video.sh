#!/usr/bin/env bash
# split_video.sh
# แบ่งไฟล์ใหญ่ (เช่น .mp4) เป็นหลายชิ้นเท่า ๆ กัน + สร้าง MD5 และ manifest.json
# ใช้ได้ทั้ง Linux/macOS

set -euo pipefail

usage() {
  cat <<'EOF'
Usage:
  split_video.sh <input_file> <chunk_size_mb> [output_dir]

Example:
  split_video.sh sample.mp4 5 out_chunks

Notes:
  - chunk_size_mb: ขนาดชิ้น (MB), เช่น 5 = 5MB ต่อชิ้น
  - จะสร้างไฟล์: out_chunks/chunk_0.bin, chunk_1.bin, ...
  - สร้าง md5 ต่อชิ้น และ md5sums.txt
  - สร้าง manifest.json (filename, fileSize, chunkSize, totalChunks)
EOF
}

if [ $# -lt 2 ] || [ $# -gt 3 ]; then
  usage
  exit 1
fi

INPUT_FILE="$1"
CHUNK_MB="$2"
OUTDIR="${3:-chunks}"

if [ ! -f "$INPUT_FILE" ]; then
  echo "ERROR: input file not found: $INPUT_FILE" >&2
  exit 1
fi

# ตรวจว่าเป็นตัวเลขบวก
if ! [[ "$CHUNK_MB" =~ ^[0-9]+$ ]] || [ "$CHUNK_MB" -le 0 ]; then
  echo "ERROR: chunk_size_mb must be a positive integer" >&2
  exit 1
fi

mkdir -p "$OUTDIR"

# หาไฟล์ไซส์ (รองรับ Linux/macOS)
get_filesize() {
  local f="$1"
  if stat -f%z "$f" >/dev/null 2>&1; then
    stat -f%z "$f"         # macOS/BSD
  else
    stat -c%s "$f"         # Linux
  fi
}

# คำนวณ MD5 (รองรับ Linux/macOS)
md5calc() {
  local f="$1"
  if command -v md5 >/dev/null 2>&1; then
    md5 -q "$f"            # macOS
  else
    md5sum "$f" | awk '{print $1}'   # Linux
  fi
}

FILE_SIZE=$(get_filesize "$INPUT_FILE")
CHUNK_SIZE=$(( CHUNK_MB * 1024 * 1024 ))
TOTAL_CHUNKS=$(( (FILE_SIZE + CHUNK_SIZE - 1) / CHUNK_SIZE ))

BASENAME=$(basename "$INPUT_FILE")

echo "Input      : $INPUT_FILE"
echo "File size  : $FILE_SIZE bytes"
echo "Chunk size : $CHUNK_SIZE bytes (${CHUNK_MB}MB)"
echo "Total      : $TOTAL_CHUNKS chunks"
echo "Output dir : $OUTDIR"
echo

# แบ่งไฟล์ด้วย dd ตาม index (เริ่ม 0)
# ถ้าไฟล์ชิ้นมีอยู่แล้ว จะข้าม (เผื่อ resume)
: > "$OUTDIR/md5sums.txt"  # clear/สร้างใหม่

for ((i=0; i<TOTAL_CHUNKS; i++)); do
  OUT="$OUTDIR/chunk_${i}.bin"
  if [ -f "$OUT" ]; then
    echo "Skip chunk $i (exists)"
  else
    echo "Writing chunk $i ..."
    # dd: bs=CHUNK_SIZE, count=1, skip=i
    dd if="$INPUT_FILE" of="$OUT" bs="$CHUNK_SIZE" count=1 skip="$i" status=none
  fi

  # MD5 ต่อชิ้น (เขียน/ทับเสมอเพื่อความถูกต้อง)
  SUM=$(md5calc "$OUT")
  echo "${SUM}  $(basename "$OUT")" >> "$OUTDIR/md5sums.txt"
done

# สร้าง manifest.json ใช้ยิง /upload/init ได้สะดวก
cat > "$OUTDIR/manifest.json" <<EOF
{
  "filename": "$BASENAME",
  "fileSize": $FILE_SIZE,
  "chunkSize": $CHUNK_SIZE,
  "totalChunks": $TOTAL_CHUNKS
}
EOF

echo
echo "Done."
echo "Generated:"
echo "  - $OUTDIR/chunk_0.bin ... chunk_$(($TOTAL_CHUNKS-1)).bin"
echo "  - $OUTDIR/md5sums.txt  (MD5 for each chunk)"
echo "  - $OUTDIR/manifest.json"
