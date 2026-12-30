(() => {
  const form = document.getElementById('form-pochta-shipment');
  if (!form || form.dataset.bound) return;
  form.dataset.bound = '1';

  form.addEventListener('submit', async event => {
    event.preventDefault();
    const button = event.submitter;
    if (!button || form.dataset.busy) return;
    const body = new FormData(form);
    const id = body.get('order_id');
    if (button.dataset.confirm) {
      if (!window.confirm(button.dataset.confirm + id + '?')) return;
      body.set('confirmed', '1');
    }
    body.set('action', button.value);
    const output = form.querySelector('output');
    output.textContent = '…';
    form.dataset.busy = '1';
    form.querySelector('fieldset').disabled = true;
    try {
      const response = await fetch(form.action, { method: 'POST', body, redirect: 'error' });
      if (!response.ok) throw new Error();
      if (response.headers.get('Content-Type') === 'application/pdf' && button.value === 'label') {
        const link = document.createElement('a');
        link.download = 'pochta-' + id + '.pdf';
        link.href = URL.createObjectURL(await response.blob());
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href), 30000);
        output.textContent = link.download;
      } else {
        output.textContent = '#' + id + ' · ' + ((await response.json()).message || form.dataset.error);
      }
    } catch {
      output.textContent = form.dataset.error;
    } finally {
      form.querySelector('fieldset').disabled = false;
      delete form.dataset.busy;
    }
  });
})();
