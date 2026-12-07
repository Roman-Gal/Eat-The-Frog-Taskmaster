# Велика жовта жаба

Користувач 7 грудня 2026 запросив смішну вредну велику жирну жабу для результату «Занадто Жирна Жаба» і анімоване дихання для loader: міхур під головою має роздуватися й здуватися.

Ілюстрація створена вбудованим `image_gen`; CLI/API fallback не використовувався. Оригінальну прозорість PNG збережено. Основний зелений логотип із кавою залишається окремим знаком.

- Статична ілюстрація: `public/assets/fat-frog.png` — використовується в Telegram sendPhoto та порожній колонці результату.
- Самостійна анімована картинка: `public/assets/fat-frog-breathing.svg` — вбудовує PNG без зовнішніх залежностей; плавно збільшує область міхура під підборіддям, цикл 2,6 секунди. Тіло й обличчя нерухомі. Використовується при початковому завантаженні й збереженні.
- Для `prefers-reduced-motion` завантажується статична версія; у SVG також є власний режим без руху.
- Відтворювана збірка анімації: `python tools/build-frog-loader.py`. Вона не змінює растрову ілюстрацію.

## Промпт, переданий вбудованому imagegen

Use case: illustration-story. Create a new transparent PNG mascot asset for the Ukrainian task planner EatTheFrog. Subject: one extremely round, oversized FAT YELLOW FROG, grumpy, sassy, cantankerous and funny, unmistakably an adult unamused frog, half-lidded skeptical eyes, one angular raised brow, crooked disapproving mouth. A seated full-body frog with absurdly wide belly and little feet, mustard-yellow skin, amber shading, dark charcoal-green #20312f thick crisp outlines. Flat clean graphic illustration in the same visual family as the planner's grumpy green coffee frog: broad clear color areas, no photographic texture, no gradients or speckles. Key feature: a clearly defined pale golden rounded vocal throat sac DIRECTLY BELOW THE CHIN and ABOVE the enormous belly, front facing, centered and fully visible, so it can later gently inflate and deflate in a loading animation. Keep face and body distinct from that sac. Two tiny forearms resting at sides of belly, no objects, no cup. Centered symmetrical compact silhouette, ample transparent padding around the character, full feet in frame. Mood: 'too big a frog to tackle today', comically unimpressed, not cute, not a baby, not horror. No lettering, no background, no shadow plane. True alpha transparency. Single character single frame.
