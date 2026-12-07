# Спільна бібліотека жаб

Каталог — `/frogs`, у налаштуваннях акаунта є посилання «Бібліотека жаб». Джерело метаданих: `public/assets/frogs/manifest.json`; серверний доступ — FrogAssets::get(id). Не дублюйте файли для кожного нового місця використання. Старі URL зеленого знака й жовтої жаби залишені сумісними з уже надісланими повідомленнями.

| ID | Файл відносно public | Призначення |
|---|---|---|
| green-coffee | assets/frog-coffee.png | Основний зелений знак із кавою |
| yellow-fat | assets/fat-frog.png | Невиконання завдання |
| yellow-breathing | assets/fat-frog-breathing.svg | Анімація завантаження |
| purple-recline-left | assets/frogs/purple-recline-left.png | Худюща фіолетова з рожевими плямками, голова ліворуч; футер листів |
| purple-recline-right | assets/frogs/purple-recline-right.png | Та сама лежача поза в інший бік |
| purple-coffee-left | assets/frogs/purple-coffee-left.png | Голова ліворуч, тримає чашку кави |
| purple-coffee-right | assets/frogs/purple-coffee-right.png | Голова праворуч, тримає чашку кави |

Користувач попросив основну фіолетову ілюстрацію 7 грудня 2026, схвалив результат і додав варіант в інший бік та версії з кавою. Усі чотири прозорі PNG створено вбудованим imagegen. Перший — нова генерація; решта — окремі редагування першого зображення. CLI/API fallback і ручне перемальовування не використовувалися; прозорість оригіналів збережено. Шкіра фіолетова, плямки рожеві, характер вредний, тіло худе, поза горизонтальна лежача.

## Точний промпт першого зображення

Use case: illustration-story. A new transparent mascot illustration for the Ukrainian task planner EatTheFrog. Subject: a ridiculously SKINNY, lanky PURPLE FROG with clear bright PINK SPOTS on its purple skin, grumpy, sassy, unimpressed adult expression, half-lidded skeptical eyes, raised angular brow, long skinny arms and legs, skinny little body, no round fat belly. The frog is LYING RECLINED HORIZONTALLY in a lazy sardonic pose, stretched out along the footer of an email, one thin elbow on the ground, its head supported by that hand, the other hand draped across the floor, extremely long thin legs stretched comfortably sideways. Funny cantankerous character, not cute, not a baby, no smiling. Entire character in frame with transparent padding. Broad clean purple color shapes #7950b8 and pink spots #ed81be, pale lavender throat, thick dark charcoal-green #20312f outlines; simple flat illustrative visual family of EatTheFrog's grumpy green coffee frog and huge yellow frog. Strong readable silhouette for a 300px-wide email footer, landscape composition 2.5:1 or 3:1. One frog only, no accessories, no coffee, no objects, no lettering, no background, no background plane or shadow. True alpha transparency.

## Варіант праворуч

Edit target: the attached purple spotted reclining frog. Make an exact visual sibling facing the OPPOSITE horizontal direction: HEAD ON THE RIGHT, long skinny body and legs stretched to the LEFT. Mirror the whole reclining pose and skeptical grumpy face while preserving the same thin purple frog, pink spots, dark outlines, pale lavender throat, lazy elbow support, full body and transparent padding. No coffee or other objects. Same wide horizontal composition. Do not make cute. No text. Preserve true transparency.

## Із кавою, голова ліворуч

Edit target: the attached thin purple frog with pink spots. Preserve this exact grumpy adult mascot, head ON THE LEFT, skinny body and very long legs stretched to the RIGHT, reclining horizontal pose, face, colors, spots, outlines and transparent background. Change the free arm so the frog HOLDS A SMALL WHITE CUP OF COFFEE in its hand, in front of its chest, clearly visible with dark coffee surface and a subtle simple steam curl. Its other hand still supports its head while reclining. A convincing bent thin arm and hand gripping the cup; not floating. Single white cup, no text or other objects. Keep entire feet and head in frame. True alpha transparency.

## Із кавою, голова праворуч

Edit target: the attached thin purple frog with pink spots. Make the opposite-direction sibling: HEAD ON THE RIGHT, skinny body and very long legs stretched to the LEFT. Preserve the same grumpy skeptical adult face, purple color, pink spots, dark outlines, pale lavender throat, lazy reclining pose and transparent background. The free hand HOLDS A SMALL WHITE CUP OF COFFEE in front of the chest, with visible dark coffee and simple steam curl. Other elbow supports its head. Hand gripping the cup, not floating. Full character in frame, wide horizontal composition, no text or other objects, not cute. True alpha transparency.
