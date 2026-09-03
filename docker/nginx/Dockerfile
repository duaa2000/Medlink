# ============================================================
# صورة nginx تحمل نسخة ثابتة (immutable) من public/ المبنية
# ضمن صورة app لنفس الوسم — تُبنى دائماً بعد app بنفس VERSION،
# عبر: docker build --build-arg APP_IMAGE=medlink/app:$VERSION ...
# (راجع deploy/build-and-tag.sh)
#
# nginxinc/nginx-unprivileged: يعمل بمستخدم غير جذري (uid 101) من
# الأساس، بدون أي حاجة لـ chown وقت الإقلاع — يتوافق مع cap_drop: ALL
# في compose الإنتاجي بدون إضافة أي صلاحية (cap_add). الفرق الوحيد:
# يستمع على المنفذ 8080 داخلياً بدل 80 (منفذ >1024 لا يحتاج
# CAP_NET_BIND_SERVICE) — انظر default.conf وAPP_PORT في ~/app/.env.
# ============================================================
ARG APP_IMAGE

# مرحلة وسيطة فقط لاستيراد صورة app الجاهزة عبر ARG بنطاق عام (global
# scope) — BuildKit لا يسمح بمتغيّر مباشر داخل COPY --from=، فقط باسم
# مرحلة (stage) معرَّفة بـ FROM.
FROM ${APP_IMAGE} AS appsrc

FROM nginxinc/nginx-unprivileged:stable-alpine

# ينسخ public/ (بما فيها public/build المبنية بـ Vite) من صورة app
# المبنية بنفس الـ Commit، بدل الاعتماد على bind mount حي.
#
# --chown + chmod صراحة على كل شيء: ملفات المستودع في هذا المشروع
# محفوظة بصلاحية 700 (owner فقط)، وCOPY يحافظ على هذه الصلاحية كما
# هي. صورة app تعمل بمستخدم www-data فتقرأها بلا مشكلة (هي المالك)،
# لكن nginx هنا يعمل بمستخدم مختلف تماماً (nginx, uid 101) ولن يملك
# صلاحية قراءة أي من هذه الملفات دون تصحيح صريح.
COPY --from=appsrc --chown=nginx:nginx /var/www/public /var/www/public
RUN chmod -R 755 /var/www/public

COPY --chown=nginx:nginx docker/nginx/default.conf /etc/nginx/conf.d/default.conf
RUN chmod 644 /etc/nginx/conf.d/default.conf
