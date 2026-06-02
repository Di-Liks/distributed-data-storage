FROM php:8.3-cli

WORKDIR /app
COPY service2.php /app/service2.php

EXPOSE 8080
CMD ["sh", "-c", "php -S 0.0.0.0:8080 /app/service2.php"]