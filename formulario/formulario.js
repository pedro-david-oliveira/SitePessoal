(() => {
  'use strict';

  const form = document.getElementById('formulario');
  if (!form) return;

  const status = document.getElementById('form-status');
  const success = document.getElementById('form-success');
  const submitBtn = document.getElementById('enviar');

  /* "Outro": mostra o campo de texto só quando a opção está marcada */
  const syncOthers = () => {
    form.querySelectorAll('[data-other]').forEach((opt) => {
      const field = document.getElementById(opt.dataset.other);
      if (!field) return;
      field.hidden = !opt.checked;
      if (!opt.checked) field.value = '';
    });
  };
  form.addEventListener('change', syncOthers);
  syncOthers();

  const showStatus = (msg) => {
    status.textContent = msg;
    status.hidden = !msg;
  };

  const clearErrors = () => {
    form.querySelectorAll('.q.invalid').forEach((q) => q.classList.remove('invalid'));
    form.querySelectorAll('.q-error').forEach((e) => { e.hidden = true; });
    showStatus('');
  };

  const validate = () => {
    const invalid = [];
    let msg = 'Falta preencher os campos obrigatórios (*).';

    if (!form.elements.confirmo.checked) invalid.push(form.querySelector('[data-q="confirmo"]'));

    if (!form.querySelector('input[name="cursos[]"]:checked')) {
      const q = form.querySelector('[data-q="cursos"]');
      q.querySelector('.q-error').hidden = false;
      invalid.push(q);
    }

    // idade: só números inteiros (alguns browsers deixam escrever letras e devolvem vazio)
    const idade = form.elements.idade;
    if (idade.validity.badInput || (idade.value !== '' && !/^\d{1,3}$/.test(idade.value))) {
      invalid.push(idade.closest('.q'));
      msg = 'A idade deve ser apenas um número.';
    }

    invalid.forEach((q) => q.classList.add('invalid'));
    return { invalid, msg };
  };

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    clearErrors();

    const { invalid, msg } = validate();
    if (invalid.length) {
      invalid[0].scrollIntoView({ behavior: 'smooth', block: 'center' });
      showStatus(msg);
      return;
    }

    submitBtn.disabled = true;
    try {
      const res = await fetch(form.action, {
        method: 'POST',
        body: new FormData(form),
        headers: { Accept: 'application/json' },
      });
      const data = await res.json().catch(() => ({}));
      if (!res.ok || !data.ok) {
        throw new Error(data.erro || 'Não foi possível enviar. Tente novamente.');
      }
      form.hidden = true;
      success.hidden = false;
      success.focus();
      window.scrollTo({ top: 0, behavior: 'smooth' });
    } catch (err) {
      showStatus(err.message || 'Não foi possível enviar. Tente novamente.');
      submitBtn.disabled = false;
    }
  });
})();
