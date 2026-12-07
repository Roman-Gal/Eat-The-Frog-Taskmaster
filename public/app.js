import { wallTime, wallCandidates } from '/time.mjs';

const root = document.querySelector('#root');
const modal = document.querySelector('#modal');
const toastEl = document.querySelector('#toast');
const h = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const tg = window.Telegram?.WebApp;
const inTelegram = Boolean(tg?.initData);
const state = { browserLogin: null, user: null, csrf: '', token: '', boards: [], board: null, query: '', priority: '', deadline: '', archive: false, saving: false, error: '', mode: 'login', editor: null };
let toastTimer;
let resetToken = '';
let deepTask = '';

async function api(path, method = 'GET', body, signed = false) {
  const headers = { 'Accept': 'application/json' };
  if (body !== undefined) headers['Content-Type'] = 'application/json';
  if (state.token && !signed) headers.Authorization = `Bearer ${state.token}`;
  else if (method !== 'GET' && !signed) headers['X-CSRF-Token'] = state.csrf;
  let response;
  try { response = await fetch('/api' + path, { method, headers, body: body === undefined ? undefined : JSON.stringify(body), credentials: state.token || signed ? 'omit' : 'same-origin' }); }
  catch { throw new Error('Немає зв’язку з сервером. Зміни ще не збережено.'); }
  let data;
  try { data = await response.json(); } catch { throw new Error('Сервер повернув неочікувану відповідь. Спробуйте ще раз.'); }
  if (!response.ok) {
    const error = new Error(data.error || 'Не вдалося завершити дію.');
    error.status = response.status;
    error.data = data;
    if (response.status === 401 && state.user) toast(inTelegram ? 'Сесія завершилася. Закрийте й відкрийте Mini App знову.' : 'Сесія завершилася. Оновіть сторінку та увійдіть знову.');
    throw error;
  }
  if (data.csrf) state.csrf = data.csrf;
  return data;
}
function toast(message, undo) {
  clearTimeout(toastTimer);
  toastEl.replaceChildren(document.createTextNode(message));
  if (undo) { const b = document.createElement('button'); b.textContent = 'Скасувати'; b.onclick = () => { toastEl.hidden = true; undo(); }; toastEl.append(b); }
  toastEl.hidden = false;
  toastTimer = setTimeout(() => { toastEl.hidden = true; }, undo ? 12000 : 7000);
}
function saveStatus(text, error = false) {
  document.querySelectorAll('.save-state').forEach(el => { el.textContent = text; el.dataset.state = error ? 'error' : 'ok'; el.classList.toggle('is-loading', text === 'Зберігаємо…'); });
}
async function change(action, { close = false } = {}) {
  if (state.saving) return;
  state.saving = true;
  saveStatus('Зберігаємо…');
  modal.querySelectorAll('button[type=submit]').forEach(x => { x.disabled = true; });
  try {
    const result = await action();
    if (result?.columns) acceptBoard(result);
    state.error = '';
    if (close) modal.close();
    saveStatus('Усі зміни збережено');
    return result;
  } catch (error) {
    saveStatus('Не збережено', true);
    const slot = modal.open ? modal.querySelector('.error') : null;
    if (slot) {
      slot.textContent = error.message;
      if (error.status === 409 && state.editor?.id && modal.querySelector('#task-form')) {
        const reload = document.createElement('button');
        reload.type = 'button'; reload.textContent = 'Відкрити актуальну версію';
        reload.onclick = async () => { await refresh(); openEditor(state.editor.id); };
        slot.append(document.createElement('br'), reload);
      }
    } else toast(error.message);
    return null;
  } finally { state.saving = false; modal.querySelectorAll('button[type=submit]').forEach(x => { x.disabled = false; }); }
}
function acceptBoard(board) {
  state.board = board;
  const i = state.boards.findIndex(x => x.id === board.id);
  if (i < 0) state.boards.push({ id: board.id, title: board.title }); else state.boards[i].title = board.title;
  renderApp();
}
const logo = `<div class="brand" aria-label="З'їжЖабу — EatTheFrog"><img class="brand-mark" src="/assets/frog-coffee.png" width="48" height="48" alt=""><span class="brand-type"><strong>З'їжЖабу</strong><small>EatTheFrog</small></span></div>`;
function renderAuth() {
  const register = state.mode === 'register', forgot = state.mode === 'forgot', reset = state.mode === 'reset';
  const title = register ? 'Створити акаунт З’їжЖабу' : forgot ? 'Відновлення пароля' : reset ? 'Новий пароль планера' : 'Увійти в З’їжЖабу';
  root.innerHTML = `<div class="auth-layout"><aside class="auth-intro">${logo}<div><h1>Спочатку жаба.<br><em>Потім чайочок.</em></h1><p>Жаба — це потрібна справа, до якої ніяк не зберетеся. Вона може бути простою й короткою. Як душ перед сном, коли вже вмостилися на дивані.</p><figure class="auth-mascot" aria-hidden="true"><img src="/assets/frog-coffee.png" width="230" height="230" alt=""><figcaption class="mascot-caption">Зробили справу.<br>Можна видихнути.</figcaption></figure></div><div class="footer-note">З'їжЖабу · EatTheFrog · У браузері та Telegram.</div></aside><main class="auth-main"><div class="auth-box"><h1>${title}</h1><p class="muted small">${register ? 'Створіть акаунт за email, підтвердьте пошту та підключіть Telegram для нагадувань.' : forgot ? 'Надішлемо посилання на вашу пошту.' : reset ? 'Встановіть пароль від 12 символів.' : 'Увійдіть за email і паролем планера або через уже підключений Telegram.'}</p>${!forgot && !reset ? '<p class="auth-concept">Ваша «жаба» — справа, яку треба зробити, але не хочеться. З неї й почніть.</p>' : ''}<form id="auth-form" class="stack"><div class="error" role="alert"></div>${reset ? '' : '<label>Email<input name="email" type="email" required maxlength="254" autocomplete="email" placeholder="you@example.com"></label>'}${forgot ? '' : `<label>${register ? 'Створіть пароль для планера' : reset ? 'Новий пароль планера' : 'Пароль планера'}<input name="password" type="password" required minlength="${register || reset ? '12' : '1'}" maxlength="1024" autocomplete="${register || reset ? 'new-password' : 'current-password'}" placeholder="${register || reset ? 'Щонайменше 12 символів' : 'Пароль від З’їжЖабу'}"></label>`}<button type="submit" class="primary">${register ? 'Створити акаунт' : forgot ? 'Надіслати посилання' : reset ? 'Зберегти пароль' : 'Увійти'}</button></form><p class="field-note">Пароль планера ви створюєте на цьому сайті. Пароль і коди входу в Telegram тут не потрібні.</p>${!register && !forgot && !reset ? '<div class="auth-alternative"><span>або</span><button type="button" id="telegram-login">Увійти через Telegram</button><p class="field-note">Для акаунта, до якого ви вже підключили Telegram. Підтвердження — у чаті бота.</p></div>' : ''}<div class="auth-foot">${register || forgot || reset ? 'Уже маєте акаунт? <button class="quiet" data-auth="login">Увійти</button>' : 'Вперше тут? <button class="quiet" data-auth="register">Створити акаунт</button>'}</div>${!register && !forgot && !reset ? '<button class="quiet muted" data-auth="forgot">Не пам’ятаю пароль</button>' : ''}${document.body.dataset.development === 'true' ? '<p class="footer-note">Локальна версія: листи доступні в var/mail після запуску app:mail:deliver.</p>' : ''}</div></main></div>`;
  root.querySelector('#telegram-login')?.addEventListener('click', startTelegramLogin);
  if (state.authNotice) {
    const notice = document.createElement('p'); notice.className = 'auth-notice'; notice.setAttribute('role', 'status'); notice.textContent = state.authNotice;
    root.querySelector('#auth-form').before(notice);
  }
  const alternative = root.querySelector('.auth-alternative');
  if (alternative) alternative.before(root.querySelector('.auth-foot'));
  root.querySelectorAll('[data-auth]').forEach(b => b.onclick = () => { state.authNotice = ''; state.mode = b.dataset.auth; renderAuth(); });
  document.querySelector('#auth-form').onsubmit = async event => {
    event.preventDefault();
    const form = event.target, button = form.querySelector('[type=submit]');
    button.disabled = true; form.querySelector('.error').textContent = '';
    const values = Object.fromEntries(new FormData(form));
    try {
      if (forgot) { const data = await api('/forgot-password', 'POST', values); toast(data.message); state.mode = 'login'; renderAuth(); }
      else if (reset) { await api('/reset-password', 'POST', { password: values.password, token: resetToken }); resetToken = ''; toast('Пароль змінено. Увійдіть з новим паролем.'); state.mode = 'login'; renderAuth(); }
      else { const data = await api(register ? '/register' : '/login', 'POST', values); state.authNotice = ''; state.user = data.user; await loadBoards(); }
    } catch (e) { form.querySelector('.error').textContent = e.message; }
    finally { button.disabled = false; }
  };
}
async function loadBoards() {
  if (!state.user.ready) { renderOnboarding(); return; }
  const data = await api('/boards'); state.boards = data.boards;
  state.board = state.boards.length ? await api('/boards/' + state.boards[0].id) : null;
  if (deepTask) {
    for (const board of state.boards) {
      const snapshot = board.id === state.board?.id ? state.board : await api('/boards/' + board.id);
      if (snapshot.tasks.some(t => t.id === deepTask)) { state.board = snapshot; break; }
    }
  }
  renderApp();
  if (deepTask) { openEditor(deepTask); deepTask = ''; }
}
function websiteHandoff(title = 'Спочатку прив’яжіть акаунт на сайті') {
  root.innerHTML = `<main class="onboarding"><section class="setup-card">${logo}<h1>${h(title)}</h1><p>Зареєструйтеся або увійдіть на сайті. Підтвердьте email і натисніть «Підключити Telegram». У чаті бота натисніть Start / «Розпочати» та підтвердьте підключення. Потім поверніться на сайт. Пароль Telegram не потрібен.</p><p class="muted">Після цього відкрийте Mini App знову — тут будуть ті самі дошки й завдання.</p><a class="button-link" id="open-website" href="${h(document.body.dataset.appUrl)}" target="_blank" rel="noopener noreferrer">Відкрити сайт</a><button id="retry-telegram">Я вже прив’язав акаунт</button></section></main>`;
  document.querySelector('#open-website').onclick = e => { if (tg?.openLink) { e.preventDefault(); tg.openLink(document.body.dataset.appUrl); } };
  document.querySelector('#retry-telegram').onclick = () => location.reload();
}
function renderOnboarding() {
  if (inTelegram) { websiteHandoff('Завершіть налаштування на сайті'); return; }
  root.innerHTML = `<main class="onboarding"><section class="setup-card">${logo}<h1>Ще два кроки до ваших дошок</h1><p class="muted">${h(state.user.email)}. Пошта підтверджує ваш акаунт, а бот нагадує про обрані завдання.</p><ol class="setup-steps"><li><h2>Увійдіть на сайт <span class="step-done">Готово</span></h2></li><li><h2>Підтвердьте email ${state.user.verified ? '<span class="step-done">Готово</span>' : ''}</h2><p>Відкрийте посилання в листі. Воно підтверджує, що пошта належить вам.</p>${!state.user.verified ? '<button id="resend-email">Надіслати лист ще раз</button> <button id="refresh-setup">Я підтвердив email</button>' : ''}</li><li><h2>Підключіть бота в Telegram</h2><p>Відкрийте чат, натисніть Start / «Розпочати» та підтвердьте підключення. Поверніться на сайт — дошки відкриються автоматично. Пароль Telegram не потрібен.</p>${state.user.verified ? '<form id="link-form" class="stack"><button type="submit" class="primary">Підключити Telegram</button></form><div id="link-details" aria-live="polite"></div><button id="check-link" type="button">Я вже підтвердив у чаті</button>' : '<p class="field-note">Спочатку підтвердьте email.</p>'}</li></ol><div class="error" role="alert"></div><button class="quiet" id="setup-logout">Вийти з акаунта</button></section></main>`;
  document.querySelector('#resend-email')?.addEventListener('click', async e => { e.target.disabled = true; try { toast((await api('/resend-verification', 'POST', {})).message); } catch (error) { toast(error.message); } finally { e.target.disabled = false; } });
  document.querySelector('#refresh-setup')?.addEventListener('click', async () => { try { state.user = (await api('/session')).user; if (state.user) await loadBoards(); else renderAuth(); } catch (e) { toast(e.message); } });
  document.querySelector('#setup-logout').onclick = actions.logout;
  bindTelegramLink(root);
}
let linkChecking = false;
async function checkTelegramLink(scope, quiet = false) {
  if (linkChecking) return;
  linkChecking = true;
  try {
    const p = (await api('/telegram/link/status')).pending;
    if (p?.approved_at) { await api('/telegram/link/confirm', 'POST', {}); state.user = (await api('/session')).user; await loadBoards(); toast('Telegram підключено. Нагадування обирайте в картках завдань.'); return; }
    if (!p?.telegram_id) { if (!quiet) toast('Запит ще не отримано. Відкрийте посилання прив’язки в Telegram.'); return; }
    if (p.browser_code && !p.approved_at) { if (!quiet) toast('У чаті бота натисніть «Так, підключити Telegram», а потім поверніться сюди.'); return; }
    const details = scope.querySelector('#link-details');
    if (!details || details.dataset.telegram === p.telegram_id) return;
    details.dataset.telegram = p.telegram_id;
    details.innerHTML = `<div class="link-details"><p>Прив’язати <strong>${h(p.telegram_name)}</strong><br>Telegram ID: ${h(p.telegram_id)}?</p><button id="confirm-link" class="primary">Так, це мій Telegram</button><p class="field-note">Якщо це інша людина, створіть нове посилання.</p></div>`;
    details.querySelector('#confirm-link').onclick = async e => {
      e.target.disabled = true;
      try { await api('/telegram/link/confirm', 'POST', {}); state.user = (await api('/session')).user; if (modal.open) modal.close(); await loadBoards(); toast('Telegram прив’язано. Тепер відкрийте Mini App знову.'); }
      catch (error) { toast(error.message); e.target.disabled = false; }
    };
  } catch (e) { if (!quiet) toast(e.message); }
  finally { linkChecking = false; }
}
let telegramLoginTimer;
let telegramLoginChecking = false;
let telegramLoginFinishing = false;
async function startTelegramLogin(event) {
  const button = event.currentTarget; button.disabled = true;
  try {
    const request = await api('/telegram/browser-login', 'POST', {});
    showDialog(`${dialogHead('Вхід через Telegram')}<p>Відкрийте чат бота, натисніть Start / «Розпочати» та підтвердьте власний запит входу.</p><p>Код для звірки: <strong class="browser-code">${h(request.browserCode)}</strong></p><a class="button-link" href="${h(request.url)}" target="_blank" rel="noopener noreferrer">Відкрити чат Telegram</a><p class="field-note">Повертайтеся в цей самий браузер. Вхід завершиться автоматично. Посилання діє 10 хвилин. Пароль і код входу в Telegram на сайті не потрібні.</p><p id="telegram-login-state" role="status">Чекаємо на підтвердження в чаті…</p><p class="small muted">Якщо Telegram ще не підключено: закрийте це вікно, створіть акаунт або увійдіть за email, а потім підключіть бота.</p><button type="button" data-close>Скасувати вхід</button>`);
    state.browserLogin = request;
    clearInterval(telegramLoginTimer); telegramLoginTimer = setInterval(pollTelegramLogin, 2000);
  } catch (error) { toast(error.message); }
  finally { button.disabled = false; }
}
async function pollTelegramLogin() {
  const pending = state.browserLogin;
  if (!pending || telegramLoginChecking || document.hidden) return;
  telegramLoginChecking = true;
  try {
    const result = await api('/telegram/browser-login/status');
    if (state.browserLogin !== pending) return;
    if (result.state === 'approved') {
      telegramLoginFinishing = true;
      modal.querySelectorAll('[data-close]').forEach(button => { button.disabled = true; });
      const signedIn = await api('/telegram/browser-login/finish', 'POST', { challengeId: pending.challengeId });
      if (state.browserLogin !== pending) return;
      state.browserLogin = null; clearInterval(telegramLoginTimer);
      state.user = signedIn.user; modal.close(); await loadBoards(); toast('Ви увійшли через Telegram.');
    } else if (result.state === 'unlinked') {
      state.browserLogin = null; clearInterval(telegramLoginTimer); modal.close();
      state.mode = 'register'; state.authNotice = 'Цей Telegram ще не підключено. Створіть акаунт планера за email, підтвердьте пошту та натисніть «Підключити Telegram». Якщо акаунт уже є — оберіть «Увійти» нижче.';
      renderAuth();
    } else if (result.state !== 'pending') {
      clearInterval(telegramLoginTimer);
      document.querySelector('#telegram-login-state').textContent = result.state === 'cancelled' ? 'Запит відхилено або скасовано. Закрийте вікно й почніть знову.' : 'Час очікування минув. Закрийте вікно й почніть знову.';
    }
  } catch (e) { if (state.browserLogin === pending) { clearInterval(telegramLoginTimer); document.querySelector('#telegram-login-state').textContent = e.message; } }
  finally { telegramLoginChecking = false; telegramLoginFinishing = false; modal.querySelectorAll('[data-close]').forEach(button => { button.disabled = false; }); }
}
function cancelTelegramLogin() {
  const pending = state.browserLogin; state.browserLogin = null; clearInterval(telegramLoginTimer);
  if (pending) api('/telegram/browser-login/cancel', 'POST', { challengeId: pending.challengeId }).catch(() => {});
}
modal.addEventListener('cancel', event => { if (telegramLoginFinishing) event.preventDefault(); else cancelTelegramLogin(); });
modal.addEventListener('close', cancelTelegramLogin);
function bindTelegramLink(scope) {
  scope.querySelector('#link-form')?.addEventListener('submit', async e => {
    e.preventDefault(); const button = e.target.querySelector('button'); button.disabled = true;
    try {
      const result = await api('/telegram/link', 'POST', {});
      const details = scope.querySelector('#link-details'); delete details.dataset.telegram;
      details.innerHTML = `<div class="link-details"><p>Звірте код у боті: <strong class="browser-code">${h(result.browserCode)}</strong></p><p>1. Відкрийте чат і натисніть Start / «Розпочати».<br>2. Натисніть «Так, підключити Telegram».<br>3. Поверніться на цю сторінку.</p><a class="button-link" href="${h(result.url)}" target="_blank" rel="noopener noreferrer">Відкрити Telegram</a><p class="field-note">Посилання діє 10 хвилин. Сторінка завершить підключення автоматично після вашого підтвердження в чаті.</p></div>`;
    } catch (error) { toast(error.message); }
    finally { button.disabled = false; }
  });
  scope.querySelector('#check-link')?.addEventListener('click', () => checkTelegramLink(scope));
  checkTelegramLink(scope, true);
}
function requestTelegramMessages(button) {
  if (!tg?.requestWriteAccess || tg.isVersionAtLeast && !tg.isVersionAtLeast('6.9')) { if (tg?.openTelegramLink) tg.openTelegramLink(document.body.dataset.botUrl); else window.open(document.body.dataset.botUrl, '_blank', 'noopener'); toast('Відкрийте бота й натисніть Start, щоб дозволити повідомлення.'); return; }
  button.disabled = true;
  tg.requestWriteAccess(async allowed => {
    button.disabled = false;
    if (!allowed) { toast('Дозвіл не надано. Планер продовжує працювати.'); return; }
    if (!state.user) { toast('Дозвіл на повідомлення надано. Завершіть прив’язку в браузері.'); return; }
    try { const p = await api('/notification-settings'); await api('/notification-settings', 'PATCH', { ...p, telegramPaused: false }); const checkbox = document.querySelector('[name=telegramPaused]'); if (checkbox) checkbox.checked = false; toast('Повідомлення Telegram дозволено. Нагадування обирайте в картках.'); } catch (e) { toast(e.message); }
  });
}
function renderApp() {
  const b = state.board;
  const previousScroll = document.querySelector('#kanban')?.scrollLeft || 0;
  root.innerHTML = `<div class="app-shell"><aside class="sidebar">${logo}<p class="workspace-label">Особистий простір</p><p class="eyebrow">Мої дошки</p><nav aria-label="Дошки">${state.boards.map(x => `<button class="nav-board ${x.id === b?.id ? 'active' : ''}" data-board="${h(x.id)}" ${x.id === b?.id ? 'aria-current="page"' : ''}><span class="board-icon" aria-hidden="true">▥</span><span>${h(x.title)}</span></button>`).join('')}<button class="nav-board muted" data-action="create-board">＋ Нова дошка</button></nav><div class="sidebar-footer"><div class="account-mini"><span class="avatar">${h(state.user.email[0].toUpperCase())}</span><span class="email" title="${h(state.user.email)}">${h(state.user.email)}</span></div><button class="quiet muted" data-action="settings">Налаштування акаунта</button><button class="quiet muted" data-action="logout">Вийти</button></div></aside><main class="workspace-main"><header class="topbar"><span class="desktop-crumb">Особистий простір <span aria-hidden="true"> / </span> <strong>${h(b?.title || 'Мої дошки')}</strong></span><div class="mobile-board"><img class="mobile-brand" src="/assets/frog-coffee.png" width="32" height="32" alt="З’їжЖабу"><select id="mobile-boards" aria-label="Оберіть дошку">${state.boards.map(x => `<option value="${h(x.id)}" ${x.id === b?.id ? 'selected' : ''}>${h(x.title)}</option>`).join('')}</select><button class="quiet" data-action="create-board" aria-label="Нова дошка">＋</button><button class="quiet" data-action="settings" aria-label="Налаштування">⚙</button></div><span class="save-state" aria-live="polite">Усі зміни збережено</span><button class="quiet small" data-action="refresh" aria-label="Оновити дані">Оновити</button></header>${!state.user.verified ? '<div class="verify-banner"><span>Підтвердьте email, щоб безпечно прив’язати Telegram.</span><button data-action="verify">Надіслати лист</button></div>' : ''}${b ? `<section class="main-head"><div class="title-row"><h1>${h(b.title)}</h1><button class="primary" data-action="add-task">＋ Додати завдання <span class="kbd">N</span></button></div><p class="board-subtitle">${h(new Intl.DateTimeFormat('uk-UA', { timeZone: state.user.timezone, weekday: 'long', day: 'numeric', month: 'long' }).format(new Date()))} · Почніть зі справи, яку відкладаєте.</p><div class="toolbar"><label class="search"><span aria-hidden="true">⌕</span><input id="search" type="search" aria-label="Пошук завдань" placeholder="Знайти завдання…" value="${h(state.query)}"></label><select id="priority-filter" aria-label="Фільтр пріоритету"><option value="">Пріоритет: усі</option><option value="high">Високий</option><option value="normal">Звичайний</option><option value="low">Низький</option></select><select id="due-filter" aria-label="Фільтр дедлайну"><option value="">Усі дедлайни</option><option value="today">Сьогодні</option><option value="overdue">Прострочені</option><option value="none">Без дедлайну</option></select><span class="spacer"></span><button class="quiet ${state.archive ? 'active' : ''}" data-action="archive-view" aria-pressed="${state.archive}">Архів</button><button class="quiet" data-action="board-menu" aria-label="Налаштування дошки">•••</button></div></section><section id="kanban" class="kanban" aria-label="Завдання дошки"></section>` : `<section class="empty-workspace"><div><div class="empty-symbol" aria-hidden="true"><img src="/assets/frog-coffee.png" width="100" height="100" alt=""></div><h1>Почніть із однієї справи</h1><p>Створіть дошку для своїх завдань. Додайте ту справу, яку треба зробити, але так хочеться відкласти.</p><button class="primary" data-action="create-board">＋ Створити першу дошку</button></div></section>`}</main></div>`;
  root.querySelectorAll('[data-board]').forEach(x => x.onclick = () => selectBoard(x.dataset.board));
  root.querySelectorAll('[data-action]').forEach(x => x.onclick = () => actions[x.dataset.action]?.());
  document.querySelector('#mobile-boards')?.addEventListener('change', e => selectBoard(e.target.value));
  if (b) {
    document.querySelector('#priority-filter').value = state.priority;
    document.querySelector('#due-filter').value = state.deadline;
    document.querySelector('#search').oninput = e => { state.query = e.target.value; renderCards(); };
    document.querySelector('#priority-filter').onchange = e => { state.priority = e.target.value; renderCards(); };
    document.querySelector('#due-filter').onchange = e => { state.deadline = e.target.value; renderCards(); };
    renderCards();
    document.querySelector('#kanban').scrollLeft = previousScroll;
  }
}
function filteredTasks() {
  const today = wallTime(Date.now() / 1000, state.user.timezone).slice(0, 10);
  return state.board.tasks.filter(t => Boolean(t.archived_at) === state.archive && (!state.query || `${t.title} ${t.description}`.toLocaleLowerCase('uk').includes(state.query.toLocaleLowerCase('uk'))) && (!state.priority || t.priority === state.priority) && (!state.deadline || state.deadline === 'none' && t.due_at === null || state.deadline === 'overdue' && t.due_at !== null && t.due_at * 1000 < Date.now() || state.deadline === 'today' && t.due_at !== null && wallTime(t.due_at, state.user.timezone).startsWith(today)));
}
function renderCards() {
  const region = document.querySelector('#kanban'); if (!region) return;
  const tasks = filteredTasks();
  if (state.archive) {
    region.innerHTML = `<div class="archive-list">${tasks.length ? tasks.map(t => `<div class="archive-row"><div><strong>${h(t.title)}</strong><p class="small muted">${h(state.board.columns.find(c => c.id === t.column_id)?.title)}</p></div><button data-restore="${h(t.id)}">Відновити</button></div>`).join('') : '<p class="muted">В архіві поки немає завдань за цими фільтрами.</p>'}</div>`;
    region.querySelectorAll('[data-restore]').forEach(el => el.onclick = () => archiveTask(el.dataset.restore, false));
    return;
  }
  region.innerHTML = state.board.columns.map(c => {
    const cards = tasks.filter(t => t.column_id === c.id);
    return `<article class="column" data-column="${h(c.id)}"><div class="column-head"><h2><span class="column-mark" aria-hidden="true"></span><span class="column-title">${h(c.title)}</span>${c.system_key ? '<span class="system-column-mark" title="Системна колонка: видалення недоступне" aria-label="Системна колонка">🔒</span>' : ''}<span class="count">${cards.length}</span></h2><div class="column-head-actions"><button class="quiet column-drag-handle" type="button" draggable="true" data-drag-column="${h(c.id)}" aria-label="Перетягнути або налаштувати колонку ${h(c.title)}" title="Перетягніть, щоб змінити порядок">⠿</button><button class="quiet" data-column-menu="${h(c.id)}" aria-label="Налаштування колонки ${h(c.title)}">•••</button></div></div><div class="card-list">${cards.length ? cards.map(cardMarkup).join('') : `<p class="column-empty">${state.query || state.priority || state.deadline ? 'За цими фільтрами завдань немає.' : c.system_key === 'failed' ? '<img class="fat-frog-empty" src="/assets/fat-frog.png" alt="Вредна велика жовта жаба"><span>Не пішло цього разу? Можна повернутися з меншим першим кроком.</span>' : 'Тут почнеться наступний крок.<br>Додайте перше завдання.'}</p>`}</div><button class="quiet column-add-task" type="button" data-new-task="${h(c.id)}" aria-label="Додати завдання в колонку ${h(c.title)}">＋ Додати завдання</button></article>`;
  }).join('');
  region.querySelectorAll('[data-task]').forEach(el => {
    el.onclick = () => openEditor(el.dataset.task);
    el.ondragstart = e => { e.dataTransfer.setData('text/plain', el.dataset.task); e.dataTransfer.effectAllowed = 'move'; el.classList.add('dragging'); };
    el.ondragend = () => el.classList.remove('dragging');
  });
  region.querySelectorAll('[data-column-menu]').forEach(el => el.onclick = () => columnSettings(el.dataset.columnMenu));
  region.querySelectorAll('[data-drag-column]').forEach(el => {
    el.onclick = () => columnSettings(el.dataset.dragColumn);
    el.ondragstart = event => { event.stopPropagation(); event.dataTransfer.setData('application/x-etf-column', el.dataset.dragColumn); event.dataTransfer.effectAllowed = 'move'; el.closest('[data-column]').classList.add('column-dragging'); };
    el.ondragend = () => region.querySelectorAll('.column-dragging,.column-drag-over').forEach(column => column.classList.remove('column-dragging', 'column-drag-over'));
  });
  region.querySelectorAll('[data-new-task]').forEach(button => button.onclick = () => openEditor(null, button.dataset.newTask));
  region.querySelectorAll('[data-column]').forEach(el => {
    el.ondragover = e => { e.preventDefault(); e.dataTransfer.dropEffect = 'move'; el.classList.add(e.dataTransfer.types.includes('application/x-etf-column') ? 'column-drag-over' : 'drag-over'); };
    el.ondragleave = e => { if (!el.contains(e.relatedTarget)) el.classList.remove('drag-over', 'column-drag-over'); };
    el.ondrop = event => {
      event.preventDefault(); el.classList.remove('drag-over', 'column-drag-over');
      const columnId = event.dataTransfer.getData('application/x-etf-column');
      if (columnId) {
        if (columnId === el.dataset.column || !state.board.columns.some(c => c.id === columnId)) return;
        const remaining = state.board.columns.filter(c => c.id !== columnId);
        const index = remaining.findIndex(c => c.id === el.dataset.column);
        const rect = el.getBoundingClientRect();
        const beforeId = event.clientX < rect.left + rect.width / 2 ? el.dataset.column : remaining[index + 1]?.id || null;
        moveColumn(columnId, beforeId); return;
      }
      const id = event.dataTransfer.getData('text/plain');
      const task = state.board.tasks.find(t => t.id === id); if (!task) return;
      const target = event.target.closest('[data-task]')?.dataset.task;
      if (target === id) return;
      moveTask(id, el.dataset.column, target || null);
    };
  });
}
function cardMarkup(t) {
  const due = t.due_at === null ? '' : `<span class="due ${t.due_at * 1000 < Date.now() ? 'overdue' : ''}">${t.due_at * 1000 < Date.now() ? 'Прострочено · ' : '◷ '}${h(new Intl.DateTimeFormat('uk-UA', { timeZone: state.user.timezone, day: 'numeric', month: 'short' }).format(new Date(t.due_at * 1000)))}</span>`;
  return `<button class="task-card" draggable="true" data-task="${h(t.id)}"><h3>${h(t.title)}</h3>${t.description ? `<p class="card-description">${h(t.description)}</p>` : ''}${due || t.priority !== 'normal' || t.checklist.length ? `<div class="card-meta">${t.priority !== 'normal' ? `<span class="pill ${h(t.priority)}">${t.priority === 'high' ? 'Високий' : 'Низький'}</span>` : ''}${due}${t.checklist.length ? `<span class="check-count" aria-label="Виконано пунктів">☑ ${t.checklist.filter(i => i.checked).length}/${t.checklist.length}</span>` : ''}</div>` : ''}</button>`;
}
async function selectBoard(id) {
  try { state.board = await api('/boards/' + id); state.query = ''; state.archive = false; renderApp(); }
  catch (e) { toast(e.message); }
}
async function refresh() {
  const boardId = state.board?.id;
  const before = JSON.stringify([state.user, state.boards.map(b => [b.id, b.title])]);
  const [session, listing] = await Promise.all([api('/session'), api('/boards')]);
  if (!session.user) throw new Error('Сесія завершилася. Увійдіть знову.');
  const board = boardId ? await api('/boards/' + boardId) : null;
  // A background response must not change a board the user has since selected.
  if (state.board?.id !== boardId || state.saving || (board && state.board.revision > board.revision)) return;
  const changed = before !== JSON.stringify([session.user, listing.boards.map(b => [b.id, b.title])]) || board?.revision !== state.board?.revision;
  state.user = session.user; state.boards = listing.boards;
  if (board) state.board = board;
  if (changed) renderApp();
}
function showDialog(content, sheet = false) {
  if (modal.open) modal.close();
  modal.className = sheet ? 'sheet' : '';
  modal.innerHTML = content;
  modal.querySelectorAll('[data-close]').forEach(x => x.onclick = () => { if (!telegramLoginFinishing) { cancelTelegramLogin(); modal.close(); } });
  modal.showModal();
}
const dialogHead = title => `<div class="dialog-head"><h2 id="modal-title">${title}</h2><button type="button" class="quiet" data-close aria-label="Закрити">×</button></div>`;
function nameDialog(title, label, initial, max, callback) {
  showDialog(`${dialogHead(title)}<form id="name-form" class="stack"><div class="error" role="alert"></div><label>${label}<input name="title" maxlength="${max}" required value="${h(initial)}" autofocus></label><div class="form-actions"><button type="button" data-close>Скасувати</button><button class="primary" type="submit">Зберегти</button></div></form>`);
  document.querySelector('#name-form').onsubmit = e => { e.preventDefault(); change(() => callback(e.target.elements.title.value.trim()), { close: true }); };
}
function renameColumn(id) { const c = state.board.columns.find(c => c.id === id); nameDialog('Перейменувати колонку', 'Назва колонки', c.title, 80, title => api(`/boards/${state.board.id}/columns/${id}`, 'PATCH', { title })); }
async function moveColumn(id, beforeId, close = false, revision = state.board.revision) {
  const boardId = state.board.id;
  const result = await change(() => api(`/boards/${boardId}/columns/${id}/move`, 'POST', { revision, before_id: beforeId }), { close });
  if (result) { const column = document.querySelector(`[data-column="${id}"]`); column?.scrollIntoView({ block: 'nearest', inline: 'nearest', behavior: 'smooth' }); column?.querySelector('[data-column-menu]')?.focus({ preventScroll: true }); }
}
function columnSettings(id) {
  const board = state.board, column = board.columns.find(c => c.id === id); if (!column) return;
  const index = board.columns.findIndex(c => c.id === id);
  showDialog(`${dialogHead('Колонка «' + h(column.title) + '»')}<div class="error" role="alert"></div><p class="field-note">Позиція ${index + 1} з ${board.columns.length}. Зміни зберігаються одразу.</p><div class="stack"><button id="rename-column">Перейменувати колонку</button><div class="column-order-actions"><button id="column-left" ${index === 0 ? 'disabled' : ''}>← Ліворуч</button><button id="column-right" ${index === board.columns.length - 1 ? 'disabled' : ''}>Праворуч →</button></div><p class="field-note">На комп’ютері колонку також можна перетягнути за значок ⠿ біля назви.</p><button id="remove-column" class="danger" ${column.system_key || board.columns.length === 1 ? 'disabled' : ''}>Видалити колонку…</button>${column.system_key ? '<p class="field-note">Системна колонка. Її можна перейменувати або перемістити, але не видалити. Кнопки Telegram працюють за її призначенням.</p>' : ''}<button id="reload-columns" class="quiet">Оновити дані дошки</button></div>`);
  document.querySelector('#rename-column').onclick = () => renameColumn(id);
  document.querySelector('#column-left').onclick = () => moveColumn(id, board.columns[index - 1].id, true, board.revision);
  document.querySelector('#column-right').onclick = () => moveColumn(id, board.columns[index + 2]?.id || null, true, board.revision);
  document.querySelector('#remove-column').onclick = () => deleteColumnDialog(id);
  document.querySelector('#reload-columns').onclick = async () => { try { await refresh(); if (state.board.columns.some(c => c.id === id)) columnSettings(id); else modal.close(); } catch (e) { toast(e.message); } };
}
function deleteColumnDialog(id) {
  const board = state.board, column = board.columns.find(c => c.id === id); if (!column) return;
  if (column.system_key) { toast('Системну колонку не можна видалити.'); return; }
  const tasks = board.tasks.filter(t => t.column_id === id);
  const archived = tasks.filter(t => t.archived_at !== null).length;
  const targets = board.columns.filter(c => c.id !== id);
  showDialog(`${dialogHead('Видалити колонку?')}<p>Колонка «${h(column.title)}» зникне з дошки.</p><p class="field-note">${tasks.length ? `Завдань: ${tasks.length}, з них архівних: ${archived}. Усі завдання буде перенесено в обрану колонку. Їхні дані й нагадування збережуться.` : 'Колонка порожня. Завдань у ній немає.'}</p><form id="delete-column-form" class="stack"><div class="error" role="alert"></div>${tasks.length ? `<label>Перенести всі завдання до<select name="target" required><option value="">Оберіть колонку</option>${targets.map(c => `<option value="${h(c.id)}">${h(c.title)}</option>`).join('')}</select></label>` : ''}<div class="form-actions"><button type="button" data-close>Скасувати</button><button type="submit" class="danger" ${!targets.length ? 'disabled' : ''}>${tasks.length ? 'Перенести завдання й видалити колонку' : 'Видалити порожню колонку'}</button></div><button type="button" id="reload-delete-column" class="quiet">Оновити дані дошки</button></form>`);
  document.querySelector('#delete-column-form').onsubmit = async event => {
    event.preventDefault();
    await change(() => api(`/boards/${board.id}/columns/${id}`, 'DELETE', { revision: board.revision, target_column_id: event.target.elements.target?.value || null }), { close: true });
  };
  document.querySelector('#reload-delete-column').onclick = async () => { try { await refresh(); if (state.board.columns.some(c => c.id === id)) deleteColumnDialog(id); else modal.close(); } catch (e) { toast(e.message); } };
}
function openEditor(id = null, columnId = null) {
  if (!state.board) return;
  const isNew = id === null;
  const t = isNew ? { id: null, title: '', description: '', priority: 'normal', due_at: null, checklist: [], column_id: columnId || state.board.columns.find(c => c.system_key === 'new')?.id || state.board.columns[0]?.id, reminder: { at: null, telegram: false, email: false } } : state.board.tasks.find(t => t.id === id);
  if (!t || !state.board.columns.some(c => c.id === t.column_id)) return;
  state.editor = structuredClone(t);
  showDialog(`${dialogHead(isNew ? 'Нове завдання' : 'Деталі завдання')}<form id="task-form" class="stack"><div class="error" role="alert"></div><label>Назва<input name="title" value="${h(t.title)}" required maxlength="240" autofocus></label><label>Опис<textarea name="description" maxlength="10000" placeholder="Що варто пам’ятати?">${h(t.description)}</textarea></label><div class="fields-row"><label>Пріоритет<select name="priority"><option value="normal">Звичайний</option><option value="high">Високий</option><option value="low">Низький</option></select></label><label>Дедлайн<input name="due" type="datetime-local" max="2099-12-31T23:59" value="${h(wallTime(t.due_at, state.user.timezone))}"></label></div><p class="field-note">Часовий пояс: ${h(state.user.timezone)}. Змінити його можна в налаштуваннях.</p><label id="dst-choice" hidden>Цей час повторюється через перехід годинника<select name="dst"><option value="">Оберіть перше чи друге входження</option><option value="0">Перше входження</option><option value="1">Друге входження</option></select></label><div><h3>Чекліст</h3><div id="check-items" class="checklist-items"></div><button class="quiet small" type="button" id="add-check">＋ Додати пункт</button></div><label>Перемістити до…<select name="column">${state.board.columns.map(c => `<option value="${h(c.id)}">${h(c.title)}</option>`).join('')}</select></label><div class="order-controls" ${isNew ? 'hidden' : ''}><button type="button" id="task-up">На позицію вище</button><button type="button" id="task-down">На позицію нижче</button></div><p class="field-note" ${isNew ? 'hidden' : ''}>Переміщення та зміна порядку зберігаються кнопкою «Зберегти».</p><div class="form-actions"><button type="button" class="quiet danger" id="archive-task" ${isNew ? 'hidden' : ''}>Архівувати</button><button type="submit" class="primary">Зберегти</button></div></form>`, true);
  const form = document.querySelector('#task-form');
  const recurrence = t.recurrence;
  form.querySelector('#dst-choice').insertAdjacentHTML('beforebegin', `<fieldset class="reminder-fields"><legend>Повторення завдання</legend><label>Створювати нову картку<select name="taskFrequency"><option value="none">Не повторювати</option><option value="daily">Щодня</option><option value="weekly">Щотижня</option><option value="monthly">Щомісяця</option><option value="yearly">Щороку</option></select></label><p class="field-note">Кожен повтор — окрема картка в «Новій Жабі», навіть якщо попередня не виконана. Історія залишається. Для нової серії перша дата — майбутній дедлайн цієї картки.</p>${recurrence ? `<p class="field-note">${recurrence.next_at ? 'Наступний дедлайн: ' + h(new Intl.DateTimeFormat('uk-UA', { timeZone: recurrence.timezone, dateStyle: 'medium', timeStyle: 'short' }).format(new Date(recurrence.next_at * 1000))) + ' · ' + h(recurrence.timezone) : 'Серію зупинено.'}</p><label class="series-update"><input name="updateSeriesTemplate" type="checkbox"> Оновити шаблон майбутніх карток із цих полів</label><p class="field-note">Без цієї позначки зміни стосуються лише поточної картки. Зміна періодичності починає нову серію від її дедлайну. Архівування або результат окремої картки не зупиняє серію; для цього оберіть «Не повторювати».</p>` : ''}</fieldset>`);
  form.elements.taskFrequency.value = recurrence?.frequency || 'none';
  const reminder = t.reminder || { at: null, telegram: false, email: false };
  form.querySelector('#dst-choice').insertAdjacentHTML('afterend', `<fieldset class="reminder-fields"><legend>Нагадати про справу</legend><p class="field-note">Перше нагадування — у вибраний час, незалежно від дедлайну. Повторення працює до вибору результату, архівування або вимкнення. Часовий пояс: ${h(state.user.timezone)}.</p><div class="channel-options"><label><input type="checkbox" name="remindTelegram" ${reminder.telegram ? 'checked' : ''}> Telegram</label><label><input type="checkbox" name="remindEmail" ${reminder.email ? 'checked' : ''}> Email</label></div><label>Коли нагадати<input name="remindAt" type="datetime-local" max="2099-12-31T23:59" value="${h(wallTime(reminder.at, state.user.timezone))}"></label><label>Повторювати<select name="remindRepeat"><option value="0">Без повтору</option><option value="5">Кожні 5 хвилин</option><option value="15">Кожні 15 хвилин</option><option value="30">Кожні 30 хвилин</option><option value="60">Кожні 60 хвилин</option></select></label><p id="task-result-note" class="field-note"></p><label id="reminder-dst" hidden>Цей час повторюється<select name="remindDst"><option value="">Оберіть входження</option><option value="0">Перше входження</option><option value="1">Друге входження</option></select></label><div class="reminder-presets"><button type="button" data-remind-minutes="5">Через 5 хв</button><button type="button" data-remind-minutes="15">Через 15 хв</button><button type="button" data-remind-minutes="30">Через 30 хв</button><button type="button" data-remind-minutes="60">Через годину</button><button type="button" id="clear-reminder" class="quiet">Вимкнути нагадування</button></div><p class="field-note">У Telegram дозвольте боту писати вам: відкрийте бота й натисніть Start або надайте дозвіл у Mini App. Архівування скасовує заплановане нагадування.</p><p id="reminder-status" class="field-note" aria-live="polite"></p></fieldset>`);
  form.elements.remindRepeat.value = String(reminder.repeat_minutes || 0);
  const resultNote = () => { const terminal = ['done', 'failed'].includes(state.board.columns.find(c => c.id === form.elements.column.value)?.system_key); form.querySelector('#task-result-note').textContent = terminal ? 'У колонках результату нагадування зупинені. Для повторної спроби перенесіть завдання до «Нової Жаби».' : ''; };
  form.elements.column.onchange = resultNote;
  const reminderChanged = () => {
    const candidates = form.elements.remindAt.value ? wallCandidates(form.elements.remindAt.value, state.user.timezone) : [];
    form.querySelector('#reminder-dst').hidden = candidates.length !== 2;
    return candidates;
  };
  form.elements.remindAt.oninput = () => { form.elements.remindDst.value = ''; reminderChanged(); };
  if (reminderChanged().length === 2) form.elements.remindDst.value = String(reminderChanged().indexOf(reminder.at));
  form.querySelectorAll('[data-remind-minutes]').forEach(button => button.onclick = () => { form.elements.remindAt.value = wallTime(Math.ceil(Date.now() / 60000) * 60 + Number(button.dataset.remindMinutes) * 60, state.user.timezone); form.elements.remindDst.value = ''; reminderChanged(); if (!form.elements.remindTelegram.checked && !form.elements.remindEmail.checked) form.elements.remindTelegram.checked = true; });
  form.querySelector('#clear-reminder').onclick = () => { form.elements.remindAt.value = ''; form.elements.remindTelegram.checked = false; form.elements.remindEmail.checked = false; form.elements.remindRepeat.value = '0'; reminderChanged(); };
  if (!isNew) api(`/tasks/${id}/reminder`).then(data => {
    if (!form.isConnected) return;
    const labels = { pending: 'Заплановано', sending: 'Надсилаємо', sent: 'Передано до служби доставки', failed: 'Не вдалося надіслати', cancelled: 'Скасовано' };
    form.querySelector('#reminder-status').textContent = data.deliveries.map(d => `${d.channel === 'email' ? 'Email' : 'Telegram'}: ${d.state === 'pending' && Number(d.attempts) > 0 ? 'Повторна спроба запланована' : labels[d.state] || d.state}${d.state === 'pending' && Number(d.delivery_count) > 0 ? ' · наступне ' + new Intl.DateTimeFormat('uk-UA', { timeZone: state.user.timezone, day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }).format(new Date(Number(d.scheduled_at) * 1000)) : ''}${d.last_error === 'telegram_blocked' ? ' — дозвольте повідомлення та увімкніть канал у налаштуваннях' : ''}${d.last_error === 'inactive_or_paused' ? ' — канал призупинено або завдання вже неактивне' : ''}`).join(' · ');
  }).catch(() => { if (form.isConnected) form.querySelector('#reminder-status').textContent = 'Не вдалося отримати стан доставки.'; });
  form.elements.priority.value = t.priority; form.elements.column.value = t.column_id; resultNote();
  let moveDirection = 0;
  document.querySelector('#task-up').onclick = () => { moveDirection = -1; toast('Після збереження завдання стане на позицію вище.'); };
  document.querySelector('#task-down').onclick = () => { moveDirection = 1; toast('Після збереження завдання стане на позицію нижче.'); };
  function addItem(item = { text: '', checked: false }) {
    if (document.querySelectorAll('.checklist-row').length >= 30) return;
    const row = document.createElement('div'); row.className = 'checklist-row';
    row.innerHTML = `<input type="checkbox" aria-label="Виконано" ${item.checked ? 'checked' : ''}><input type="text" maxlength="240" aria-label="Пункт чекліста" value="${h(item.text)}" placeholder="Наступний крок"><button class="quiet" type="button" aria-label="Видалити пункт">×</button>`;
    row.querySelector('button').onclick = () => row.remove();
    document.querySelector('#check-items').append(row);
    return row;
  }
  t.checklist.forEach(addItem);
  document.querySelector('#add-check').onclick = () => addItem()?.querySelector('input[type=text]').focus();
  const dueChanged = () => {
    const candidates = form.elements.due.value ? wallCandidates(form.elements.due.value, state.user.timezone) : [];
    document.querySelector('#dst-choice').hidden = candidates.length !== 2;
    return candidates;
  };
  form.elements.due.oninput = () => { form.elements.dst.value = ''; dueChanged(); };
  if (dueChanged().length === 2) form.elements.dst.value = String(dueChanged().indexOf(t.due_at));
  document.querySelector('#archive-task').onclick = () => archiveTask(t.id, true, true);
  form.onsubmit = async event => {
    event.preventDefault();
    const candidates = dueChanged();
    if (form.elements.due.value && !candidates.length) { form.querySelector('.error').textContent = 'Такого місцевого часу немає через перехід годинника. Оберіть інший час.'; return; }
    if (candidates.length === 2 && form.elements.dst.value === '') { form.querySelector('.error').textContent = 'Оберіть входження часу під час переходу годинника.'; return; }
    const checklist = [...form.querySelectorAll('.checklist-row')].map(row => ({ text: row.querySelector('[type=text]').value.trim(), checked: row.querySelector('[type=checkbox]').checked })).filter(x => x.text);
    const payload = { ...(isNew ? {} : { version: t.version }), title: form.elements.title.value.trim(), description: form.elements.description.value, priority: form.elements.priority.value, due_at: candidates.length ? candidates[candidates.length === 2 ? Number(form.elements.dst.value) : 0] : null, checklist };
    const channels = { telegram: form.elements.remindTelegram.checked, email: form.elements.remindEmail.checked };
    const reminderCandidates = reminderChanged();
    if ((channels.telegram || channels.email) && (!reminderCandidates.length || reminderCandidates.length === 2 && form.elements.remindDst.value === '')) { form.querySelector('.error').textContent = 'Вкажіть час нагадування. Якщо годинник переводиться, оберіть входження або інший час.'; return; }
    const selectedAt = reminderCandidates.length ? reminderCandidates[reminderCandidates.length === 2 ? Number(form.elements.remindDst.value) : 0] : null;
    // Preserve stored seconds when an unchanged datetime-local field only displays minutes.
    const reminderAt = form.elements.remindAt.value === wallTime(reminder.at, state.user.timezone) && (reminderCandidates.length !== 2 || selectedAt === Math.floor(reminder.at / 60) * 60) ? reminder.at : selectedAt;
    payload.reminder = { at: channels.telegram || channels.email ? reminderAt : null, repeat_minutes: channels.telegram || channels.email ? Number(form.elements.remindRepeat.value) : 0, ...channels };
    payload.recurrence = { frequency: form.elements.taskFrequency.value, ...(recurrence ? { version: recurrence.version } : {}), update_template: form.elements.updateSeriesTemplate?.checked || false };
    const targetColumn = form.elements.column.value;
    if (!isNew && (targetColumn !== t.column_id || moveDirection)) {
        const same = state.board.tasks.filter(x => x.column_id === targetColumn && x.archived_at === null).sort((a,b) => a.position - b.position);
        const oldIndex = same.findIndex(x => x.id === id);
        const without = same.filter(x => x.id !== id);
        const position = targetColumn !== t.column_id ? without.length : Math.max(0, Math.min(without.length, oldIndex + moveDirection));
        payload.column_id = targetColumn;
        payload.before_id = without[position]?.id || null;
    }
    if (isNew) payload.column_id = targetColumn;
    const result = await change(() => isNew ? api(`/boards/${state.board.id}/tasks`, 'POST', payload) : api('/tasks/' + id, 'PATCH', payload), { close: true });
    if (result) state.editor = null;
  };
}
async function moveTask(id, columnId, beforeId) {
  const t = state.board.tasks.find(x => x.id === id);
  await change(() => api(`/tasks/${id}/move`, 'POST', { version: t.version, column_id: columnId, before_id: beforeId }));
}
async function archiveTask(id, archived, close = false) {
  const t = state.board.tasks.find(x => x.id === id);
  if (!t) { toast('Відкрийте дошку цього завдання, щоб змінити архів.'); return; }
  const boardId = state.board.id;
  const result = await change(() => api('/tasks/' + id, 'PATCH', { version: t.version, archived }), { close });
  if (result && archived) toast('Завдання в архіві.', async () => { if (state.board.id !== boardId) await selectBoard(boardId); await archiveTask(id, false); });
  else if (result) toast('Завдання відновлено.');
}
async function settings() {
  let preferences;
  try { preferences = await api('/notification-settings'); } catch (e) { toast(e.message); return; }
  showDialog(`${dialogHead('Ваш акаунт')}<p class="small muted">${h(state.user.email)} · Email підтверджено</p><div class="error" role="alert"></div><form id="timezone-form" class="stack"><label>Часовий пояс<input name="timezone" list="timezones" value="${h(state.user.timezone)}" required maxlength="64"></label><datalist id="timezones">${['Europe/Warsaw','Europe/Kyiv','Europe/London','Europe/Berlin','America/New_York','Asia/Tokyo','Etc/UTC'].map(x => `<option>${x}</option>`).join('')}</datalist><button type="submit">Зберегти часовий пояс</button></form><section class="setting-block"><h3>Telegram</h3><p class="small muted">Прив’язано Telegram ID: ${h(state.user.telegramId)}. Відкрийте Mini App — там будуть ці самі дошки.</p>${inTelegram ? '<button id="allow-telegram-messages">Дозволити повідомлення бота</button>' : `<a class="button-link" href="${h(document.body.dataset.botUrl)}" target="_blank" rel="noopener noreferrer">Відкрити бота</a><p class="field-note">Натисніть Start у чаті бота, щоб він міг надсилати особисті нагадування.</p>`}</section><section class="setting-block"><h3>Нагадування</h3><p class="small muted">Час і канали обирайте окремо в кожній картці. Тут можна призупинити всі повідомлення каналу. Нагадування, час яких минув під час паузи, не надсилаються заднім числом.</p><form id="notification-form" class="stack"><div class="channel-options"><label><input type="checkbox" name="telegramPaused" ${preferences.telegramPaused ? 'checked' : ''}> Пауза Telegram</label><label><input type="checkbox" name="emailPaused" ${preferences.emailPaused ? 'checked' : ''}> Пауза email</label></div><button type="submit">Зберегти сповіщення</button></form></section><section class="setting-block"><p><a href="/frogs" target="_blank" rel="noopener noreferrer">Бібліотека жаб</a></p><button id="settings-logout" class="danger">Вийти з акаунта</button></section>`);
  document.querySelector('#timezone-form').onsubmit = async e => { e.preventDefault(); const timezone = e.target.elements.timezone.value; const result = await change(() => api('/settings', 'PATCH', { timezone }), { close: true }); if (result) { state.user.timezone = timezone; renderApp(); } };
  document.querySelector('#settings-logout').onclick = actions.logout;
  document.querySelector('#allow-telegram-messages')?.addEventListener('click', e => requestTelegramMessages(e.target));
  document.querySelector('#notification-form').onsubmit = async e => { e.preventDefault(); const result = await change(() => api('/notification-settings', 'PATCH', { telegramPaused: e.target.elements.telegramPaused.checked, emailPaused: e.target.elements.emailPaused.checked })); if (result) toast('Налаштування сповіщень збережено.'); };
}
const actions = {
  'create-board': () => nameDialog('Нова дошка', 'Назва дошки', '', 120, title => api('/boards', 'POST', { title })),
  'add-task': () => { if (state.archive) { state.archive = false; renderApp(); } openEditor(); },
  'archive-view': () => { state.archive = !state.archive; renderApp(); },
  'refresh': async () => { try { await refresh(); toast('Дані оновлено.'); } catch (e) { toast(e.message); } },
  'verify': async () => { const result = await change(() => api('/resend-verification', 'POST', {})); if (result) toast(result.message); },
  'settings': settings,
  'logout': async () => { const result = await change(() => api('/logout', 'POST', {}), { close: true }); if (result) { state.token = ''; state.user = null; state.board = null; state.boards = []; if (inTelegram) root.innerHTML = '<main class="loading"><h1>Ви вийшли</h1><p>Закрийте Mini App. Щоб увійти знову, відкрийте його з Telegram.</p></main>'; else { const s = await api('/session'); state.csrf = s.csrf; renderAuth(); } } },
  'board-menu': () => {
    showDialog(`${dialogHead('Налаштування дошки')}<div class="stack"><button id="rename-board">Перейменувати дошку</button><button id="new-column">＋ Додати колонку</button></div>`);
    document.querySelector('#rename-board').onclick = () => nameDialog('Назва дошки', 'Назва', state.board.title, 120, title => api('/boards/' + state.board.id, 'PATCH', { title }));
    document.querySelector('#new-column').onclick = () => nameDialog('Нова колонка', 'Назва колонки', '', 80, title => api(`/boards/${state.board.id}/columns`, 'POST', { title }));
  },
};
document.addEventListener('keydown', e => {
  if (e.ctrlKey || e.metaKey || e.altKey || modal.open || /INPUT|TEXTAREA|SELECT/.test(document.activeElement?.tagName) || !state.user) return;
  if (e.key.toLowerCase() === 'n' || e.code === 'KeyN') { e.preventDefault(); actions['add-task'](); }
  if (e.key === '/') { e.preventDefault(); document.querySelector('#search')?.focus(); }
});
let refreshing = false;
async function sync() {
  if (!state.user || state.emailAction || modal.open || state.saving || refreshing || document.hidden || /INPUT|TEXTAREA|SELECT/.test(document.activeElement?.tagName)) return;
  refreshing = true;
  try {
    if (!state.user.ready) {
      const previous = JSON.stringify(state.user); state.user = (await api('/session')).user;
      if (!state.user) renderAuth();
      else if (previous !== JSON.stringify(state.user)) await loadBoards();
      else if (!inTelegram && state.user.verified) await checkTelegramLink(root, true);
    } else await refresh();
    state.error = '';
  }
  catch (e) { saveStatus('Не вдалося синхронізувати', true); }
  finally { refreshing = false; }
}
document.addEventListener('visibilitychange', () => { if (!document.hidden) sync(); });
window.addEventListener('focus', sync);
setInterval(sync, 20000);
setInterval(() => { if (!inTelegram && state.user && !state.user.ready && state.user.verified && !document.hidden) checkTelegramLink(root, true); }, 3000);
async function boot() {
  const fragment = new URLSearchParams(location.hash.slice(1));
  if (fragment.has('register')) state.mode = 'register';
  const verifyToken = fragment.get('verify'); resetToken = fragment.get('reset') || ''; deepTask = fragment.get('task') || '';
  const emailResultToken = fragment.get('email-result');
  if (verifyToken || resetToken || emailResultToken) history.replaceState(null, '', location.pathname);
  if (emailResultToken) { await api('/session'); state.emailAction = true; await emailResult(emailResultToken); return; }
  if (inTelegram) {
    tg.ready(); tg.expand(); tg.setHeaderColor?.('#f6f8f6');
    if (/^link_/.test(tg.initDataUnsafe?.start_param || '')) {
      root.innerHTML = `<main class="onboarding"><section class="setup-card">${logo}<h1>Прив’язка Telegram</h1><p>Підтвердьте Telegram, а потім поверніться в початковий браузер і натисніть «Так, це мій Telegram».</p><button id="claim-telegram" class="primary">Підтвердити мій Telegram</button><p id="telegram-message" class="small" role="status"></p><hr><h2>Особисті нагадування</h2><p class="small muted">За бажанням дозвольте боту писати вам. Самі нагадування вмикаються окремо в картках завдань.</p><button id="allow-telegram-messages">Дозволити повідомлення бота</button></section></main>`;
      document.querySelector('#allow-telegram-messages').onclick = e => requestTelegramMessages(e.target);
      document.querySelector('#claim-telegram').onclick = async e => {
        e.target.disabled = true;
        try { const data = await api('/telegram/link/claim', 'POST', { initData: tg.initData }, true); document.querySelector('#telegram-message').textContent = data.message; }
        catch (error) { document.querySelector('#telegram-message').textContent = error.message; e.target.disabled = false; }
      };
      return;
    }
    let data;
    try { data = await api('/telegram/auth', 'POST', { initData: tg.initData }, true); }
    catch (error) { if (error.data?.code === 'telegram_unlinked') { websiteHandoff(); return; } throw error; }
    state.token = data.token; state.user = data.user;
    const signedStart = tg.initDataUnsafe?.start_param || '';
    if (/^task_[a-f0-9]{32}$/.test(signedStart)) deepTask = signedStart.slice(5);
    tg.onEvent?.('activated', sync);
    await loadBoards();
    return;
  }
  const session = await api('/session'); state.user = session.user;
  if (verifyToken) { try { await api('/verify-email', 'POST', { token: verifyToken }); toast('Email підтверджено.'); if (state.user) { state.user = (await api('/session')).user; } } catch (e) { toast(e.message); } }
  if (resetToken) { state.mode = 'reset'; renderAuth(); }
  else if (state.user) await loadBoards(); else renderAuth();
}
async function emailResult(token) {
  try {
    const preview = await api('/email-actions/preview', 'POST', { token });
    root.innerHTML = `<main class="onboarding"><section class="setup-card">${logo}<p class="eyebrow">Результат із листа</p><h1>${h(preview.label)}</h1><h2>${h(preview.title)}</h2><p>Підтвердьте результат цієї картки. Її нагадування зупиняться. Якщо завдання повторюється за календарем, наступні картки з’являтимуться за розкладом.</p><form id="email-result-form" class="stack"><div class="error" role="alert"></div><button class="primary" type="submit">Підтвердити результат</button></form><p><a href="/">Повернутися до планера</a></p></section></main>`;
    const form = root.querySelector('#email-result-form');
    form.onsubmit = async event => {
      event.preventDefault(); const button = form.querySelector('button'); button.disabled = true;
      try {
        const result = await api('/email-actions/confirm', 'POST', { token });
        root.innerHTML = `<main class="onboarding"><section class="setup-card">${logo}<h1>${h(result.label)}</h1><h2>${h(result.title)}</h2>${result.action === 'failed' ? '<img class="email-result-frog" src="/assets/fat-frog.png" alt="Занадто Жирна Жаба">' : ''}<p>Результат збережено. Нагадування цієї картки зупинено.</p><a class="button-link" href="/">Відкрити планер</a></section></main>`;
      } catch (error) { form.querySelector('.error').textContent = error.message; button.disabled = false; }
    };
  } catch (error) { root.innerHTML = `<main class="onboarding"><section class="setup-card">${logo}<h1>Не вдалося відкрити дію</h1><p>${h(error.message)}</p><a class="button-link" href="/">Відкрити планер</a></section></main>`; }
}
boot().catch(error => { root.innerHTML = `<main class="loading">${logo}<h1>Не вдалося відкрити простір</h1><p class="small">${h(error.message)}</p><button id="retry">Спробувати знову</button></main>`; document.querySelector('#retry').onclick = () => location.reload(); });
