# З'їжЖабу / EatTheFrog

Назва, задана користувачем 3 грудня 2026: **З'їжЖабу (EatTheFrog)**. Вона замінює початкову робочу назву «Плин». Внутрішні ідентифікатори застосунку, домену, cookie, бази й workspace не перейменовуються, щоб зміна бренду не зачіпала дані або активні сесії.

Сенс назви: жаба — потрібна справа, до якої морально важко взятися, навіть якщо вона проста й коротка. Опорний рядок: **«Спочатку жаба. Потім чайочок.»** Правила текстів, неймінгу й приклади майбутніх назв — у [VOICE-AND-NAMING.md](VOICE-AND-NAMING.md).

## Візуальна основа

Джерела — локальний `work-look/assets/styles/brand.css`, `fonts.css` і компоненти `app.css`. WorkLook не змінювався.

| Роль | Значення |
|---|---|
| Акцент | `#087f60` |
| Основний текст | `#20312f` |
| Другорядний текст | `#75817f` |
| Світлий зелений | `#edf7f1` |
| Рамки | `#e3e9e6` |
| Фон | `#f6f8f6` |
| Поверхня | `#ffffff` |
| Шрифт | Zakon Text, Georgia, serif |

Шрифти скопійовано у `public/fonts/zakon` без конвертації чи модифікації. Разом з ними збережено оригінальний NOTICE.txt з походженням і умовами використання. Шрифти обслуговуються з власного домену.

## Логотип

Фінальний файл: `public/assets/frog-coffee.png`, прозорий PNG. Один знак використовується в бренді, мобільній навігації, екрані входу, порожньому просторі, завантаженні та favicon. Словесна частина набрана живим текстом, а не вбудована в картинку.

Користувач уточнив характер: **вредна, не симпатична**. Ознаки: примружені очі, скептичний погляд, перекошена незадоволена паща, чашка кави. Без дитячої миловидності. Фінальний знак створено вбудованим imagegen як редагування першого варіанта; CLI/API fallback не використовувався.

Фінальний prompt, переданий imagegen (разом із першим варіантом як edit target):

> Edit this frog-with-coffee logo. This is the edit target. The user corrected the brief: the frog must be GRUMPY, SASSY, CANTANKEROUS, mischievously unamused, not cute or sweet. Keep the same single frog, coffee cup, compact upper-body composition, emerald #087f60 and dark #20312f/pale sage #edf7f1 palette and transparent background. Change the facial character decisively: heavily half-lidded narrowed eyes with a sharp sideways skeptical stare, one slightly raised angular brow, a small asymmetric disdainful crooked mouth, like an ill-tempered adult who needs coffee before dealing with your procrastination. No welcoming smile, no big doe eyes, no sparkling puppy eyes, no innocent baby face. Funny and memorable dry attitude, still appropriate as a tasteful productivity app mascot; do not make horror/monstrous/violent. Simplify to flat clean broad color areas, bold crisp outlines and readable silhouette, avoid gradients and speckled texture. Keep the clearly recognizable white coffee cup and simple steam. No lettering, no background shape, no added objects. Preserve actual alpha transparency.

## Де оновлено назву

Інтерфейс вебу й Mini App, metadata/title, favicon, стани завантаження, теми листів підтвердження/відновлення, display name бота та текст його menu button. Telegram username залишається `@MiniCrmTelegramBot`.
