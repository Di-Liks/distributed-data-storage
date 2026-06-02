- `service1` -> `leader-service1` -> host port `8001`
- `service2` -> `leader-service2` -> host port `8002`
- `service3` -> `leader-service3` -> host port `8003`

Все контейнеры подключены к `leader-net`.

## Запуск проекта

```bash
docker compose up --build -d
docker compose ps
```

## Проверка лидера

```bash
curl -s http://localhost:8001/status
curl -s http://localhost:8002/status
curl -s http://localhost:8003/status
```

Чтение

```bash
curl -s -X POST http://localhost:8002/data \
  -H "Content-Type: application/json" \
  -d '{"id":"k1","value":"hello"}'
```

Запись

```bash
curl -s "http://localhost:8001/data?id=k1"
curl -s "http://localhost:8003/data?id=k1"
```

## Имитация сбоя

1.

```bash
docker compose stop service1
```

3.

```bash
curl -s http://localhost:8002/status
curl -s http://localhost:8003/status
```

4.

```bash
curl -s -X POST http://localhost:8003/data \
  -H "Content-Type: application/json" \
  -d '{"id":"k2","value":"after-failover"}'
```

5.

```bash
docker compose start service1
```

## Автоматическое тестирование

Скрипт для теста:

```bash
chmod +x ./check.sh
./check.sh
```