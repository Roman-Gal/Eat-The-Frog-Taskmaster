# З'їжЖабу / EatTheFrog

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

## GitHub

- Personal repository: `https://github.com/Roman-Gal/Eat-The-Frog-Taskmaster` (`origin`).
- The user requested that work on this project also be pushed to GitHub. Commit completed changes and push the working branch to its configured upstream, unless the user asks for local-only work.
- Keep author email `roman.halaiko@gmail.com` configured locally for this repository. Preserve published history; use ordinary pushes.
- Keep production secrets, `.env.local`, SSH keys, databases and runtime data outside Git. On 7 December 2026 the user explicitly chose to keep this repository public and authorized pushing the completed onboarding/reminder code and documentation publicly. Preserve that visibility unless the user requests a change.
