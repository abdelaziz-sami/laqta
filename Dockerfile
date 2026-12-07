# موقع لقطة — صورة PHP + Apache + ffmpeg
# متظبطة على Render free (512 ميجا رام، نسخة واحدة، قرص مؤقت).

FROM php:8.3-apache

ENV DEBIAN_FRONTEND=noninteractive

# ffmpeg من دبيان بييجي مع libx264 و libvpx-vp9 و libopus و aac
RUN apt-get update \
    && apt-get install -y --no-install-recommends ffmpeg yt-dlp python3 python3-requests supervisor \
    && rm -rf /var/lib/apt/lists/*

# إعدادات PHP (حدود الرفع والذاكرة والوقت)
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-clip.ini

# Apache: جذر الموقع = public/ ومكانش ملفات المشروع التانية متاحة من المتصفح
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
RUN a2enmod rewrite headers

# كود الموقع
COPY . /var/www/html
RUN mkdir -p /var/www/html/storage/jobs /var/www/html/storage/queue \
             /var/www/html/storage/running /var/www/html/storage/logs /var/www/html/storage/limits \
             /var/www/html/storage/bot \
    && chown -R www-data:www-data /var/www/html/storage \
    && chmod +x /var/www/html/bin/worker.php /var/www/html/bin/gc.php

# بوت تيليجرام بيشتغل جوه نفس الحاوية (Python + requests بس)
COPY bot /var/www/html/bot
COPY docker/supervisord.conf /etc/supervisor/conf.d/laqta.conf

COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

# Render بيدي المنفذ في PORT
EXPOSE 10000

CMD ["/usr/local/bin/entrypoint.sh"]
