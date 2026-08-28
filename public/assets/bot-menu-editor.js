(() => {
  const root = document.querySelector('[data-bot-menu-editor]');
  if (!root) return;

  const form = root.querySelector('[data-bot-menu-form]');
  const canvas = root.querySelector('[data-menu-canvas]');
  const title = root.querySelector('[data-editor-title]');
  const state = root.querySelector('[data-editor-state]');
  const saveButton = root.querySelector('[data-save-button]');
  const replyHint = root.querySelector('[data-reply-hint]');
  const sourceButtons = JSON.parse(root.dataset.buttons || '[]');
  const initial = JSON.parse(root.dataset.initial || '{}');
  let activeMenu = initial.menu_type === 'reply' ? 'reply' : 'inline';

  const fieldNames = ['id', 'menu_type', 'row_number', 'column_number', 'label', 'emoji', 'custom_emoji_id', 'button_style', 'action_type', 'action_value', 'is_active'];
  const fields = Object.fromEntries(fieldNames.map((name) => [name, form.elements[name]]));
  const blank = { id: '', menu_type: 'inline', row_number: 1, column_number: 1, label: '', emoji: '', custom_emoji_id: '', button_style: 'default', action_type: 'callback', action_value: 'main', is_active: 1 };

  function normalized(data) {
    return {
      ...blank,
      ...data,
      row_number: Math.max(1, Math.min(20, Number(data.row_number || 1))),
      column_number: Math.max(1, Math.min(8, Number(data.column_number || 1))),
      is_active: Number(data.is_active) ? 1 : 0,
    };
  }

  function readForm() {
    return normalized({
      id: fields.id.value,
      menu_type: fields.menu_type.value,
      row_number: fields.row_number.value,
      column_number: fields.column_number.value,
      label: fields.label.value,
      emoji: fields.emoji.value,
      custom_emoji_id: fields.custom_emoji_id.value,
      button_style: fields.button_style.value,
      action_type: fields.action_type.value,
      action_value: fields.action_value.value,
      is_active: fields.is_active.checked ? 1 : 0,
    });
  }

  function writeForm(data) {
    const value = normalized(data);
    Object.entries(value).forEach(([name, fieldValue]) => {
      if (!fields[name]) return;
      if (name === 'is_active') fields[name].checked = Boolean(fieldValue);
      else fields[name].value = String(fieldValue);
    });
    activeMenu = value.menu_type;
    title.textContent = value.id ? `Редактирование: ${value.emoji ? value.emoji + ' ' : ''}${value.label}` : 'Новая кнопка';
    state.textContent = value.id ? 'сохранена' : 'не сохранена';
    saveButton.textContent = value.id ? 'Сохранить изменения' : 'Добавить кнопку';
    render();
  }

  function render() {
    const draft = readForm();
    const buttons = sourceButtons.map((button) => button.id === draft.id ? draft : normalized(button));
    if (!draft.id && draft.label.trim()) buttons.push({ ...draft, id: '__draft' });
    canvas.replaceChildren();

    const visible = buttons.filter((button) => button.menu_type === activeMenu && Number(button.is_active));
    const rows = new Map();
    visible.forEach((button) => {
      if (!rows.has(button.row_number)) rows.set(button.row_number, []);
      rows.get(button.row_number).push(button);
    });
    [...rows.entries()].sort((a, b) => a[0] - b[0]).forEach(([, rowButtons]) => {
      const row = document.createElement('div');
      row.className = 'telegram-menu-row';
      rowButtons.sort((a, b) => a.column_number - b.column_number).forEach((button) => {
        const item = document.createElement('button');
        item.type = 'button';
        item.className = `telegram-menu-button style-${button.button_style}${button.id === draft.id || button.id === '__draft' ? ' is-editing' : ''}`;
        item.textContent = `${button.emoji ? button.emoji + ' ' : ''}${button.label}`;
        item.dataset.previewId = button.id;
        row.append(item);
      });
      canvas.append(row);
    });
    if (!visible.length) {
      const empty = document.createElement('div');
      empty.className = 'telegram-menu-empty';
      empty.textContent = activeMenu === 'inline' ? 'Нет активных кнопок под сообщением' : 'Нет активных кнопок под полем ввода';
      canvas.append(empty);
    }
    replyHint.textContent = activeMenu === 'reply' ? 'Меню будет под этим полем' : 'Сообщение';
    root.querySelectorAll('[data-menu-tab]').forEach((tab) => tab.classList.toggle('active', tab.dataset.menuTab === activeMenu));
  }

  function selectById(id) {
    const button = sourceButtons.find((item) => item.id === id);
    if (button) writeForm(button);
  }

  root.addEventListener('click', (event) => {
    const tab = event.target.closest('[data-menu-tab]');
    if (tab) { activeMenu = tab.dataset.menuTab; render(); return; }
    const preview = event.target.closest('[data-preview-id]');
    if (preview && preview.dataset.previewId !== '__draft') { selectById(preview.dataset.previewId); return; }
    const quick = event.target.closest('[data-quick-action]');
    if (quick) {
      fields.action_type.value = 'callback';
      fields.action_value.value = quick.dataset.quickAction;
      fields.label.value = quick.dataset.quickLabel;
      fields.emoji.value = quick.dataset.quickEmoji;
      render();
      return;
    }
    const move = event.target.closest('[data-move]');
    if (move) {
      const rowDelta = move.dataset.move === 'up' ? -1 : move.dataset.move === 'down' ? 1 : 0;
      const columnDelta = move.dataset.move === 'left' ? -1 : move.dataset.move === 'right' ? 1 : 0;
      fields.row_number.value = String(Math.max(1, Math.min(20, Number(fields.row_number.value || 1) + rowDelta)));
      fields.column_number.value = String(Math.max(1, Math.min(8, Number(fields.column_number.value || 1) + columnDelta)));
      render();
    }
  });

  document.querySelectorAll('[data-select-button]').forEach((item) => {
    item.querySelector('.bot-button-summary')?.addEventListener('click', () => {
      selectById(item.dataset.selectButton);
      root.scrollIntoView({ behavior: 'smooth', block: 'start' });
    });
  });
  document.querySelector('[data-bot-menu-new]')?.addEventListener('click', () => { writeForm(blank); root.scrollIntoView({ behavior: 'smooth', block: 'start' }); });
  root.querySelector('[data-bot-menu-reset]')?.addEventListener('click', () => writeForm(fields.id.value ? sourceButtons.find((item) => item.id === fields.id.value) || blank : blank));
  form.addEventListener('input', () => { activeMenu = fields.menu_type.value; render(); });
  form.addEventListener('change', () => { activeMenu = fields.menu_type.value; render(); });
  writeForm(initial.id || initial.label ? initial : blank);
})();
