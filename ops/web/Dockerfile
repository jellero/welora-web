# Sito www.welora.it sul server di produzione (docs/PRODUZIONE.md).
# L'immagine contiene solo Apache, PHP e la configurazione: il sito è montato
# in sola lettura da /opt/welora/web, così una nuova versione non richiede
# di ricostruire l'immagine.
FROM php:8.4-apache

RUN a2enmod rewrite remoteip headers \
    && a2disconf other-vhosts-access-log \
    && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY apache-welora.conf /etc/apache2/sites-available/000-default.conf
COPY php-welora.ini "$PHP_INI_DIR/conf.d/zz-welora.ini"
