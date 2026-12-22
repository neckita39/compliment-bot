# 🚀 Развертывание Compliment Bot

## Обновление на домашнем Mac

Ветка `main` разворачивается через [Deploy](.github/workflows/deploy.yml) на self-hosted runner. Повторный запуск доступен в GitHub Actions через **Run workflow** для `main`. Каждый запуск сверяет SHA с текущей вершиной ветки и меткой внутри архива GitHub.

Действующий проект `compliment-bot-runtime` работает в Docker Desktop с явным контекстом `desktop-linux`. PostgreSQL остаётся в контейнере `compliment-bot-db-1` с томом `compliment-bot_db_data`. В Colima осталась устаревшая база. Параллельный запуск двух ботов с одним токеном может привести к двойным отправкам.

**На домашнем Mac не запускайте корневой `docker-compose.yml` и старые версии задания Deploy.** При подключении папки рабочего стола напрямую Docker Desktop зависал. Сейчас контейнеры читают код из отдельного тома релиза. Версию в работе показывает файл `.release` в контейнере.

Рабочие переменные хранятся в `~/Library/Application Support/compliment-bot/runtime/bot.env` с правами `0600`. После правки запустите **Deploy** для `main`, чтобы контейнеры получили новые значения. Изменения в старой копии `.env` на рабочем столе на бота больше не влияют.

### Что происходит при обновлении

1. [Скрипт деплоя](docker/deploy.py) проверяет контекст, том и сеть базы, готовит отдельный том с кодом и устанавливает зависимости. Образ PHP переиспользуется при неизменных Dockerfile и entrypoint. Архив GitHub не содержит каталог открыток. Скрипт берёт JPEG из работающего приложения, новые файлы загружает по SHA коммита и сверяет каждый с [контрольными суммами](docker/postcards.sha256).
2. Пока предыдущий бот работает, временный контейнер проверяет промпты, опрос Telegram с имитацией ответов и конфигурацию Symfony. Скрипт сверяет идентификатор кластера PostgreSQL из приложения с рабочим контейнером базы, затем создаёт и проверяет резервную копию.
3. Скрипт останавливает прежний Supervisor, запускает приложение с миграциями и ждёт готовности PHP-FPM и четырёх процессов. После сверки версии в обоих контейнерах сохраняет манифест релиза.
4. При ошибке переключения скрипт пробует вернуть предыдущие контейнеры. Откат не отменяет миграции. Изменения схемы должны оставаться совместимыми с предыдущей версией.

### Проверка состояния

На домашнем Mac выполните команды в терминале учётной записи, под которой работает runner.

```bash
state="$HOME/Library/Application Support/compliment-bot"
docker --context desktop-linux compose -p compliment-bot-runtime -f "$state/runtime/compose.yaml" ps
docker --context desktop-linux exec compliment-bot-db-1 pg_isready -U app -d app
docker --context desktop-linux exec compliment-bot-runtime-app-1 cat /var/www/html/.release
docker --context desktop-linux exec compliment-bot-runtime-supervisor-1 \
  supervisorctl -c /var/www/html/docker/supervisor/supervisord.conf status
```

Файл `runtime/deploy.log` в каталоге `$state` хранит диагностику последней попытки. В `runtime/previous.yaml` лежит предыдущий манифест, в `backups/` хранятся дампы. Не публикуйте содержимое этих файлов.

### Ручной запуск по SSH

Если runner недоступен, на этом же Mac можно запустить скрипт через SSH из **распакованного архива проверенного коммита**. Нужны Python 3, Docker Desktop, плагин Compose с поддержкой `--wait` и действующий манифест. Переменная `sha` должна содержать полный идентификатор этого же коммита.

```bash
python3 -B tests/test_deploy.py
python3 -u docker/deploy.py "$sha" --check
# После успешной проверки для переключения на новую версию
python3 -u docker/deploy.py "$sha"
```

## Быстрый старт для отдельной установки

Дальнейшие команды предназначены для разработки на другой машине с отдельным токеном Telegram.

Для запуска бота нужно выполнить всего 3 шага:

```bash
# 1. Настроить переменные окружения
cp .env.example .env
nano .env  # или любой другой редактор

# 2. Запустить контейнеры
docker-compose up -d

# 3. Готово! 🎉
```

## Что происходит автоматически

При первом запуске `docker-compose up -d` автоматически выполнится:

✅ Установка всех зависимостей Composer  
✅ Создание таблиц в PostgreSQL  
✅ Выполнение всех миграций  
✅ Настройка Messenger транспортов  
✅ Запуск всех supervisor процессов  

