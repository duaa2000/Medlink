# MedLink — تعليمات تشغيل Back-end بعد تشغيل Docker

هذا الملف يوضّح الأوامر التي يجب أن يشغّلها أي مطور بعد تشغيل الحاويات (بدون أي entrypoint تلقائي).

المتطلبات الأساسية
- Docker Desktop (مع Docker Compose)

1) شغّل الحاويات من جذر المشروع:

```bash
docker compose up -d --build
```

2) بعد التأكد من أن الحاويات تعمل، نفّذ هذه الأوامر داخل حاوية التطبيق (`app`) بالترتيب:

```bash
# تثبيت تبعيات PHP

# توليد ملف .env والمفتاح (إذا لم يكن موجوداً)
docker compose exec app php -r "file_exists('.env') || copy('.env.example', '.env');"
docker compose exec app php artisan key:generate


#تثبيت Filament
docker compose exec app composer require filament/filament:"^5.0" -W


# تشغيل المهاجرات (قاعدة بيانات)
docker compose exec app php artisan migrate --force

# (اختياري) تعبئة بيانات تجريبية — قبل تشغيله، عدّل .env محلياً وضع قيماً حقيقية
# لـ SEED_ADMIN_NAME / SEED_ADMIN_EMAIL / SEED_ADMIN_PASSWORD (راجع .env.example).
# السيدر يفشل صراحةً برسالة واضحة إن كانا الإيميل أو كلمة المرور غير معرّفين.
# باقي الحسابات (طبيبان تجريبيان بعيادتيهما وسكرتيرتيهما) بيانات تطوير ثابتة
# داخل DatabaseSeeder.php نفسه.
docker compose exec app php artisan db:seed

# بناء الأصول إذا لزم الأمر (تثبيت مطابق تماماً لما هو مسجّل في package-lock.json)
docker compose exec app npm ci
docker compose exec app npm run build

# في حال ظهور أخطاء صلاحيات للكتابة (مثال: storage/pail)
docker compose exec app sh -c "chown -R www-data:www-data storage bootstrap/cache || true; chmod -R 0777 storage bootstrap/cache || true"
```

ملاحظات مهمة
- على Windows مع bind mounts قد لا تنطبق أوامر `chown` كما على لينكس؛ `chmod 0777` هو حل مناسب للتطوير المحلي لكن لا تستخدمه في الإنتاج.
- تجنّب تشغيل `migrate --force` أو إعطاء `0777` في بيئات الإنتاج دون مراجعة ونسخ احتياطي للبيانات.
- **لا تشغّل `npm install` على جهازك مباشرة (خارج الحاوية) ولا تعدّل `backend/package-lock.json` يدويًا.** استخدم `npm ci` دائمًا لتشغيل بيئة موجودة — هذا الأمر يثبّت التبعيات كما هي مسجّلة بالضبط في القفل ولا يعدّله أبداً، فيمنع تعارضات Git الناتجة عن اختلاف نسخ npm/node بين الأجهزة.
- إذا احتجت فعلاً إضافة أو تحديث تبعية npm جديدة، نفّذ ذلك **داخل حاوية `app` حصرًا** (مثال: `docker compose exec app npm install <package>`)، وهذا من مسؤولية مطوّر الـ Back-end فقط — مطوّرو Flutter لا داعي لهم للتعامل مع `backend/package-lock.json` إطلاقاً.

3) الطابور (Queue) والمُجدوِل (Scheduler) — مطلوبان لإرسال الإشعارات فعلياً

منذ إضافة نظام الإشعارات، أي حجز أو إلغاء أو تنبيه يُنشئ مهمة إشعار تُدفع إلى Redis
(`QUEUE_CONNECTION=redis`) ولا تُعالَج إلا بوجود عامل طابور (`queue:work`) يعمل باستمرار.
كذلك التذكيرات الزمنية (تذكير الموعد، فحص الجلسات غير المبدوءة، فحص المعاينات
المفتوحة، أرشفة الإشعارات القديمة) مسجّلة في `routes/console.php` عبر
`Schedule::command(...)` ولا تُنفَّذ إلا بوجود مُجدوِل (`schedule:work`) يستدعيها
كل دقيقة.

