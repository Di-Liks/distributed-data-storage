FROM php:8.3-cli

WORKDIR /app
COPY service1.php /app/service1.php

EXPOSE 8080
CMD ["sh", "-c", "php -S 0.0.0.0:8080 /app/service1.php"]