## Переменные окружения (.env)

Обязательные переменные:

```env
# Telegram Bot API
TELEGRAM_BOT_TOKEN=your_bot_token_from_@BotFather

# DeepSeek API
DEEPSEEK_API_KEY=your_deepseek_api_key

# База данных (можно не менять)
DATABASE_URL="postgresql://app:!ChangeMe!@db:5432/app?serverVersion=15&charset=utf8"
MESSENGER_TRANSPORT_DSN=doctrine://default?auto_setup=0


# Окружение
APP_ENV=dev
```

## Админка

Администрирование — через Telegram-бота: команда `/admin` (доступ по `ADMIN_USERNAME`).

- Функции:
  - ⚙️ Настройка времени отправки для каждого подписчика
  - 📊 Просмотр статистики
  - ✅/❌ Активация/деактивация подписок
  - 🗑️ Удаление подписчиков

## Настройка времени отправки

Для каждого подписчика можно настроить индивидуальное время:

- **Будни (Пн-Пт)**: время отправки в рабочие дни
- **Выходные (Сб-Вс)**: время отправки в выходные

Все времена указываются по часовому поясу **Europe/Moscow** (МСК).

## Проверка работы

```bash
# Статус контейнеров
docker-compose ps

# Логи бота
docker-compose logs -f supervisor

# Логи конкретного процесса
docker-compose exec supervisor tail -f /var/log/supervisor/telegram-bot.out.log
docker-compose exec supervisor tail -f /var/log/supervisor/scheduler-trigger.out.log

# Проверка базы данных
docker-compose exec db psql -U app -d app -c "SELECT * FROM subscriptions;"
```

## Удаление Telegram Webhook (если был установлен)

Если бот ранее работал с webhook, нужно его удалить:

```bash
curl "https://api.telegram.org/bot<YOUR_BOT_TOKEN>/deleteWebhook?drop_pending_updates=true"
```

## Остановка и удаление

```bash
# Остановить контейнеры (данные сохранятся)
docker-compose stop

# Остановить и удалить контейнеры (данные сохранятся)
docker-compose down

# Удалить все (включая базу данных)
docker-compose down -v
```

## Обновление на новом сервере

```bash
# 1. Клонировать/скопировать проект
git clone <your-repo> compliment-bot
cd compliment-bot

# 2. Настроить .env
cp .env.example .env
nano .env

# 3. Запустить
docker-compose up -d

# Готово! Все миграции и настройки выполнятся автоматически
```

## Архитектура

### Контейнеры

- **db** - PostgreSQL 15 (порт 5432)
- **app** - PHP 8.2-FPM с Symfony
- **supervisor** - Управление фоновыми процессами

### Supervisor процессы

- **telegram-bot** - Long polling бота
- **messenger-consumer** - Обработка очереди async
- **scheduler-worker** - Обработка очереди scheduler_compliments
- **scheduler-trigger** - Триггер отправки (каждую минуту)

### Таблицы БД

- **subscriptions** - Подписчики с настройками времени
- **messenger_messages** - Очередь сообщений
- **doctrine_migration_versions** - История миграций

## Troubleshooting

### Бот не отвечает

1. Проверьте, что webhook удален:
   ```bash
   curl "https://api.telegram.org/bot<TOKEN>/getWebhookInfo"
   ```
2. Проверьте логи:
   ```bash
   docker-compose logs supervisor | grep -i error
   ```

### Комплименты не отправляются

1. Проверьте, что scheduler-trigger работает:
   ```bash
   docker-compose exec supervisor ps aux | grep trigger
   ```
2. Проверьте очередь:
   ```bash
   docker-compose exec app php bin/console messenger:stats
   ```
3. Проверьте настройки времени в Telegram-админке

### База данных не запускается

1. Убедитесь, что порт 5432 свободен:
   ```bash
   lsof -i :5432
   ```
2. Проверьте логи PostgreSQL:
   ```bash
   docker-compose logs db
   ```

## Технические детали

- **PHP**: 8.2-FPM-Alpine
- **Symfony**: 6.4
- **PostgreSQL**: 15-Alpine
- **AI**: DeepSeek API (OpenAI-compatible)
- **Часовой пояс**: Europe/Moscow

## Минимальные требования

- Docker 20.10+
- Docker Compose 2.0+
- 512 MB RAM
- 1 GB свободного места

---

**Проект готов к развертыванию одной командой! 🚀**
