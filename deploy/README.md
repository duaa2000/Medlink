# نشر MedLink على استضافة Molham (Rootless Docker + Caddy)

هذا المجلد جزء من مستودع Git (بدون أي أسرار) ويحوي القوالب والسكربتات
اللازمة لتطبيق سير عمل النشر الموصوف في "دليل استخدام الخادم والدخول
وربط GitHub ورفع التطبيقات". لا يُنشأ أي ملف سري هنا؛ ملفات الأسرار
الفعلية توضع يدوياً على السيرفر فقط في `~/app/`.

## البنية على السيرفر (ثابتة، لا تتغير)

| المسار | المحتوى |
|---|---|
| `~/source/MedLink` | نسخة `git clone` من هذا المستودع (عبر Deploy Key) — **هذا المجلد بالذات** |
| `~/app/compose.yaml` | نسخة من `deploy/compose.production.yaml` (تُنسخ يدوياً مرة واحدة) |
| `~/app/.env` | انسخ من `deploy/app.env.example` وعدّل القيم |
| `~/app/env.production` | انسخ من `deploy/env.production.example` واملأ الأسرار الحقيقية — **لا يُرفع لـ GitHub أبداً** |

## أول إعداد على السيرفر (مرة واحدة)

```bash
mkdir -p ~/app
cp ~/source/MedLink/deploy/compose.production.yaml ~/app/compose.yaml
cp ~/source/MedLink/deploy/app.env.example ~/app/.env
cp ~/source/MedLink/deploy/env.production.example ~/app/env.production
nano ~/app/.env             # عدّل HOST_PORT/APP_PORT حسب ما استلمته من مسؤول الخادم
nano ~/app/env.production   # املأ APP_KEY وكلمات مرور DB الفعلية (قوية، غير "root")
chmod 600 ~/app/.env ~/app/env.production
```

## nginx بمستخدم غير جذري (nginx-unprivileged) — منفذ داخلي 8080 وليس 80

`docker/nginx/Dockerfile` يُبنى من `nginxinc/nginx-unprivileged:stable-alpine`
بدل `nginx:stable-alpine` الرسمية، حتى يعمل nginx بمستخدم غير جذري بالكامل
منذ الإقلاع (بلا أي `chown` وقت التشغيل) — متوافق مع `cap_drop: ALL` في
`compose.production.yaml` بدون إضافة أي `cap_add`، بنفس فلسفة صورة `app`.

الأثر العملي الوحيد: nginx يستمع داخل الحاوية على **8080** بدل 80 (منفذ
غير مميز، لا يحتاج `CAP_NET_BIND_SERVICE`). لذلك في `~/app/.env`:
```
APP_PORT=8080
```
وليس `80`. القيمة الخارجية (`HOST_PORT`، مثل `18001`) لا تتغيّر — Caddy
المركزي على السيرفر يستمر بالربط لنفس المنفذ الخارجي كما هو.

إذا كان `~/app/.env` الحالي عندك لا يزال يحمل `APP_PORT=80` من إعداد
سابق، يجب تحديثه يدوياً إلى `8080` بعد سحب هذا التحديث، ثم:
```bash
cd ~/app
docker compose up -d
```

## البناء والنشر (كل تحديث)

```bash
cd ~/source/MedLink
git fetch --prune && git checkout main && git pull --ff-only

./deploy/build-and-tag.sh          # يبني ويوسم صورتَي app وnginx برقم الـ Commit

# عدّل APP_VERSION في ~/app/.env إلى القيمة المطبوعة أعلاه، ثم:
cd ~/app
docker compose config             # تحقق قبل التطبيق
docker compose up -d
docker compose ps
docker compose logs --tail=100 app

# أول نشر فقط (أو بعد migration جديدة):
docker compose exec app php artisan migrate --force
```

## الرجوع إلى إصدار سابق

```bash
nano ~/app/.env      # أعد APP_VERSION للوسم (commit) السابق الذي تم بناؤه سلفاً
cd ~/app && docker compose up -d
```

يعمل فوراً بشرط أن الصورتين بالوسم القديم ما زالتا موجودتين محلياً
(`docker image ls`) — لا تُنظَّف صور أقدم من نسخة احتياط واحدة على الأقل،
حسب تحذير الدليل.

## ملاحظات مهمة

- **لا** تشغّل `docker compose` من داخل `~/source/MedLink` — هذا مستودع
  الكود فقط. التشغيل الفعلي دائماً من `~/app`.
- لا تنسخ `deploy/compose.production.yaml` يدوياً بعد كل تعديل — إذا تغيّر
  هيكل الخدمات، انسخه فوق `~/app/compose.yaml` من جديد ثم راجع الفروقات.
- لا حاجة لـ `cap_add: SETGID/SETUID` — صورة app تعمل كاملة بمستخدم
  `www-data` غير الجذر منذ `USER www-data` في الـ Dockerfile، فلا يحتاج
  php-fpm إسقاط صلاحيات وقت التشغيل.
