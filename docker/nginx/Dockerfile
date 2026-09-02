# ============================================================
# صورة nginx تحمل نسخة ثابتة (immutable) من public/ المبنية
# ضمن صورة app لنفس الوسم — تُبنى دائماً بعد app بنفس VERSION،
# عبر: docker build --build-arg APP_IMAGE=medlink/app:$VERSION ...
# (راجع deploy/build-and-tag.sh)
# ============================================================
ARG APP_IMAGE

FROM nginx:stable-alpine
ARG APP_IMAGE

# ينسخ public/ (بما فيها public/build المبنية بـ Vite) من صورة app
# المبنية بنفس الـ Commit، بدل الاعتماد على bind mount حي.
COPY --from=${APP_IMAGE} /var/www/public /var/www/public
COPY docker/nginx/default.conf /etc/nginx/conf.d/default.conf
