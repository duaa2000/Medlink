#!/usr/bin/env bash
# ============================================================
# يُشغَّل على السيرفر داخل ~/source/MedLink بعد git pull ناجح.
# يبني صورتَي app وnginx ويوسمهما برقم Commit الحالي (قصير)،
# طبقاً لقسم "بناء إصدار يحمل رقم Commit" في دليل الاستضافة.
#
# الاستخدام:
#   cd ~/source/MedLink && ~/source/MedLink/deploy/build-and-tag.sh
#
# بعدها: عدّل APP_VERSION في ~/app/.env إلى القيمة المطبوعة، ثم:
#   cd ~/app && docker compose up -d
# ============================================================
set -euo pipefail

PROJECT="medlink"
VERSION="$(git rev-parse --short HEAD)"

echo "==> بناء ${PROJECT}/app:${VERSION}"
docker build -t "${PROJECT}/app:${VERSION}" -f docker/php/Dockerfile .

echo "==> بناء ${PROJECT}/nginx:${VERSION} (من نفس صورة app)"
docker build \
  --build-arg APP_IMAGE="${PROJECT}/app:${VERSION}" \
  -t "${PROJECT}/nginx:${VERSION}" \
  -f docker/nginx/Dockerfile .

echo
echo "تم البناء بنجاح. رقم الإصدار: ${VERSION}"
echo "التالي: عدّل APP_VERSION=${VERSION} في ~/app/.env ثم شغّل:"
echo "  cd ~/app && docker compose config && docker compose up -d"
