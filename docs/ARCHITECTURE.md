# Архітектура першого зрізу

```text
Браузер ── HttpOnly cookie + CSRF ─┐
                                 ├─ Symfony API ─ Doctrine DBAL ─ одна база
Telegram Mini App ─ bearer token ─┘        │
                                   mail_outbox
                                         │
                               app:mail:deliver (cron)
```

## Модель та доступ

`app_user → workspace(owner_id) → board → board_column / task`. Telegram ID у `external_identity`, окремо від email. Токени у `auth_token`/`access_token`, handoff у `telegram_link`. Міграція описує лише наявні функції.

Клієнт не передає власника. Читання й запис завжди зв’язують дошку/картку з owner_id поточного користувача. Наявність workspace_id у запиті не надає доступу. Складений FK `(column_id, board_id)` також забороняє міждошкову прив’язку на рівні бази. Чужі ресурси повертають 404.

Для майбутніх команд потрібна окрема Membership та єдина policy доступу замість owner-only SQL. Сам факт наявності workspace не означає реалізовані ролі.

## Авторизація

Веб: Symfony HttpFoundation session, strict mode за замовчуванням сховища, регенерація session ID, HttpOnly, SameSite=Lax, Secure у prod. Файли сесій у власному `var/sessions`. Максимальна тривалість входу — 12 годин. Усі cookie-mutations, включно з входом та реєстрацією, вимагають X-CSRF-Token із `/api/session`.

Паролі зберігаються як Symfony NativePasswordHasher hashes, пробіли пароля зберігаються. Версія credentials у користувача та сесії дозволяє відкликати всі вебсесії при reset без часових перегонів. Токени bearer видаляються при reset. Email підтвердження діє 24 години, reset — 30 хвилин. Випуск нового токена скасовує попередній того самого призначення. Відповідь forgot-password однакова для наявного й відсутнього email.

Telegram: HMAC-SHA256 за офіційним алгоритмом, constant-time hash comparison, auth_date від 5 хвилин тому до 30 секунд у майбутньому. Дублікати полів відхиляються. Числовий ID береться лише з підписаного user. `initDataUnsafe` у клієнті використовується для вибору екрана, а не для авторизації. Bot token залишається серверним env.

Bearer — випадковий 256-bit токен, тільки hash у базі, строк 1 година. JS тримає його в пам’яті; не в URL/localStorage. Наявність Authorization забороняє fallback до cookies навіть для неправильного/простроченого токена. Cookie не потрібні для авторизованих операцій Mini App. Після завершення сесії Mini App просить відкрити його знову; silent refresh довгими initData не виконується.

Прив’язка: verified email + чинна вебсесія/CSRF → випадковий nonce → `/start link_<nonce>` у приватному чаті → бот показує маскований email і код браузера → явний callback користувача → автоматичний POST confirm у початковій вебсесії. Повторний пароль не запитується. Тільки confirm створює identity. Унікальні обмеження не дозволяють прив’язати Telegram до двох акаунтів або два Telegram до одного користувача. Підміна імені/email не зливає акаунти. Старі signed Mini App-посилання сумісні.

Повторний вебвхід через чат використовує `telegram_browser_login`: одноразовий 192-bit nonce, строк 10 хвилин, код для звірки, секрет у браузерній сесії та callback з приватного чату прив’язаного Telegram. POST finish вимагає CSRF, початкову сесію, підтвердження, чинну identity та незмінену credential_version. Атомарний consume і регенерація ID сесії. Вхід через чат не реєструє акаунтів. Відхилення, скасування й повторний запит закривають попередній challenge.

Webhook перевіряє `X-Telegram-Bot-Api-Secret-Token` (окреме HMAC-значення від APP_SECRET), приватний тип чату та збіг chat.id/from.id. Дублікати update_id ігноруються, ідентифікатори оновлень очищаються через 7 днів. Відповіді sendMessage/answerCallbackQuery повертаються у відповіді webhook за протоколом Bot API, без окремого мережевого виклику в транзакції. Результат такого відправлення Telegram не повертає; повторний Start створює новий запит/відповідь у разі втрати.

