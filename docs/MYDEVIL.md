# Окреме розміщення на myDevil

Сервіс розгорнуто 3 грудня 2026 року на `planner.rh-additional.usermd.net`. Application tree: `/usr/home/RH-additional/apps/planner-service`; власна PostgreSQL-база `p1091_planersvc`; mailbox `noreply-planner@rh-additional.usermd.net`; бот `@MiniCrmTelegramBot`. Власні секрети й дані лежать у `shared/`, source releases — у `releases/`, сайт вказує лише на `current/public`. Для розгортання встановлено новий окремий SSH-ключ; старі відкликані ключі Lotto не використовувалися. Нижче — інструкція підтримки цього окремого сайту.

## Ізоляція

- Новий піддомен і новий PHP-сайт у DevilWEB.
- Власний application tree, наприклад `/usr/home/RH-additional/apps/planner-service`.
- Нова PostgreSQL database та окремий database user, без доступу до баз інших продуктів.
- Публічний document root вказує **лише на `planner-service/public/`**. Корінь репозиторію, `.env.local`, vendor, var, backups не можуть бути public.
- Власний `var/`, sessions, cache, logs, cron name/lock. Не змінювати глобальні `.user.ini`, PHP_INI_SCAN_DIR, shell profile чи open_basedir акаунта.

