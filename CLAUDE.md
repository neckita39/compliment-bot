# Compliment Bot — Гайд по проекту

## Обзор проекта
Мультиплатформенная система автоматической отправки персонализированных AI-сообщений. Поддерживает Telegram и Битрикс24. Генерирует уникальные сообщения с учётом роли получателя, его профиля (заметки, день рождения), контекста дня (праздники, дни недели) и истории предыдущих сообщений (дедупликация).

## Архитектура

### Основные компоненты
- **Entity/Subscription.php** — подписка Telegram-пользователя
- **Entity/Bitrix24Subscription.php** — подписка пользователя Битрикс24
- **Entity/ComplimentHistory.php** — история сообщений (Telegram)
- **Entity/Bitrix24ComplimentHistory.php** — история сообщений (Битрикс24)
- **Entity/PromptTemplate.php** — оверрайды промптов ролей (правятся из Telegram-админки; NULL/нет строки = дефолт из кода)
- **Dto/ComplimentContext.php** — контекст генерации: имя, роль, профиль, история, контекст дня, стиль
- **Service/ComplimentGeneratorInterface.php** — интерфейс генератора (`generateCompliment(ComplimentContext)`)
- **Service/ChainComplimentGenerator.php** — цепочка фоллбэков: DeepSeek (2 попытки) → GigaChat (2 попытки) → заготовки; ненастроенные провайдеры пропускаются молча; никогда не бросает исключений
- **Service/DeepSeekService.php** — основной AI-движок (OpenAI-совместимый API, `deepseek-chat`)
- **Service/GigaChatService.php** — фоллбэк-движок (GigaChat)
- **Service/FallbackComplimentProvider.php** — заготовленные сообщения по всем ролям
- **Service/PromptBuilder.php** — system/user промпты: персоны ролей, анти-клише, факты профиля, контекст дня, дедуп; дефолты персон/заданий в коде, оверрайды — из таблицы `prompt_templates` (чтение через raw DBAL в обход identity map — долгоживущие воркеры видят правки сразу)
- **Service/ComplimentService.php** — центральная точка «сгенерировать → отправить → история → вехи»; используется планировщиком, обеими админками и рассылкой
- **Service/ScheduleDecider.php** — решение «слать/не слать»: идемпотентность + догоняющая отправка
- **Service/DayContextProvider.php** — `DayContext` из трёх частей: `now` (точные дата/время — всегда в промпте, как справка, упоминать модели запрещено), `occasion` (праздник РФ / день рождения — можно обыгрывать), `flavor` (сезон, выходные — попадает в промпт с вероятностью `day_flavor_probability`, иначе модель «датит» каждое сообщение)
- **Service/StylePicker.php** — «стиль дня»: с вероятностью ~20% особая форма (хайку, четверостишие…)
- **Service/AdminNotifier.php** — алерты админу в Telegram (ADMIN_CHAT_ID), с троттлингом
- **Service/TelegramService.php** — обёртка Telegram Bot API + все inline-клавиатуры
- **Service/Bitrix24Service.php** — интеграция с Битрикс24 (webhook + bot API)
- **Command/BotPollingCommand.php** — long polling обработчик обновлений + вся Telegram-админка
- **Command/TriggerScheduleCommand.php** — минутный тик планировщика (диспатч в очередь)
- **Message/BroadcastMessage.php + MessageHandler/BroadcastMessageHandler.php** — массовая рассылка
- **MessageHandler/SendScheduledComplimentHandler.php** — плановая отправка
- **Controller/AdminController.php** — веб-панель администратора

### Стек технологий
- PHP 8.2 (прод-образ php:8.2-fpm-alpine — фичи PHP 8.3+ использовать нельзя)
- Symfony 6.4 (Console, Messenger, Doctrine)
- PostgreSQL 15
- Docker & docker-compose
- DeepSeek API (основной AI-движок) + GigaChat API (фоллбэк)
- Supervisor (управление процессами)

## Роли сообщений
Четыре роли с разными персонами в PromptBuilder:
- **Нейтральная** — тёплые, поддерживающие сообщения (универсальная)
- **Жена** — романтические комплименты
- **Сестра** — мотивационные сообщения для младшей сестры (детский контент)
- **Тиммейт** — профессиональные мотивационные сообщения от лица тимлида
Роль настраивается у обеих платформ (у Битрикс24-подписки — поле `role`, по умолчанию `teammate`).

## Функциональность бота

### Команды пользователя
- `/start` — приветствие и главное меню с кнопками
- `/admin` — Telegram-админка (только для админа)
- Кнопки главного меню: Подписаться / Отписаться / Получить комплимент / Выбрать роль / Выходные ВКЛ-ВЫКЛ / **Моя статистика** (сообщений получено, дней с ботом, стрик)

