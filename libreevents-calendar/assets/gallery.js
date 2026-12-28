(() => {
	const button = document.getElementById('efc-photos');
	if (!button) return;
	button.addEventListener('click', () => {
		const ids = document.getElementById('libreevents_gallery');
		const frame = wp.media({ title: button.textContent, library: { type: 'image' }, multiple: true });
		frame.on('open', () => {
			const selection = frame.state().get('selection');
			ids.value.split(',').map(Number).filter(Boolean).forEach(id => selection.add(wp.media.attachment(id)));
		});
		frame.on('select', () => { ids.value = frame.state().get('selection').pluck('id').join(','); });
		frame.open();
	});
})();
