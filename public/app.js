import { wallTime, wallCandidates } from '/time.mjs';

const root = document.querySelector('#root');
const modal = document.querySelector('#modal');
const toastEl = document.querySelector('#toast');
const h = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const tg = window.Telegram?.WebApp;
const inTelegram = Boolean(tg?.initData);
const state = { user: null, csrf: '', token: '', boards: [], board: null, query: '', priority: '', deadline: '', archive: false, saving: false, error: '', mode: 'login', editor: null };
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
  document.querySelectorAll('.save-state').forEach(el => { el.textContent = text; el.dataset.state = error ? 'error' : 'ok'; });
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
      if (error.status === 409 && state.editor) {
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
  const title = register ? 'Ваш новий простір' : forgot ? 'Відновлення пароля' : reset ? 'Новий пароль' : 'Раді бачити вас';
  root.innerHTML = `<div class="auth-layout"><aside class="auth-intro">${logo}<div><h1>Спочатку жаба.<br><em>Потім чайочок.</em></h1><p>Жаба — це потрібна справа, до якої ніяк не зберетеся. Вона може бути простою й короткою. Як душ перед сном, коли вже вмостилися на дивані.</p><figure class="auth-mascot" aria-hidden="true"><img src="/assets/frog-coffee.png" width="230" height="230" alt=""><figcaption class="mascot-caption">Зробили справу.<br>Можна видихнути.</figcaption></figure></div><div class="footer-note">З'їжЖабу · EatTheFrog · У браузері та Telegram.</div></aside><main class="auth-main"><div class="auth-box"><h1>${title}</h1><p class="muted small">${register ? 'Почніть із однієї справи. Решту додасте згодом.' : forgot ? 'Надішлемо посилання на вашу пошту.' : reset ? 'Встановіть пароль від 12 символів.' : 'Увійдіть, щоб продовжити зі своїми дошками.'}</p>${!forgot && !reset ? '<p class="auth-concept">Ваша «жаба» — справа, яку треба зробити, але не хочеться. З неї й почніть.</p>' : ''}<form id="auth-form" class="stack"><div class="error" role="alert"></div>${reset ? '' : '<label>Email<input name="email" type="email" required maxlength="254" autocomplete="email" placeholder="you@example.com"></label>'}${forgot ? '' : `<label>Пароль<input name="password" type="password" required minlength="${register || reset ? '12' : '1'}" maxlength="1024" autocomplete="${register || reset ? 'new-password' : 'current-password'}" placeholder="${register || reset ? 'Щонайменше 12 символів' : 'Ваш пароль'}"></label>`}<button type="submit" class="primary">${register ? 'Створити акаунт' : forgot ? 'Надіслати посилання' : reset ? 'Зберегти пароль' : 'Увійти'}</button></form><div class="auth-foot">${register || forgot || reset ? 'Уже маєте акаунт? <button class="quiet" data-auth="login">Увійти</button>' : 'Вперше тут? <button class="quiet" data-auth="register">Створити акаунт</button>'}</div>${!register && !forgot && !reset ? '<button class="quiet muted" data-auth="forgot">Не пам’ятаю пароль</button>' : ''}${document.body.dataset.development === 'true' ? '<p class="footer-note">Локальна версія: листи доступні в var/mail після запуску app:mail:deliver.</p>' : ''}</div></main></div>`;
  root.querySelectorAll('[data-auth]').forEach(b => b.onclick = () => { state.mode = b.dataset.auth; renderAuth(); });
  document.querySelector('#auth-form').onsubmit = async event => {
    event.preventDefault();
    const form = event.target, button = form.querySelector('[type=submit]');
    button.disabled = true; form.querySelector('.error').textContent = '';
    const values = Object.fromEntries(new FormData(form));
    try {
      if (forgot) { const data = await api('/forgot-password', 'POST', values); toast(data.message); state.mode = 'login'; renderAuth(); }
      else if (reset) { await api('/reset-password', 'POST', { password: values.password, token: resetToken }); resetToken = ''; toast('Пароль змінено. Увійдіть з новим паролем.'); state.mode = 'login'; renderAuth(); }
      else { const data = await api(register ? '/register' : '/login', 'POST', values); state.user = data.user; await loadBoards(); }
    } catch (e) { form.querySelector('.error').textContent = e.message; }
    finally { button.disabled = false; }
  };
}
async function loadBoards() {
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
    return `<article class="column" data-column="${h(c.id)}"><div class="column-head"><h2><span class="column-mark" aria-hidden="true"></span><span class="column-title">${h(c.title)}</span><span class="count">${cards.length}</span></h2><button class="quiet" data-rename-column="${h(c.id)}" aria-label="Перейменувати колонку ${h(c.title)}">•••</button></div><div class="card-list">${cards.length ? cards.map(cardMarkup).join('') : `<p class="column-empty">${state.query || state.priority || state.deadline ? 'За цими фільтрами завдань немає.' : 'Тут почнеться наступний крок.<br>Додайте перше завдання.'}</p>`}</div><form class="quick-add" data-quick="${h(c.id)}"><input name="title" aria-label="Нове завдання в колонці ${h(c.title)}" maxlength="240" required placeholder="＋ Додати завдання" autocomplete="off"></form></article>`;
  }).join('');
  region.querySelectorAll('[data-task]').forEach(el => {
    el.onclick = () => openEditor(el.dataset.task);
    el.ondragstart = e => { e.dataTransfer.setData('text/plain', el.dataset.task); e.dataTransfer.effectAllowed = 'move'; el.classList.add('dragging'); };
    el.ondragend = () => el.classList.remove('dragging');
  });
  region.querySelectorAll('[data-rename-column]').forEach(el => el.onclick = () => renameColumn(el.dataset.renameColumn));
  region.querySelectorAll('[data-quick]').forEach(form => form.onsubmit = async event => {
    event.preventDefault(); const title = form.elements.title.value.trim(); if (!title) return;
    const column = form.dataset.quick;
    const result = await change(() => api(`/boards/${state.board.id}/tasks`, 'POST', { title, column_id: column }));
    if (result) document.querySelector(`[data-quick="${column}"] input`)?.focus();
  });
  region.querySelectorAll('[data-column]').forEach(el => {
    el.ondragover = e => { e.preventDefault(); e.dataTransfer.dropEffect = 'move'; el.classList.add('drag-over'); };
    el.ondragleave = e => { if (!el.contains(e.relatedTarget)) el.classList.remove('drag-over'); };
    el.ondrop = event => {
      event.preventDefault(); el.classList.remove('drag-over');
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
  modal.querySelectorAll('[data-close]').forEach(x => x.onclick = () => modal.close());
  modal.showModal();
}
const dialogHead = title => `<div class="dialog-head"><h2 id="modal-title">${title}</h2><button type="button" class="quiet" data-close aria-label="Закрити">×</button></div>`;
function nameDialog(title, label, initial, max, callback) {
  showDialog(`${dialogHead(title)}<form id="name-form" class="stack"><div class="error" role="alert"></div><label>${label}<input name="title" maxlength="${max}" required value="${h(initial)}" autofocus></label><div class="form-actions"><button type="button" data-close>Скасувати</button><button class="primary" type="submit">Зберегти</button></div></form>`);
  document.querySelector('#name-form').onsubmit = e => { e.preventDefault(); change(() => callback(e.target.elements.title.value.trim()), { close: true }); };
}
function renameColumn(id) { const c = state.board.columns.find(c => c.id === id); nameDialog('Перейменувати колонку', 'Назва колонки', c.title, 80, title => api(`/boards/${state.board.id}/columns/${id}`, 'PATCH', { title })); }
function openEditor(id) {
  const t = state.board?.tasks.find(t => t.id === id); if (!t) return;
  state.editor = structuredClone(t);
  showDialog(`${dialogHead('Деталі завдання')}<form id="task-form" class="stack"><div class="error" role="alert"></div><label>Назва<input name="title" value="${h(t.title)}" required maxlength="240" autofocus></label><label>Опис<textarea name="description" maxlength="10000" placeholder="Що варто пам’ятати?">${h(t.description)}</textarea></label><div class="fields-row"><label>Пріоритет<select name="priority"><option value="normal">Звичайний</option><option value="high">Високий</option><option value="low">Низький</option></select></label><label>Дедлайн<input name="due" type="datetime-local" max="2099-12-31T23:59" value="${h(wallTime(t.due_at, state.user.timezone))}"></label></div><p class="field-note">Часовий пояс: ${h(state.user.timezone)}. Змінити його можна в налаштуваннях.</p><label id="dst-choice" hidden>Цей час повторюється через перехід годинника<select name="dst"><option value="">Оберіть перше чи друге входження</option><option value="0">Перше входження</option><option value="1">Друге входження</option></select></label><div><h3>Чекліст</h3><div id="check-items" class="checklist-items"></div><button class="quiet small" type="button" id="add-check">＋ Додати пункт</button></div><label>Перемістити до…<select name="column">${state.board.columns.map(c => `<option value="${h(c.id)}">${h(c.title)}</option>`).join('')}</select></label><div class="order-controls"><button type="button" id="task-up">На позицію вище</button><button type="button" id="task-down">На позицію нижче</button></div><p class="field-note">Переміщення та зміна порядку зберігаються кнопкою «Зберегти».</p><div class="form-actions"><button type="button" class="quiet danger" id="archive-task">Архівувати</button><button type="submit" class="primary">Зберегти</button></div></form>`, true);
  const form = document.querySelector('#task-form');
  form.elements.priority.value = t.priority; form.elements.column.value = t.column_id;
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
    const payload = { version: t.version, title: form.elements.title.value.trim(), description: form.elements.description.value, priority: form.elements.priority.value, due_at: candidates.length ? candidates[candidates.length === 2 ? Number(form.elements.dst.value) : 0] : null, checklist };
    const targetColumn = form.elements.column.value;
    if (targetColumn !== t.column_id || moveDirection) {
        const same = state.board.tasks.filter(x => x.column_id === targetColumn && x.archived_at === null).sort((a,b) => a.position - b.position);
        const oldIndex = same.findIndex(x => x.id === id);
        const without = same.filter(x => x.id !== id);
        const position = targetColumn !== t.column_id ? without.length : Math.max(0, Math.min(without.length, oldIndex + moveDirection));
        payload.column_id = targetColumn;
        payload.before_id = without[position]?.id || null;
    }
    const result = await change(() => api('/tasks/' + id, 'PATCH', payload), { close: true });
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
function settings() {
  showDialog(`${dialogHead('Ваш акаунт')}<p class="small muted">${h(state.user.email)} · ${state.user.verified ? 'Email підтверджено' : 'Email ще не підтверджено'}</p><div class="error" role="alert"></div><form id="timezone-form" class="stack"><label>Часовий пояс<input name="timezone" list="timezones" value="${h(state.user.timezone)}" required maxlength="64"></label><datalist id="timezones">${['Europe/Warsaw','Europe/Kyiv','Europe/London','Europe/Berlin','America/New_York','Asia/Tokyo','Etc/UTC'].map(x => `<option>${x}</option>`).join('')}</datalist><button type="submit">Зберегти часовий пояс</button></form><section class="setting-block"><h3>Telegram</h3><p class="small muted">${state.user.telegramLinked ? 'Акаунт прив’язано. Відкрийте Mini App вашого бота — там будуть ці самі дошки.' : 'Один акаунт і ті самі завдання на всіх пристроях. Прив’язку потрібно підтвердити в цьому браузері.'}</p>${!state.user.telegramLinked && !inTelegram ? '<form id="link-form" class="stack"><label>Підтвердьте пароль<input name="password" type="password" required autocomplete="current-password" maxlength="1024"></label><button type="submit">Почати прив’язку Telegram</button></form><div id="link-details"></div><button class="quiet" id="check-link" type="button">Перевірити підтвердження</button>' : ''}</section><section class="setting-block"><button id="settings-logout" class="danger">Вийти з акаунта</button></section>`);
  document.querySelector('#timezone-form').onsubmit = async e => { e.preventDefault(); const timezone = e.target.elements.timezone.value; const result = await change(() => api('/settings', 'PATCH', { timezone }), { close: true }); if (result) { state.user.timezone = timezone; renderApp(); } };
  document.querySelector('#settings-logout').onclick = actions.logout;
  document.querySelector('#link-form')?.addEventListener('submit', async e => {
    e.preventDefault();
    const result = await change(() => api('/telegram/link', 'POST', { password: e.target.elements.password.value }));
    e.target.elements.password.value = '';
    if (result) document.querySelector('#link-details').innerHTML = `<div class="link-details"><p>1. Відкрийте Telegram і підтвердьте запит.<br>2. Поверніться сюди та перевірте акаунт.</p><a class="button-link" href="${h(result.url)}" target="_blank" rel="noopener noreferrer">Відкрити Telegram</a><p class="field-note">Посилання діє 10 хвилин.</p></div>`;
  });
  document.querySelector('#check-link')?.addEventListener('click', async () => {
    try {
      const result = await api('/telegram/link/status');
      const p = result.pending;
      if (!p?.telegram_id) { toast('Запит Telegram ще не отримано. Відкрийте посилання прив’язки.'); return; }
      document.querySelector('#link-details').innerHTML = `<div class="link-details"><p>Прив’язати <strong>${h(p.telegram_name)}</strong><br>Telegram ID: ${h(p.telegram_id)}?</p><button id="confirm-link" class="primary">Так, це мій Telegram</button></div>`;
      document.querySelector('#confirm-link').onclick = async () => { const result = await change(() => api('/telegram/link/confirm', 'POST', {}), { close: true }); if (result) { state.user.telegramLinked = true; renderApp(); toast('Telegram прив’язано. Відкрийте Mini App знову.'); } };
    } catch (e) { modal.querySelector('.error').textContent = e.message; }
  });
}
const actions = {
  'create-board': () => nameDialog('Нова дошка', 'Назва дошки', '', 120, title => api('/boards', 'POST', { title })),
  'add-task': () => { if (state.archive) { state.archive = false; renderApp(); } const input = document.querySelector('[data-quick] input'); input?.focus(); input?.scrollIntoView({ block: 'nearest', inline: 'center', behavior: 'smooth' }); },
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
  if (!state.user || modal.open || state.saving || refreshing || document.hidden || /INPUT|TEXTAREA|SELECT/.test(document.activeElement?.tagName)) return;
  refreshing = true;
  try { await refresh(); state.error = ''; }
  catch (e) { saveStatus('Не вдалося синхронізувати', true); }
  finally { refreshing = false; }
}
document.addEventListener('visibilitychange', () => { if (!document.hidden) sync(); });
window.addEventListener('focus', sync);
setInterval(sync, 20000);
async function boot() {
  const fragment = new URLSearchParams(location.hash.slice(1));
  const verifyToken = fragment.get('verify'); resetToken = fragment.get('reset') || ''; deepTask = fragment.get('task') || '';
  if (verifyToken || resetToken) history.replaceState(null, '', location.pathname);
  if (inTelegram) {
    tg.ready(); tg.expand(); tg.setHeaderColor?.('#f6f8f6');
    if (/^link_/.test(tg.initDataUnsafe?.start_param || '')) {
      root.innerHTML = `<main class="loading">${logo}<h1>Прив’язка Telegram</h1><p class="small">Надішліть підтвердження в початковий браузер.</p><button id="claim-telegram" class="primary">Підтвердити мій Telegram</button><p id="telegram-message" class="small" role="status"></p></main>`;
      document.querySelector('#claim-telegram').onclick = async e => {
        e.target.disabled = true;
        try { const data = await api('/telegram/link/claim', 'POST', { initData: tg.initData }, true); document.querySelector('#telegram-message').textContent = data.message; }
        catch (error) { document.querySelector('#telegram-message').textContent = error.message; e.target.disabled = false; }
      };
      return;
    }
    const data = await api('/telegram/auth', 'POST', { initData: tg.initData }, true);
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
boot().catch(error => { root.innerHTML = `<main class="loading">${logo}<h1>Не вдалося відкрити простір</h1><p class="small">${h(error.message)}</p><button id="retry">Спробувати знову</button></main>`; document.querySelector('#retry').onclick = () => location.reload(); });
