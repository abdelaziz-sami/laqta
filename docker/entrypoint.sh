#!/bin/bash
# نقطة تشغيل الحاوية: تظبط المنفذ اللي Render بيديه، تشغّل عامل الخلفية، وتطلع Apache.
set -e

PORT="${PORT:-10000}"

# Apache يسمع على المنفذ اللي Render بيحدده
sed -i "s/^Listen 80$/Listen ${PORT}/" /etc/apache2/ports.conf
sed -i "s/<VirtualHost \*:80>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf

# مجلدات التخزين (القرص مؤقت على Render، فبنعيد إنشاءها مع كل تشغيل)
mkdir -p /var/www/html/storage/jobs /var/www/html/storage/queue \
         /var/www/html/storage/running /var/www/html/storage/logs /var/www/html/storage/limits
chown -R www-data:www-data /var/www/html/storage

# عامل الخلفية: بياخد مهمة من الطابور وينفذها، ويرجع ينام.
# منفصل عن Apache عشان الطلب ميفضلش معلّق والتجهيز يكمل لو الصفحة اتقفلت.
(
  while true; do
    if command -v runuser >/dev/null 2>&1; then
      runuser -u www-data -- php /var/www/html/bin/worker.php --once >/dev/null 2>&1 || true
    else
      su -s /bin/sh www-data -c 'php /var/www/html/bin/worker.php --once' >/dev/null 2>&1 || true
    fi
    sleep 1
  done
) &

# تنضيف دوري للمهام القديمة (القرص مؤقت ومحدود)
(
  while true; do
    sleep 600
    if command -v runuser >/dev/null 2>&1; then
      runuser -u www-data -- php /var/www/html/bin/gc.php >/dev/null 2>&1 || true
    fi
  done
) &

# البوت بيتكلم مع الموقع جوه نفس الحاوية، مش من الإنترنت
export CLIP_API_BASE="${CLIP_API_BASE:-http://127.0.0.1:${PORT}}"
# مسارات الـ API اللي البوت بيستخدمها (نفس api.php بالـ action)
export CLIP_API_SUBMIT="${CLIP_API_SUBMIT:-/api.php?action=create}"
export CLIP_API_STATUS="${CLIP_API_STATUS:-/api.php?action=status&id={id}}"
# بيانات البوت مؤقتة زي باقي التخزين (مفيش قرص دائم على الخطة المجانية)
export DATA_DIR="${DATA_DIR:-/var/www/html/storage/bot}"
export BOT_TOKEN="${BOT_TOKEN:-}"
export CLIP_API_KEY="${CLIP_API_KEY:-}"
export CLIP_API_TOKEN="${CLIP_API_TOKEN:-}"
mkdir -p "${DATA_DIR}"
chown -R www-data:www-data /var/www/html/storage

echo "لقطة شغال على المنفذ ${PORT} · البوت بيبعت على ${CLIP_API_BASE}"
exec /usr/bin/supervisord -c /etc/supervisor/conf.d/laqta.conf
