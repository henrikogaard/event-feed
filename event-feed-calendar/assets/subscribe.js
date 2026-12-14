(() => {
	document.querySelectorAll('.efc-cover img').forEach(image => {
		const fallback = () => { image.hidden = true; };
		image.addEventListener('error', fallback);
		if (image.complete && !image.naturalWidth) fallback();
	});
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
