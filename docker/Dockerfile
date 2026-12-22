# Ảnh chạy bot_assist_ai: PHP 8.2 + Apache, document root = app/
FROM php:8.2-apache
RUN apt-get update && apt-get install -y --no-install-recommends libicu-dev default-mysql-client \
    && docker-php-ext-install mysqli intl \
    && rm -rf /var/lib/apt/lists/*
ENV APACHE_DOCUMENT_ROOT=/var/www/project/app
RUN sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf /etc/apache2/apache2.conf
WORKDIR /var/www/project
COPY app ./app
COPY data ./data
COPY database ./database
COPY eval ./eval
COPY results/bm25_threshold.json ./results/bm25_threshold.json
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh && chown -R www-data:www-data app/uploads
ENTRYPOINT ["entrypoint.sh"]
CMD ["apache2-foreground"]
