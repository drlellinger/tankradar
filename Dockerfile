# Tankradar: Web-App (Apache + PHP) und Hintergrund-Worker aus demselben Image.
FROM php:8.5-apache

RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && a2enmod headers remoteip \
    && echo 'ServerName localhost' > /etc/apache2/conf-available/servername.conf \
    && a2enconf servername

COPY docker/php.ini "$PHP_INI_DIR/conf.d/zz-tankradar.ini"
COPY docker/apache.conf /etc/apache2/conf-available/tankradar.conf
RUN a2enconf tankradar

COPY . /var/www/html/
COPY docker/config.php /var/www/html/config.php
COPY docker/entrypoint.sh /usr/local/bin/tankradar-entrypoint
COPY docker/worker-loop.sh /usr/local/bin/tankradar-worker-loop
RUN chmod 755 /usr/local/bin/tankradar-entrypoint /usr/local/bin/tankradar-worker-loop \
    && rm -rf /var/www/html/docker /var/www/html/Dockerfile /var/www/html/compose.yaml

ENV TANKRADAR_DATA_DIR=/data
VOLUME /data
EXPOSE 80

ENTRYPOINT ["tankradar-entrypoint"]
CMD ["apache2-foreground"]
