# Розгортання — 3 грудня 2026

Сервіс доступний на **https://planner.rh-additional.usermd.net/**. Бот: **@MiniCrmTelegramBot**. Робочий source release: `d4dc23f`, PHP 8.4.28.

## Ізольовані ресурси

- Application tree: `/usr/home/RH-additional/apps/planner-service`.
- Source releases у `releases/`, активний `current` → `releases/d4dc23f`.
- Document root нового vhost → `current/public/`. Початкову provider landing збережено як `public_html.initial-planner-20261203` у каталозі нового домену.
- Власна PostgreSQL-база та роль: `p1091_planersvc`, host `pgsql93.mydevil.net`.
- Власний mailbox: `noreply-planner@rh-additional.usermd.net`, SMTP STARTTLS через `mail93.mydevil.net:587`.
- `.env.local`, секрети, дані, сесії й логи — у приватному `shared/`. Токен передано через SSH stdin, не в аргументах, source archive чи Git.
- Валідний Let's Encrypt SNI-сертифікат, HTTP → HTTPS, PHP open_basedir та cache налаштовані лише для нового сайту.

## Перевірки

- Локально SQLite: **15 тестів, 159 перевірок**.
- На хості PostgreSQL: **15 тестів, 159 перевірок**, лише на окремій створеній для цього `p1091_psvc_test`. Після завершення тестову БД видалено; production DB не використовувалася у тестах.
- Production Composer platform requirements, cache warmup, DI container та `app:check` успішні. Dev dependencies прибрано перед активацією.
- 12 HTTP-перевірок нового сайту успішні: HTML/JS/CSS/MJS, health, anonymous session, unauthenticated boards, захист env/vendor/config/var/composer paths. Cookies мають Secure, HttpOnly, SameSite=Lax. Доступ до приватних файлів повертає 404.
- Через живий браузер відкрито сторінки входу та реєстрації. Production тестові акаунти й картки не створювалися.
- SMTP STARTTLS та автентифікація перевірені без надсилання повідомлення. Доставку листа у фактичну поштову скриньку користувача ще має підтвердити перша реєстрація.
- Наявні `rh-additional.usermd.net` і `lotto.rh-additional.usermd.net` після розгортання відповідають HTTP 200. Це перевірка доступності, не повна регресія цих продуктів.

## Telegram

- Токен перевірено через getMe; підтверджено @MiniCrmTelegramBot.
- Встановлено й прочитано назад web_app menu button «Відкрити Плин» з URL `https://planner.rh-additional.usermd.net/`.
- Власник налаштував Main Mini App у BotFather; getMe підтверджує `has_main_web_app=true`.
- Для прив’язки використовується Main Mini App direct link `https://t.me/MiniCrmTelegramBot?startapp=link_<nonce>`; окремий named app `/planner` не потрібний.
- Webhook відсутній; поточний auth/link flow його не потребує. Нагадування бота ще не реалізовано.
- Реальне прив’язування власного акаунта й відкриття тих самих дошок у Telegram Web/iOS/Android — наступна приймальна дія користувача; синтетичний серверний flow покрито тестами.

## Cron і доступ

Чинний crontab прочитано й збережено перед змінами. Додано лише `# plyn-planner-mail-managed` для власного bounded email worker із lockf та окремим логом. Перевірено, що попередній вміст crontab збережено без змін. WorkLook, старі planner/translator workers і Lotto worker не замінювалися.

Власник додав окремий ключ `codex-planner-deploy-20261203`; інші SSH-ключі збережено. Приватний ключ локально у gitignored `var/deploy/`. Він дає доступ під акаунтом RH-additional й може бути відкликаний окремим видаленням відповідного відкритого ключа. Старі відкликані ключі Lotto не використовувалися.

## Перший вхід

1. Зареєструватися на сайті та підтвердити email із листа.
2. У «Налаштуваннях акаунта» почати прив’язку Telegram, підтвердивши пароль.
3. Відкрити посилання у Telegram і натиснути підтвердження.
4. Повернутися в той самий браузер, натиснути «Перевірити підтвердження», звірити Telegram ID й завершити прив’язку.
5. Закрити Mini App, відкрити його звичайною кнопкою знову й перевірити свої дошки.
