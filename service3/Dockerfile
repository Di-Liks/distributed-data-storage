FROM php:8.3-cli

WORKDIR /app
COPY service3.php /app/service3.php

EXPOSE 8080
CMD ["sh", "-c", "php -S 0.0.0.0:8080 /app/service3.php"]