Після реєстрації користувач бачить екран підготовки, а не дошки. `Auth::boardUser()` вимагає verified email і Telegram identity на кожному API дошки/картки. `/api/session` повертає `ready` та власний `telegramId`. Неприв’язаний Mini App веде на сайт; Telegram-first реєстрації немає.

## Транзакції та конфлікти

Кожна зміна дошки першою SQL-командою збільшує board.revision з перевіркою власника. Це серіалізує writers на рядку дошки в PostgreSQL, а SQLite отримує write lock перед читанням версій. Потім читається поточна task.version, перевіряється очікувана версія, змінюються поля/колонка/порядок. Усе фіксується разом або відкочується. Порядок задається `before_id`, а не довіреним client position.

PATCH картки може містити column_id і before_id; редактор використовує саме цю атомарну операцію. Окремий /move для drag-and-drop і клієнтів API виконує ту саму перевірку версії/доступу. Порядок завжди детермінований `(position,id)`. Версії всіх карток, позиції яких змінено, також збільшуються. HTTP 409 включає `current`; чернетка редактора залишається доступною, є явна дія відкрити актуальну версію.

## Основні API

Усі запити/відповіді — JSON, same origin. Публічний /healthz лише liveness.

| Операція | Метод і URL |
|---|---|
| Поточна сесія/CSRF | GET /api/session |
| Акаунт | POST /api/register, /api/login, /api/logout |
| Email | POST /api/verify-email, /api/resend-verification |
| Пароль | POST /api/forgot-password, /api/reset-password |
| Timezone | PATCH /api/settings |
| Список/нова дошка | GET /api/boards, POST /api/boards |
| Дошка/нова назва | GET /api/boards/{id}, PATCH /api/boards/{id} |
| Колонки | POST /api/boards/{id}/columns, PATCH /api/boards/{id}/columns/{columnId} |
| Порядок колонок | POST /api/boards/{id}/columns/{columnId}/move |
| Видалення колонки | DELETE /api/boards/{id}/columns/{columnId} |
| Нова картка | POST /api/boards/{id}/tasks |
| Поля/архів/переміщення | PATCH /api/tasks/{id} |
| Переміщення | POST /api/tasks/{id}/move |
| Telegram login | POST /api/telegram/auth |
| Прив’язка | POST /api/telegram/link, /api/telegram/link/claim, /api/telegram/link/confirm |
| Очікуваний Telegram ID | GET /api/telegram/link/status |
| Пауза каналів | GET/PATCH /api/notification-settings |
| Стан нагадування картки | GET /api/tasks/{id}/reminder |

Приклад PATCH: `{"version":3,"title":"Оновлено","column_id":"…","before_id":null,"due_at":1796119200,"checklist":[{"text":"Крок","checked":false}]}`. Необов’язкові поля не змінюються. `due_at:null` прибирає дедлайн, `archived:true/false` архівує/відновлює.

Порядок і видалення колонок вимагають поточної `revision` дошки; застарілий запит повертає 409, чужа дошка — 404. Переміщення приймає `before_id` іншої колонки або null для кінця. Видалення непорожньої колонки вимагає `target_column_id`: активні й архівні картки атомарно переносяться до іншої колонки тієї самої дошки зі збільшенням task.version. Дані, архівний стан і наявні доставки нагадувань зберігаються; повторно вони не плануються. Останню колонку видалити не можна. Позиції колонок нормалізуються після обох операцій.

Створення картки відкриває локальну чернетку в бічній панелі й виконує POST лише після збереження. Кнопка в колонці одразу обирає її. Опис, пріоритет, дедлайн, чекліст і нагадування зберігаються в одній транзакції створення.

Пошук і фільтри виконуються у клієнті по snapshot власної дошки. Це свідоме рішення першого зрізу. Для великих дошок потрібні пагінація/серверний пошук; зараз snapshot містить і архівні картки.

