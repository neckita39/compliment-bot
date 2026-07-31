# 🚀 Развертывание Compliment Bot

## Быстрый старт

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
