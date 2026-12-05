FROM php:8.3-apache

# Install CA certificates and build libraries required by curl/xml extensions
RUN apt-get update && apt-get install -y --no-install-recommends \
    ca-certificates \
    libcurl4-openssl-dev \
    libxml2-dev \
    && update-ca-certificates \
    && rm -rf /var/lib/apt/lists/*

# Ensure required PHP extensions (curl, dom, simplexml, xml) are installed and enabled
RUN docker-php-ext-install -j"$(nproc)" curl dom simplexml xml || true
RUN php -r 'foreach (["curl", "dom", "SimpleXML", "xml"] as $ext) { if (!extension_loaded($ext)) { fwrite(STDERR, "Missing PHP extension: $ext\n"); exit(1); } }'

# Enable Apache modules required for .htaccess routing and security headers
RUN a2enmod rewrite headers

# Use system CA bundle for PHP cURL / OpenSSL TLS verification
RUN { \
      echo "curl.cainfo=/etc/ssl/certs/ca-certificates.crt"; \
      echo "openssl.cafile=/etc/ssl/certs/ca-certificates.crt"; \
      echo "expose_php=Off"; \
      echo "display_errors=Off"; \
      echo "log_errors=On"; \
    } > /usr/local/etc/php/conf.d/security.ini

# Configure Apache DocumentRoot, AllowOverride All, and DirectoryIndex index.php
RUN echo "ServerName localhost" >> /etc/apache2/apache2.conf \
    && printf '<Directory /var/www/html>\n    Options -Indexes +FollowSymLinks\n    AllowOverride All\n    Require all granted\n    DirectoryIndex index.php\n</Directory>\n' > /etc/apache2/conf-available/lorem-app.conf \
    && a2enconf lorem-app

WORKDIR /var/www/html
COPY . /var/www/html/
COPY docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh
RUN chmod +x /usr/local/bin/docker-entrypoint.sh

# Default persistent storage path (mount a Railway Volume at /data)
ENV APP_DATA_DIR=/data
ENV PORT=8080

RUN mkdir -p /data/projects /data/logs /data/sitemaps /data/locks \
    && chown -R www-data:www-data /var/www/html /data

EXPOSE 8080

ENTRYPOINT ["/usr/local/bin/docker-entrypoint.sh"]