Створення сайту, HTTPS і open_basedir описані в [документації myDevil](https://pomoc.mydevil.net/Strona_WWW/). Для **нової обраної** доменної назви:

```sh
devil www add NEW_PLANNER_DOMAIN php
devil www options NEW_PLANNER_DOMAIN sslonly on
devil www options NEW_PLANNER_DOMAIN php_openbasedir /usr/home/RH-additional/apps/planner-service
devil www options NEW_PLANNER_DOMAIN cache off
```

Це шаблони, не команди для старих доменів. Спочатку створити DNS і SSL для нового піддомену. У стандартному `domains/NEW_PLANNER_DOMAIN/public_html` налаштувати symlink на application tree `public/` або вибрати відповідний document root у панелі. Перед заміною public_html перевірити, що це саме новий порожній сайт; не видаляти неперевірені каталоги.

У `.htaccess` **тільки нового сайту** вибрати PHP 8.4:

```apache
AddType application/x-httpd-php84 .php
```

Решта правил у `public/.htaccess` містить rewrite на index.php й MIME JavaScript. Перевірити підтримку правил на новому vhost; myDevil використовує nginx із сумісністю частини .htaccess. [PHP-конфігурація myDevil](https://pomoc.mydevil.net/PHP/).

## Секрети та встановлення

Завантажити код окремого репозиторію у власний application tree. Створити `.env.local` **поза public** за `.env.prod.example`. Значення заповнюються серверно; bot token, SMTP password і database password не передаються в аргументах shell та не комітяться. Паролі у DSN мають бути URL-encoded. Встановити права `.env.local` 600; `var` має бути writable для PHP-користувача сайту.

У каталозі нового застосунку:

```sh
php84 /usr/local/bin/composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader
php84 bin/console app:migrate
php84 bin/console cache:clear --env=prod --no-debug
php84 bin/console app:check
```

`app:check` має завершитися кодом 0 до відкриття сайту користувачам. Залежності підтримують PHP 8.2+, production використовує 8.4.28. Перед активацією виконано 15 тестів/159 перевірок на окремій `p1091_psvc_test`; робоча `p1091_planersvc` не використовувалася для тестів. Не підставляти production DATABASE_URL у PHPUnit.

Після першого розгортання перевірити /healthz, реєстрацію нового тестового акаунта, правильний scope/Secure/HttpOnly cookie, CSRF, відсутність debug, реальний email, вхід, reset та ізоляцію двох акаунтів. Перевірити, що запити до /.env.local, /var/, /vendor/, /composer.json не віддають файли.

## Email cron

Спочатку прочитати та зберегти чинні cron entries. Додати один окремий job через DevilWEB/редактор, зберігши всі інші записи. **Не завантажувати порожній crontab і не замінювати його з нуля.** [Cron myDevil](https://pomoc.mydevil.net/Cron/).

Команда job:

```sh
cd /usr/home/RH-additional/apps/planner-service && /usr/local/bin/flock /usr/home/RH-additional/apps/planner-service/var/planner-mail.lock /usr/local/bin/php84 bin/console app:mail:deliver
```

Запуск — щохвилини. У myDevil документовано `/usr/local/bin/flock`; перевірити його на обраному хості до додавання job. Він використовує окремий lock нового планера. Таблиця також має atomic lease. Налаштувати лог і його ротацію тільки для цього job. Пакет — до 20 листів, бюджет між листами 40 секунд, timeout SMTP socket 10 секунд. Якщо утиліта підтримує nonblocking-режим, увімкнути його за локальною довідкою, щоб cron не накопичував очікувачів.

Після SMTP-помилки команда повертає non-zero, спроба записується з backoff. Після 8 невдалих спроб оператор розбирає чергу. SMTP body/token не виводити в публічні логи. Після доставки body стирається. Можливий повторний лист після аварії між відправленням і фіксацією delivered_at.

Для нагадувань використовується окремий job щохвилини:

```sh
/bin/sh /usr/home/RH-additional/apps/planner-service/current/tools/mydevil/notification-worker.sh >> /usr/home/RH-additional/apps/planner-service/shared/var/log/notification-worker.log 2>&1
```

Скрипт на поточному s93 використовує `/usr/bin/lockf -t 0` і окремий `shared/var/planner-notifications.lock`. Mail job також запускається через `current/tools/mydevil/mail-worker.sh`; наведений вище flock — загальний шаблон, фактичний хост перевірено для lockf. Зберігати всі чужі й старі cron entries. Не тестувати доставку фіктивними production-завданнями. Див. [семантику доставки](NOTIFICATIONS.md).

## Новий Telegram Mini App

1. Створити окремого бота в BotFather. Старий bot token не використовувати.
2. У BotFather налаштувати Main Mini App та HTTPS URL нового сайту. Вказати `TELEGRAM_BOT_USERNAME`, порожнє `TELEGRAM_APP_NAME=` і `TELEGRAM_BOT_TOKEN` лише в `.env.local` сервера. Для Main Mini App використовується `https://t.me/BOT_USERNAME?startapp=...`. Якщо створено окремий named app, вказати його фактичний short name; тоді посилання міститиме `/SHORT_NAME`.
3. Налаштувати звичайну кнопку запуску Mini App командою `php84 bin/console app:telegram:setup --env=prod --no-debug`. Вона перевіряє бота, встановлює й читає назад menu button, не надсилаючи повідомлень. Для першого зрізу бот не потребує webhook: авторизація та прив’язка працюють через signed initData і API сервісу.
4. У вебпланері зареєструватися/увійти, підтвердити email, на екрані підготовки ввести пароль і почати прив’язку. Без цього дошки закриті.
5. Відкрити посилання у Telegram, натиснути підтвердження. Повернутися в той самий браузер, натиснути «Перевірити підтвердження», звірити Telegram ID та завершити.
6. Закрити Mini App, відкрити звичайною кнопкою знову. Перевірити ті самі дошки й переміщення в обидва боки. Зробити це в Telegram Web і на мобільному пристрої.

Браузерна сесія не має переноситися в WebView: Mini App отримує власний короткий bearer після перевірки Telegram. Не перевіряти сервер за допомогою вигаданих ID або initDataUnsafe. [Офіційний алгоритм Telegram](https://core.telegram.org/bots/webapps#validating-data-received-via-the-mini-app).

## Backup, оновлення та rollback

Зберігати backup лише нової БД і секретів поза public з обмеженими правами. Перш ніж застосовувати наступні міграції, зробити backup цієї БД та перевірити можливість відновлення на окремій тестовій базі. Оновлювати код із конкретного commit/tag. Міграції не запускаються автоматично на HTTP-запитах. Rollback коду не означає безпечний rollback схеми; для змін схеми потрібний окремий план.

Налаштування інших сайтів, баз і їхніх cron entries у цей процес не входять.

Після створення release під `umask 077` явно виставити `release.chmod(0o711)`, `public`/підкаталоги 755 та публічні файли 644 до перемикання symlink. `mkdir(mode=0o711)` сам по собі не обходить umask. Приватні runtime/backup/секрети залишаються закритими.

CLI-прогрів контейнера не замінює перевірку PHP-FPM. Після перемикання `current` перевірити `/api/boards` без cookie (очікується JSON 401), `/api/session` і статичні ресурси. У релізі 7 грудня вебпроцес утримував попередній entrypoint після перемикання; оновлення mtime entrypoint попередніх і нового релізу змусило завантажити поточний код. Тимчасову приватну діагностику видалено, вихідні файли відновлено. Не залишати публічних debug/phpinfo/cache-reset скриптів.
