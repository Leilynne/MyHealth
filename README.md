# MyHealth — API

Бэкенд Android-приложения MyHealth: профиль, дневник питания, вес,
пульс и давление, тренировки и расписание лекарств. Данные пользователей
изолированы; API использует bearer-токены и обновляемые сессии.

Стек: PHP 8.5, Symfony 8.2, API Platform 5, Doctrine ORM, PostgreSQL 19.
HTTP обслуживает FrankenPHP/Caddy; окружение запускается через Docker Compose.
Android-клиент находится в отдельном репозитории `MyHealthApp`.

## Разработка

Нужны Docker и Docker Compose v2. Команды выполняются из корня репозитория.
Основной Compose использует внешнюю сеть `caddy`: создайте её, если её ещё нет
(`docker network create caddy`), либо подключитесь к существующей.

```sh
docker compose up -d --build --wait
docker compose exec php php bin/console doctrine:migrations:migrate --no-interaction --all-or-nothing
```

Приложение слушает HTTP на порту 80 внутри сети `caddy`; основной Compose
не публикует его на localhost. Для доступа с хоста нужен обратный прокси
в этой сети или локальный Compose override с `ports: ["127.0.0.1:8080:80"]`
у сервиса `php`. Проверка доступности: `GET /api/health`.
Задайте собственные `APP_SECRET` и `POSTGRES_PASSWORD` в локальном окружении.

## API

Публичные маршруты: `POST /api/register`, `POST /api/login`,
`POST /api/token/refresh`, `GET /api/health`. Остальные требуют
`Authorization: Bearer <token>`, включая документацию API на `/api/docs`.
Логин возвращает пару access/refresh-токенов; пароль для автологина хранить не нужно.

Измерения передаются как UTC RFC 3339 со смещением, календарные даты питания
и рождения — как `YYYY-MM-DD`.
[Контракт календарных дней и часовых поясов](docs/calendar-days.md).

## Проверки

API-тесты очищают таблицы: запускайте их только в отдельном окружении.

```sh
docker compose -p myhealth-runtime-check -f compose.test.yaml up -d --build --wait
docker compose -p myhealth-runtime-check -f compose.test.yaml exec php composer check
docker compose -p myhealth-runtime-check -f compose.test.yaml exec php composer test
docker compose -p myhealth-runtime-check -f compose.test.yaml down -v
```

`down -v` здесь удаляет только тома отдельного тестового проекта.

## Подробнее

- [Авторизация, сессии, формат измерений и проверки обновлений](docs/backend-reference.md)
- [CI и развёртывание](docs/deployment.md)
- [Переход PostgreSQL на новую версию](docs/postgres19.md)
- [Обновления зависимостей](docs/dependabot.md)