### Telegram-админка
- Доступ через `/admin` или кнопку «Панель админа» в `/start`; админ определяется по `ADMIN_USERNAME` (без учёта регистра)
- Навигация через `editMessageText`; списки с пагинацией по 5
- Карточка подписчика: статус, роль, расписание, **профиль** (заметки для AI, день рождения; у Б24 ещё роль), история, моментальная отправка
- **Массовая рассылка** («📢»): выбор платформы (TG/Б24) → режим («свой текст» — уходит как есть, в историю не пишется; «AI-комплимент каждому» — персональный, пишется в историю) → подтверждение с числом получателей → асинхронная отправка через очередь → отчёт о доставке админу
- **Промпты** («🧠»): карточка роли с персоной (system) и заданием (user), правка текстом, «-» — сброс поля, «↩️» — сброс роли к дефолту; кнопки «🧪 Тест DeepSeek» / «🧪 Тест GigaChat» (по настроенным движкам) дергают выбранный движок напрямую, мимо фоллбэка, и показывают сырой ответ или ошибку/отказ цензора — итерация промпта без деплоя; GigaChat тестировать важно: промпт общий, а цензор только у него
- Ввод текста (время, заметки, ДР, текст рассылки) — через in-memory `$pendingAction`; черновик рассылки — `$pendingBroadcast` (теряются при рестарте процесса — это осознанно)

### Веб-админка
- URL: http://localhost:8848/admin, авторизация по ADMIN_PASSWORD
- Только Telegram-подписки: статистика, роль, время, контекст истории, **заметки профиля и день рождения**, моментальная отправка

### Расписание отправки
- `scheduler-trigger` (shell-цикл в supervisord) раз в ~минуту диспатчит `SendScheduledCompliment` в очередь `scheduler_compliments`
- **Идемпотентность**: `last_scheduled_date` — не больше одной плановой отправки в день (ручные отправки её не блокируют)
- **Догоняющая отправка**: правило «время наступило И сегодня ещё не слали» — если воркер лежал в целевую минуту, сообщение уйдёт после подъёма в тот же день
- Flush после каждого подписчика; ретраи `scheduler_compliments` и `broadcast` отключены (осознанно)
- Часовой пояс: Europe/Moscow

### Устойчивость
- Фоллбэк-цепочка: DeepSeek (2 попытки) → GigaChat (2 попытки) → заготовка по роли. Ненастроенный провайдер (пустой ключ) пропускается без алертов. Подписчик никогда не видит ошибку AI
- Ошибки (AI, доставка) уходят админу через AdminNotifier (`ADMIN_CHAT_ID`), с троттлингом 10 минут по ключу; алерты о деградации («DeepSeek недоступен, ушло через GigaChat») и о заготовке содержат получателя и роль (`ComplimentContext::recipientLabel`), троттлинг — по-получательный
- Зомби-фикс: при закрытом EntityManager polling-процесс завершается с ошибкой, Supervisor перезапускает его чистым

### Персонализация и дедупликация
- Профиль подписчика: `profile_notes` (свободные факты: интересы, профессия, стиль) + `birthday` — попадают в промпт
- Контекст дня: текущие дата/время всегда в промпте как справка (упоминать запрещено — иначе 94% сообщений «датные», см. анализ 2026-07-31); праздник/ДР — легитимный повод обыграть; сезон/выходные — лишь с вероятностью `day_flavor_probability` (0.15)
- Стиль дня: с вероятностью `compliment_style_probability` (0.2) плановый комплимент приходит в особой форме
- Вехи: к 10-му, 25-му и каждому 50-му сообщению добавляется поздравительная приписка
- Дедупликация: AI получает последние N сообщений (`history_context_size`, дефолт 10)

## Переменные окружения
```
TELEGRAM_BOT_TOKEN        — Токен бота от @BotFather
DEEPSEEK_API_KEY          — Ключ DeepSeek (основной AI; пусто → сразу фоллбэк на GigaChat)
GIGACHAT_CLIENT_ID        — Client ID GigaChat (фоллбэк)
GIGACHAT_CLIENT_SECRET    — Client Secret GigaChat
DATABASE_URL              — Строка подключения PostgreSQL
ADMIN_PASSWORD            — Пароль веб-админки
ADMIN_USERNAME            — Telegram username (без @) для доступа к Telegram-админке
ADMIN_CHAT_ID             — Telegram chat id админа: алерты об ошибках и отчёты рассылок (пусто → только в лог)
BITRIX24_PORTAL_URL       — URL портала Битрикс24
BITRIX24_WEBHOOK_USER_ID  — ID пользователя вебхука Битрикс24
BITRIX24_WEBHOOK_TOKEN    — Токен вебхука Битрикс24
BITRIX24_BOT_ID           — ID бота Битрикс24 (для imbot.message.add)
BITRIX24_BOT_CLIENT_ID    — Client ID бота Битрикс24 (для imbot.message.add)
```
Параметры генерации (модель, температура, вероятность стиля) — в `parameters` файла `config/services.yaml`.

## Разработка

### Локальный запуск
```bash
composer install
php bin/console doctrine:migrations:migrate
php bin/console app:bot:polling
# В отдельном терминале:
php bin/console messenger:consume scheduler_compliments
```

### Docker
```bash
docker-compose up -d
# Миграции выполняются автоматически через entrypoint.sh
```