## Email outbox та подальші повідомлення

Токен і лист потрапляють у базу в одній транзакції з реєстрацією/запитом відновлення. Випуск і використання email-токенів серіалізуються на рядку користувача. Відправлення відбувається поза транзакцією. Команда обробляє до 20 листів за запуск, перестає брати нові після 40 секунд, SMTP socket timeout 10 секунд, lease 120 секунд, до 8 спроб із exponential backoff до години. Це бюджет між повідомленнями; поточний SMTP-обмін може завершитися пізніше. Доставлений body стирається з outbox. Невідправлений лист містить secret URL і потребує захисту бази та backup.

Після аварії між SMTP send і підтвердженням можливий повторний лист: exactly-once для мережевої доставки не обіцяється. Усі спроби завершено: оператор перевіряє `attempts >= 8 AND delivered_at IS NULL`, не друкуючи body у публічні логи. Перед production додати спостереження за backlog/failed mail і періодичне прибирання старих token/rate-limit/delivered rows.

Міграція 002 додає розклад картки, `notification_preference` та окрему `notification_delivery`. PATCH/POST картки приймає `reminder: {at: UTC_timestamp|null, telegram: bool, email: bool}`; відсутність поля не змінює розклад, обидва false вимикають нагадування. Новий/змінений час має бути в майбутньому. Поля й події записуються в тій самій транзакції, що й картка. `app:notify:deliver` надсилає Telegram/email, повторно перевіряє актуальність і адресата, обробляє 429/403 і lease. Повна семантика, гарантії та обмеження — у [NOTIFICATIONS.md](NOTIFICATIONS.md).

## Джерела

- [Symfony 7.4 LTS](https://symfony.com/releases/7.4)
- [Symfony PasswordHasher](https://symfony.com/doc/7.4/security/passwords.html)
- [Telegram: перевірка Mini App initData](https://core.telegram.org/bots/webapps#validating-data-received-via-the-mini-app)
- [Telegram Stars](https://core.telegram.org/bots/payments-stars)

## Повтори й результати (7 грудня 2026)

Міграція 004 додає nullable system_key колонки з унікальністю (board_id,system_key), reminder_repeat_minutes (0/5/15/30/60) й delivery_count. Міграція 005 переносить незмінені старі «До роботи»/«Готово» в ролі new/done і додає відсутні ролі. Усі додаткові/перейменовані колонки та картки зберігаються; старе «У роботі» залишається додатковою колонкою. Нові дошки отримують рівно три системні колонки. SQL і PHP data migrations виконує один версійований механізм у транзакціях.

API reminder додає repeat_minutes; відсутність поля зберігає поточний інтервал, для нової картки — 0. Вимкнення обох каналів обнуляє інтервал. На переміщенні у done/failed черга скасовується; відновлення активного стану починає нове покоління. Custom-колонку з картками також можна видалити з перенесенням у результат — це зупиняє відповідні нагадування.

Telegram callback_data містить дію й випадковий delivery.id (менше 64 байтів). Доступ перевіряється через поточну identity, власника, verified email, приватний чат, доставлену подію й reminder_revision. Результат, task.version, board.revision і скасування обох каналів змінюються атомарно. Кнопки старого покоління не діють після нового розкладу, архівування або повернення до виконання.

## Календарні серії та email-результати

Міграція 006 додає task_series й унікальну пару task(series_id,occurrence_at). Генерація й редагування серій використовують той самий lock рядка дошки, що й картки. API recurrence та часові правила — [CALENDAR-AND-EMAIL.md](CALENDAR-AND-EMAIL.md). TaskResults об'єднує атомарну зміну результату для Telegram й email. POST /api/email-actions/preview і /confirm приймають обмежений підписаний токен; GET не змінює результат. MailTemplate створює HTML для всіх службових листів; MailOutbox додає текстову альтернативу та CID-зображення з FrogAssets. Галерея /frogs читає той самий manifest.
