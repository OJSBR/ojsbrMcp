/**
 * OJSBR MCP: management page helpers (copy the token, tool presets, confirmations).
 * Delegated listeners: the page is mounted by the backend's Vue app after this script runs.
 */
(function () {
	document.addEventListener('click', function (event) {
		var copy = event.target.closest('[data-ojsbr-mcp-copy]');
		if (copy) {
			var input = document.getElementById(copy.getAttribute('data-ojsbr-mcp-copy'));
			if (input) {
				input.select();
				if (navigator.clipboard) {
					navigator.clipboard.writeText(input.value);
				} else {
					document.execCommand('copy');
				}
				copy.textContent = '✓';
			}
			return;
		}
		var preset = event.target.closest('[data-ojsbr-mcp-preset]');
		if (preset) {
			var mode = preset.getAttribute('data-ojsbr-mcp-preset');
			document.querySelectorAll('.ojsbrMcp__tools input[name="tools[]"]').forEach(function (box) {
				box.checked = mode === 'all' || (mode === 'read' && box.getAttribute('data-write') === '0');
			});
		}
	});
	document.addEventListener('submit', function (event) {
		var message = event.target.getAttribute && event.target.getAttribute('data-ojsbr-mcp-confirm');
		if (message && !window.confirm(message)) {
			event.preventDefault();
		}
	}, true);
})();
