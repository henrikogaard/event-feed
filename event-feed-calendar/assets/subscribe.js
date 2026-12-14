(() => {
	document.querySelectorAll('.efc-cover img').forEach(image => {
		const fallback = () => { image.hidden = true; };
		image.addEventListener('error', fallback);
		if (image.complete && !image.naturalWidth) fallback();
	});
	// A mail reader prefetching a link must never change a subscription.
	const manage = document.querySelector('.efc-alert-manage');
	const match = location.hash.match(/^#efc-(confirm|unsubscribe)=([a-f0-9]{64}\.[a-f0-9]{64})$/);
	if (manage && match) {
		const [, mode, code] = match;
		manage.elements.efc_mode.value = mode;
		manage.elements.efc_code.value = code;
		const submit = manage.querySelector('button');
		submit.textContent = submit.dataset[mode];
		manage.hidden = false;
		history.replaceState(null, '', location.pathname + location.search + '#efc-alerts');
		submit.focus();
	}
	const panel = document.querySelector('.efc-panel');
	if (!panel) return;
	const button = panel.querySelector('button');
	const url = panel.querySelector('input');
	const status = panel.querySelector('[role=status]');
	url.addEventListener('click', () => url.select());
	button.hidden = false;
	button.addEventListener('click', async () => {
		try {
			await navigator.clipboard.writeText(url.value);
			status.textContent = button.dataset.done;
		} catch {
			url.focus();
			url.select();
			status.textContent = button.dataset.manual;
		}
	});
})();