### Проверка здоровья
```bash
docker-compose exec app php bin/check-health.php
```

### Предпросмотр генерации (без отправки)
```bash
docker compose exec app php bin/console app:compliment:preview --role=sister --name=Имя -c 3
```
Полезно для проверки промптов и цензора GigaChat.

### Цензор GigaChat
GigaChat с 2026-07-31 — фоллбэк (основной движок DeepSeek), но промпт у них общий, поэтому всё ниже остаётся в силе — иначе фоллбэк бесполезен именно тогда, когда нужен. GigaChat на «чувствительные» темы возвращает дисклеймер вместо текста (напр. триггерился на «10-летней девочке» в промпте роли «Сестра»). `GigaChatService` распознаёт отказ (finish_reason=blacklist или маркеры дисклеймера) и бросает исключение — цепочка ретраит/подставляет заготовку, получателю дисклеймер не уходит. При правке промптов избегать акцента на возрасте детей и «игривости» в адрес жены. Персоны и задания ролей правятся без деплоя: Telegram-админка → «🧠 Промпты» (там же кнопка теста против цензора).

**Эмодзи во входном промпте — главный триггер blacklist** (выяснено экспериментально 2026-07-10): цензор стохастически блокирует запросы с определёнными эмодзи в промпте, вероятность растёт с их количеством. Изолированный замер (нейтральная история + эмодзи по одному, 8 прогонов): 🌞×3 → 7/8 отказов, 🌞×1 → 3/8; ☀️/🌊/🌿/🍃/🚀/🔥/❤️/💪/✨ ×3 → 0/8. Сами фразы не триггерят (история без эмодзи с теми же словами — 0/8; дисклеймеры цензора в истории изолированно — тоже 0/8, но их всё равно выфильтровываем из промпта: это мусор в дедуп-контексте, осевший в истории до включения детекции). Из-за этого блок дедупликации отравлял промпт — до 40% плановых отправок уходили заготовками. Фикс: `PromptBuilder::stripEmoji()` (юникод-класс `Extended_Pictographic`) чистит весь динамический контент промпта (имя, заметки, история, оверрайды persona/task из БД), `CensorRefusal::looksLike()` выфильтровывает дисклеймеры из истории. Ответы модели с эмодзи — ок, это только про вход. Ретрай той же генерации при blacklist почти бесполезен — цензор реагирует на вход, а не на сэмплинг.

## Соглашения по коду
- Строгая типизация (`declare(strict_types=1)`) во всех PHP-файлах
- Соблюдение best practices Symfony
- Миграции пишутся вручную (raw SQL под PostgreSQL)
- Логирование ошибок с контекстом; ошибки — админу, не подписчикам

## Схема БД

### subscriptions (Telegram)
- `telegram_chat_id` (индекс), `telegram_username`, `telegram_first_name`
- `is_active` (индекс), `role`, `weekday_time`, `weekend_time`, `weekend_enabled`
- `history_context_size` (дефолт 10)
- `profile_notes` (TEXT) — факты о человеке для AI
- `birthday` (DATE) — день рождения
- `last_scheduled_date` (DATE) — идемпотентность плановой отправки
- `created_at`, `last_compliment_at`

### bitrix24_subscriptions (Битрикс24)
- `bitrix24_user_id` (индекс), `bitrix24_user_name`, `portal_url`
- `is_active` (индекс), `role` (дефолт `teammate`), `weekday_time`, `weekend_time`, `weekend_enabled`
- `history_context_size` (дефолт 10), `profile_notes`, `birthday`, `last_scheduled_date`
- `created_at`, `last_compliment_at`

### compliment_history / bitrix24_compliment_history
- История отправленных сообщений для дедупликации, вех и стриков

### prompt_templates
- `role` (UNIQUE), `persona` (TEXT NULL), `task` (TEXT NULL), `updated_at`
- Оверрайды промптов ролей из Telegram-админки; NULL/отсутствие строки = дефолт из PromptBuilder

## Деплой
- Бот работает на машине 192.168.1.95 (`ssh user@192.168.1.95`)
- **Авто-деплой**: push в `main` → GitHub Actions self-hosted runner → `git reset --hard origin/main` + `docker compose up -d --build` (см. `.github/workflows/deploy.yml`)
- Миграции выполняются автоматически при старте контейнера (docker/php/entrypoint.sh)

## Supervisor-процессы
1. `telegram-bot` — long polling бота (app:bot:polling)
2. `messenger-consumer` — очереди `async` и `broadcast` (рассылки)
3. `scheduler-worker` — очередь `scheduler_compliments` (плановая отправка)
4. `scheduler-trigger` — shell-цикл, минутный тик планировщика

## Заметки
- Long polling вместо вебхуков (проще для разработки)
- Symfony Scheduler не используется — расписание живёт на shell-цикле `scheduler-trigger`
- Битрикс24 поддерживает два режима: webhook и bot API (imbot.message.add)
- Rate limit Битрикс24: ~2 запроса/сек (usleep в обработчиках)
- Сообщения Telegram уходят с `parse_mode=HTML` — пользовательский текст в служебных экранах экранировать
