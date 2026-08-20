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

3) تجهيز قاعدة بيانات الاختبارات (PHPUnit)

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

