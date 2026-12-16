(() => {
	'use strict';
	async function send(action, container, fields = {}) {
		const response = await fetch(window.ajaxurl, {
			method: 'POST',
			credentials: 'same-origin',
			body: new URLSearchParams({ action, _ajax_nonce: container.dataset.nonce, ...fields })
		});
		const result = await response.json();
		if (!response.ok || !result.success) {
			throw new Error(typeof result.data === 'string' ? result.data : 'Refresh the page to reconnect.');
		}
		return result.data;
	}
	const panel = document.getElementById('calico-page-tools');
	if (panel) {
		const output = panel.querySelector('[role=status]');
		const buttons = panel.querySelectorAll('button');
		const select = panel.querySelector('select');
		for (const button of buttons) {
			button.addEventListener('click', async () => {
				if (!select.value) {
					output.textContent = 'Choose a page first.';
					select.focus();
					return;
				}
				const operation = button.dataset.operation;
				output.textContent = operation === 'clear' ? 'Clearing both copies…' : 'Checking desktop and mobile…';
				buttons.forEach(b => { b.disabled = true; });
				select.disabled = true;
				try {
					output.textContent = await send('calico_cache_page', panel, { id: select.value, operation });
				} catch (error) {
					output.textContent = error.message;
				} finally {
					buttons.forEach(b => { b.disabled = false; });
					select.disabled = false;
				}
			});
		}
	}
	const progress = document.getElementById('calico-progress');
	if (progress) {
		const status = progress.querySelector('[role=status]');
		const bar = progress.querySelector('progress');
		async function refresh() {
			try {
				const data = await send('calico_cache_progress', progress);
				status.textContent = data.label;
				bar.value = data.percent;
				if (data.done) return;
			} catch (error) {
				status.textContent = 'Progress unavailable. Refresh to reconnect.';
				return;
			}
			setTimeout(refresh, 8000);
		}
		refresh();
	}
})();
