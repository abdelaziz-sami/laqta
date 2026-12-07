#!/bin/bash
# نقطة تشغيل الحاوية: تظبط المنفذ اللي Render بيديه، تشغّل عامل الخلفية، وتطلع Apache.
set -e

PORT="${PORT:-10000}"

# Apache يسمع على المنفذ اللي Render بيحدده
sed -i "s/^Listen 80$/Listen ${PORT}/" /etc/apache2/ports.conf
sed -i "s/<VirtualHost \*:80>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf

# مجلدات التخزين (القرص مؤقت على Render، فبنعيد إنشاءها مع كل تشغيل)
mkdir -p /var/www/html/storage/jobs /var/www/html/storage/queue \
         /var/www/html/storage/running /var/www/html/storage/logs /var/www/html/storage/limits \
         /var/www/html/storage/tmp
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

echo "لقطة شغال على المنفذ ${PORT}"
exec apache2-foreground
