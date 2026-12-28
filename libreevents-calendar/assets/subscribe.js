(() => {
	function watchCover(image) {
		const fallback = () => { image.hidden = true; };
		image.addEventListener('error', fallback);
		if (image.complete && !image.naturalWidth) fallback();
	}
	document.querySelectorAll('.efc-cover img').forEach(watchCover);
	// A mail reader prefetching a link must never change a subscription.
	const manage = document.querySelector('.efc-alert-manage');
	const match = location.hash.match(/^#efc-(confirm|unsubscribe|attend|leave|wait|unwait)=((?:\d+\.)?[a-f0-9]{64}\.[a-f0-9]{64})$/);
	if (manage && match) {
		const [, mode, code] = match;
		manage.elements.libreevents_mode.value = mode;
		manage.elements.libreevents_code.value = code;
		const submit = manage.querySelector('button');
		submit.textContent = submit.dataset[mode];
		manage.hidden = false;
		history.replaceState(null, '', location.pathname + location.search + '#efc-alerts');
		submit.focus();
	}
	document.querySelectorAll('.efc-share').forEach(group => {
		const url = group.dataset.url;
		const copy = group.querySelector('[data-copy]');
		const share = group.querySelector('[data-share]');
		copy.hidden = false;
		copy.onclick = async () => {
			try {
				await navigator.clipboard.writeText(url);
				group.querySelector('[role=status]').textContent = copy.dataset.done;
			} catch {
				window.prompt(copy.textContent, url);
			}
		};
		const messenger = group.querySelector('[data-messenger]');
		if (window.matchMedia('(pointer: fine)').matches) {
			messenger.href = 'https://www.messenger.com/';
			messenger.target = '_blank';
			messenger.rel = 'noopener noreferrer';
			messenger.onclick = () => {
				if (!navigator.clipboard) return window.prompt(copy.textContent, url) !== null;
				navigator.clipboard.writeText(url).then(() => {
					group.querySelector('[role=status]').textContent = messenger.dataset.paste;
				}).catch(() => window.prompt(copy.textContent, url));
			};
		}
		if (navigator.share) {
			share.hidden = false;
			share.onclick = () => navigator.share({ url, title: document.title }).catch(error => {
				if (error.name !== 'AbortError') copy.click();
			});
		}
	});

	// Fit the visible OpenStreetMap tiles to this page of events after explicit expansion.
	document.querySelectorAll('.efc-map').forEach(map => {
		const places = JSON.parse(map.dataset.points);
		const project = ([lat, lon]) => {
			const rad = Math.min(85, Math.max(-85, lat)) * Math.PI / 180;
			return [(lon + 180) / 360, (1 - Math.asinh(Math.tan(rad)) / Math.PI) / 2];
		};
		const coords = places.map(p => project(p.point));
		let drawnWidth;
		function draw() {
			const w = map.clientWidth, h = map.clientHeight;
			if (!w || !map.parentElement.open || w === drawnWidth) return;
			drawnWidth = w;
			const xs = coords.map(p => p[0]), ys = coords.map(p => p[1]);
			const dx = Math.max(...xs) - Math.min(...xs), dy = Math.max(...ys) - Math.min(...ys);
			const zoom = Math.max(0, Math.min(14, Math.floor(Math.log2(Math.min((w - 72) / dx, (h - 72) / dy) / 256))));
			const tiles = 2 ** zoom, scale = 256 * tiles;
			const left = (Math.min(...xs) + dx / 2) * scale - w / 2;
			const top = (Math.min(...ys) + dy / 2) * scale - h / 2;
			map.replaceChildren();
			function position(el, x, y) {
				el.style.left = (x - left) + 'px';
				el.style.top = (y - top) + 'px';
				map.append(el);
			}
			for (let x = Math.floor(left / 256); x * 256 < left + w; x++) {
				for (let y = Math.floor(top / 256); y * 256 < top + h; y++) {
					if (y < 0 || y >= tiles) continue;
					const image = new Image();
					image.alt = '';
					image.src = 'https://tile.openstreetmap.org/' + zoom + '/' + ((x % tiles + tiles) % tiles) + '/' + y + '.png';
					position(image, x * 256, y * 256);
				}
			}
			const pins = new Map();
			coords.forEach(([x, y], i) => {
				const existing = pins.get(x + ',' + y);
				if (existing) {
					existing.textContent += ', ' + (i + 1);
					existing.title += ', ' + places[i].title;
					existing.href = '#efc-map-list';
					return;
				}
				const pin = document.createElement('a');
				pin.href = places[i].url;
				pin.textContent = i + 1;
				pin.title = places[i].title;
				pins.set(x + ',' + y, pin);
				position(pin, x * scale, y * scale);
			});
		}
		map.parentElement.querySelector('ol').id = 'efc-map-list';
		if (window.ResizeObserver) new ResizeObserver(draw).observe(map);
		map.parentElement.addEventListener('toggle', draw);
		draw();
	});

	const picker = document.querySelector('.efc-kinds select');
	picker?.addEventListener('change', () => picker.form.submit());
	const follow = document.querySelector('#efc-follow');
	const channels = follow?.querySelector('.efc-channels');
	if (channels) {
		const buttons = [...channels.querySelectorAll('button')];
		function select(active) {
			for (const button of buttons) {
				button.setAttribute('aria-pressed', String(button === active));
				document.getElementById(button.getAttribute('aria-controls')).hidden = button !== active;
			}
		}
		for (const button of buttons) button.addEventListener('click', () => select(button));
		select(buttons[0]);
		channels.hidden = false;
		document.querySelector('.efc-notify')?.addEventListener('click', event => {
			event.preventDefault();
			follow.open = true;
			select(buttons[0]);
			const prefs = follow.querySelector('.efc-preferences');
			if (picker?.value) {
				for (const box of prefs.querySelectorAll('input[name="kinds[]"]')) box.checked = box.value === picker.value;
				prefs.open = true;
			}
			follow.querySelector('input[type=email]').focus();
		});
	}
	if (follow) {
		document.addEventListener('click', event => {
			if (!follow.contains(event.target) && !event.target.closest('.efc-notify')) follow.open = false;
		});
		document.addEventListener('keydown', event => {
			if (event.key === 'Escape' && follow.open) {
				follow.open = false;
				follow.querySelector('summary').focus();
			}
		});
	}

	// Keep ordinary pagination as the fallback for direct page links and failed requests.
	const past = document.querySelector('#efc-past');
	const more = past?.querySelector('.efc-pagination');
	if (more && !more.querySelector('.prev') && more.querySelector('.next')) {
		more.classList.add('efc-load');
		more.addEventListener('click', async event => {
			const link = event.target.closest('.next');
			if (!link || event.metaKey || event.ctrlKey || event.shiftKey || link.origin !== location.origin) return;
			event.preventDefault();
			if (more.hasAttribute('aria-busy')) return;
			more.setAttribute('aria-busy', 'true');
			try {
				const response = await fetch(link.href);
				if (!response.ok) throw Error();
				const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
				const rows = doc.querySelectorAll('#efc-past .efc-row');
				if (!rows.length) throw Error();
				const next = doc.querySelector('#efc-past .efc-pagination .next');
				past.querySelector('ul').append(...rows);
				rows.forEach(row => row.querySelectorAll('img').forEach(watchCover));
				const count = past.querySelector('.efc-count');
				if (count) count.textContent = past.querySelectorAll('.efc-row').length;
				if (next && next.href !== link.href) link.href = next.href;
				else more.hidden = true;
				rows[0].querySelector('summary').focus();
			} catch {
				location.assign(link.href);
			} finally {
				more.removeAttribute('aria-busy');
			}
		});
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
