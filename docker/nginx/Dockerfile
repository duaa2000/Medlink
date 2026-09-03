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
COPY --from=appsrc /var/www/public /var/www/public
COPY docker/nginx/default.conf /etc/nginx/conf.d/default.conf
