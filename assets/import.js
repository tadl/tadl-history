( function () {
	'use strict';

	const form = document.querySelector( '.wp-history-import form[data-result]' );
	if ( ! form || ! window.fetch ) {
		return;
	}

	const button = form.querySelector( 'button[type="submit"]' );
	const status = document.getElementById( form.getAttribute( 'aria-describedby' ) );
	const result = document.getElementById( form.dataset.result );

	form.addEventListener( 'submit', async function ( event ) {
		event.preventDefault();
		if ( button.disabled ) {
			return;
		}

		const body = new URLSearchParams( new FormData( form ) );
		button.disabled = true;
		button.textContent = form.dataset.running;
		status.textContent = form.dataset.running;

		let state;
		try {
			do {
				const response = await window.fetch( form.dataset.ajaxUrl, {
					method: 'POST',
					mode: 'same-origin',
					credentials: 'same-origin',
					body,
				} );
				if ( ! response.ok ) {
					throw new Error( 'Import request failed' );
				}
				const batch = await response.json();
				if ( ! batch.success || typeof batch.data?.message !== 'string' ) {
					throw new Error( 'Invalid import response' );
				}
				state = batch.data.state;
				status.textContent = batch.data.message;
			} while ( state === 'running' );
		} catch {
			status.textContent = form.dataset.error;
		}

		if ( state === 'complete' ) {
			form.hidden = true;
			result.hidden = false;
			if ( document.activeElement === document.body ) {
				result.focus();
			}
		} else if ( state === 'unavailable' ) {
			form.hidden = true;
		} else {
			button.disabled = false;
			button.textContent = form.dataset.resume;
		}
	} );
}() );
