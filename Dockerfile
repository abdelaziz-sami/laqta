# موقع لقطة — صورة PHP + Apache + ffmpeg
# متظبطة على Render free (512 ميجا رام، نسخة واحدة، قرص مؤقت).

FROM php:8.3-apache

ENV DEBIAN_FRONTEND=noninteractive

# ffmpeg من دبيان بييجي مع libx264 و libvpx-vp9 و libopus و aac
RUN apt-get update \
    && apt-get install -y --no-install-recommends ffmpeg curl ca-certificates \
    && rm -rf /var/lib/apt/lists/*

# yt-dlp (لينكات يوتيوب/تيك توك، بيتشغّل بمفتاح CLIP_YOUTUBE).
# النسخة الثابتة بتشتغل لوحدها من غير python. لو التحميل فشل وقت البناء
# الصورة بتتبني عادي، وcheck.php هيقولك إن yt-dlp ناقص.
RUN curl -fsSL https://github.com/yt-dlp/yt-dlp/releases/latest/download/yt-dlp_linux \
        -o /usr/local/bin/yt-dlp \
    && chmod +x /usr/local/bin/yt-dlp \
    && /usr/local/bin/yt-dlp --version \
    || echo "yt-dlp not installed at build time"

# إعدادات PHP (حدود الرفع والذاكرة والوقت)
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-clip.ini

# Apache: جذر الموقع = public/ ومكانش ملفات المشروع التانية متاحة من المتصفح
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
RUN a2enmod rewrite headers

# كود الموقع
COPY . /var/www/html
RUN mkdir -p /var/www/html/storage/jobs /var/www/html/storage/queue \
             /var/www/html/storage/running /var/www/html/storage/logs /var/www/html/storage/limits \
             /var/www/html/storage/tmp \
    && chown -R www-data:www-data /var/www/html/storage \
    && chmod +x /var/www/html/bin/worker.php /var/www/html/bin/gc.php

COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

# Render بيدي المنفذ في PORT
EXPOSE 10000

CMD ["/usr/local/bin/entrypoint.sh"]