**لم يعد هذا يتطلّب تشغيلاً يدوياً**: `docker-compose.yaml` يضيف خدمتين دائمتَي
التشغيل تبدآن تلقائياً مع بقية الحاويات:

- `queue-worker` (الحاوية `medlink_queue_worker`) — تُشغّل
  `php artisan queue:work redis --sleep=3 --tries=3 --max-time=3600` باستمرار.
- `scheduler` (الحاوية `medlink_scheduler`) — تُشغّل `php artisan schedule:work`
  باستمرار، وهي المكافئ التطويري لاستدعاء `schedule:run` كل دقيقة.

كلتاهما تشتركان في نفس صورة `app` (نفس `docker/php/Dockerfile`) ونفس المجلّد
المربوط `./backend:/var/www`، فأي تعديل على الكود يظهر لهما مباشرة دون إعادة بناء.

```bash
# مراقبة عامل الطابور مباشرة (مفيد أثناء تطوير الإشعارات)
docker compose logs -f queue-worker

# مراقبة المُجدوِل
docker compose logs -f scheduler
```

متغيرات بيئة Firebase Cloud Messaging (FCM) — دفع الإشعارات

راجع `backend/.env.example` للقيم الافتراضية:

- `FCM_PROJECT_ID` — معرّف مشروع Firebase.
- `FCM_CREDENTIALS_PATH` — المسار **داخل حاوية `app`** لملف حساب خدمة Firebase
  (JSON)، افتراضياً `/var/www/storage/app/firebase/medlink_service_account.json`.
- `FCM_TIMEOUT_SECONDS` — مهلة الاتصال بـ FCM بالثواني (الافتراضي 10).

**تحذير مهم — لا تُرفَع ملفات اعتماد Firebase الحقيقية إلى Git إطلاقاً.** المجلد
`backend/storage/app/firebase/` مُستثنى فعلياً عبر `backend/storage/app/.gitignore`
(قاعدة `*` الشاملة هناك لا تستثني إلا `private/` و`public/` و`.gitignore` نفسه)،
لذا وضع ملف الاعتماد الحقيقي في هذا المسار محلياً آمن ولن يظهر في `git status`.
تأكد أن `FCM_CREDENTIALS_PATH` يطابق المسار الفعلي الذي وضعت فيه الملف.

**عدم ضبط متغيرات FCM لا يكسر أي شيء.** إن كانت غير معرّفة أو كان الملف غير
موجود/غير قابل للقراءة، يُسجَّل كل إشعار بحالة `status=failed` وسبب
`failure_reason=fcm_not_configured` بدلاً من الإرسال — أما تدفقات الحجز والإلغاء
والجلسات والطابور فتعمل تماماً كما لو لم يكن نظام الإشعارات موجوداً.

4) تجهيز قاعدة بيانات الاختبارات (PHPUnit)

اختبارات PHPUnit (انظر `backend/phpunit.xml`) تعمل على قاعدة بيانات منفصلة تماماً عن قاعدة التشغيل، باسم `medlink_test`. هذه القاعدة **لا يوفّرها** `docker-compose.yaml` تلقائياً — يجب إنشاؤها مرة واحدة (أو بعد أي إعادة تعيين لبيانات الحاوية) عبر السكربت التالي:

```bash
# على Windows (PowerShell)
pwsh scripts/provision-test-database.ps1

# على Linux/macOS
./scripts/provision-test-database.sh
```

هذا السكربت:
- يشغّل حاويات Docker إذا لم تكن تعمل (آمن التكرار إن كانت تعمل أصلاً).
- ينشئ قاعدة `medlink_test` والمستخدم المخصص لها فقط إذا لم يكونا موجودين (idempotent).
- **لا يمسّ قاعدة `medlink` إطلاقاً** ولا ينفّذ عليها أي `migrate:fresh` أو حذف.
- يتحقّق في النهاية أن قاعدة التشغيل (`medlink`) وقاعدة الاختبار (`medlink_test`) منفصلتان، ولا يطبع أي كلمة مرور.

بعد تشغيله، يمكن تنفيذ الاختبارات:

```bash
docker compose exec app php artisan test
```

الوصول
- التطبيق / API: http://localhost:8000

