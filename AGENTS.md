# З'їжЖабу / EatTheFrog

## Task results and reminders

- Every new board starts with three system columns: `Нова Жаба` (`new`), `Жабу З'їджено` (`done`), `Занадто Жирна Жаба` (`failed`). Never infer behavior from editable titles or position; use `system_key`. System columns cannot be deleted. Additional custom columns remain deletable.
- Recurring task reminders support 5/15/30/60 minutes, plus one-time reminders. Either result column, archiving or disabling reminders stops delivery. Moving back to an active column starts a fresh reminder generation; old Telegram buttons must stay inactive.
- The user requested the exact result labels above on 7 December 2026. Preserve them in board defaults and Telegram actions. The large yellow grumpy frog and breathing loader are documented in `docs/FAT-FROG.md`.
- Calendar task series are separate from repeating reminders. The user explicitly chose calendar generation: a new independent card each period even if the previous card is unfinished; preserve all history. Completing, failing or archiving one occurrence must not stop its series. Stop a series only through explicit recurrence settings.
- Email result links are limited signed capabilities, not account login links. Keep tokens in URL fragments, require an explicit CSRF-protected POST confirmation, and reject old reminder generations. GET/preview must never change a result.
- Reusable frog assets are indexed in `public/assets/frogs/manifest.json`; use stable asset IDs. Gallery: `/frogs`. Purple variants and exact imagegen prompts are in `docs/FROG-LIBRARY.md`.

For user-facing text and feature naming, read `docs/VOICE-AND-NAMING.md` and `docs/BRAND.md`.

- A frog is a necessary task the person resists starting; it can be short and easy. Keep this meaning in headlines, onboarding and future feature names.
- Preserve the brand spelling `З'їжЖабу` / `EatTheFrog`.
- Use clear action/object labels for controls, settings, errors and security. Put the brand voice in supporting copy.
- Proposed future names in the guide do not authorize implementing those features or imply that they exist.
- Keep user-written board/column/task titles and stored technical identifiers intact when editing brand text.

## Future telephone reminders

- On 7 December 2026 the user ruled out Telegram calls and requested future automatic telephone calls that read a task reminder aloud. Candidates are Twilio, Plivo, Telnyx, Vonage or another provider; none has been chosen.
- The user then clarified: no provider account or number exists yet, and asked only to remember this for the future. Defer implementation and activation until the user resumes this feature. Existing channels remain Telegram text and email.
- Preserve the plan, Polish consent/privacy research and draft wording in `docs/PHONE-REMINDERS-PLAN.md`. Recheck current law, provider requirements and prices before implementation; do not treat the draft as a completed legal review or an enabled feature.

## Telegram access

- The user found the old account-password prompt misleading as a request for their Telegram password. Connection now uses the existing verified website session plus explicit confirmation in the bot's private chat, without another password prompt.
- Label email-login credentials as the planner's password. Never request Telegram passwords or Telegram login codes on the site.
- Repeat website login can use an already linked Telegram through a browser-bound, single-use chat confirmation. Keep initial website registration and verified email; do not silently create or merge accounts from Telegram profiles.
- BotFather Login / OpenID Connect can later add native Telegram website login but is not configured. Direct Link metadata opens the Mini App and is separate from website login. See `docs/NOTIFICATIONS.md`.

## GitHub

- Personal repository: `https://github.com/Roman-Gal/Eat-The-Frog-Taskmaster` (`origin`).
- The user requested that work on this project also be pushed to GitHub. Commit completed changes and push the working branch to its configured upstream, unless the user asks for local-only work.
- Keep author email `roman.halaiko@gmail.com` configured locally for this repository. Preserve published history; use ordinary pushes.
- Keep production secrets, `.env.local`, SSH keys, databases and runtime data outside Git. On 7 December 2026 the user explicitly chose to keep this repository public and authorized pushing the completed onboarding/reminder code and documentation publicly. Preserve that visibility unless the user requests a change.
