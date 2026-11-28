FROM php:8.4-apache
LABEL maintainer="Michael Dombrowski -- http://mikedombrowski.com"

RUN apt-get update \
	&& apt-get install -y --no-install-recommends ffmpeg unzip libcurl4-openssl-dev libssl-dev pkg-config \
	&& rm -rf /var/lib/apt/lists/* \
	&& docker-php-ext-install pdo_mysql opcache > /dev/null \
	&& pecl install mongodb > /dev/null \
	&& docker-php-ext-enable mongodb

# Start from PHP's production defaults (errors are logged, never shown to visitors), then apply our settings
RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
	&& { \
		echo 'opcache.memory_consumption=128'; \
		echo 'opcache.interned_strings_buffer=8'; \
		echo 'opcache.max_accelerated_files=4000'; \
		echo 'opcache.revalidate_freq=2'; \
		echo 'opcache.enable_cli=1'; \
		echo 'max_execution_time=360'; \
		echo 'variables_order="EGPCS"'; \
		echo 'post_max_size=0'; \
		echo 'file_uploads=On'; \
		echo 'upload_max_filesize=0'; \
		echo 'max_file_uploads=10'; \
		echo 'allow_url_fopen=On'; \
		echo 'session.use_cookies=1'; \
		echo 'session.use_only_cookies=1'; \
		echo 'session.use_strict_mode=1'; \
		echo 'session.name=PHPSESSID'; \
		echo 'session.gc_probability=1'; \
		echo 'session.gc_divisor=1000'; \
		echo 'session.gc_maxlifetime=259200'; \
	} > "$PHP_INI_DIR/conf.d/audiodidact.ini"

RUN a2enmod rewrite expires headers

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

COPY src /var/www/html
COPY config.yml /var/www/config.yml

WORKDIR /var/www/html
RUN COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-interaction --no-progress --optimize-autoloader \
	&& chown -R www-data:www-data /var/www/

EXPOSE 80/TCP
