(() => {
  const shell = document.querySelector('[data-plan-periods]');
  if (!shell) return;

  shell.querySelectorAll('[data-period-editor]').forEach((editor) => {
    const list = editor.querySelector('[data-period-list]');
    const template = editor.querySelector('[data-period-template]');
    const add = editor.querySelector('[data-add-period]');
    let index = list ? list.querySelectorAll('[data-period-row]').length : 0;
    if (!list || !template || !add) return;

    add.addEventListener('click', () => {
      list.insertAdjacentHTML('beforeend', template.innerHTML.replaceAll('__INDEX__', String(index++)));
      const row = list.lastElementChild;
      row?.querySelector('input[type="number"]')?.focus();
    });

    list.addEventListener('click', (event) => {
      const button = event.target.closest('[data-remove-period]');
      if (!button) return;
      button.closest('[data-period-row]')?.remove();
    });
  });
})();
