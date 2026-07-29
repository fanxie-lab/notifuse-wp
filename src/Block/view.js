/**
 * Front-end submit handler for the Notifuse signup block.
 *
 * Deliberately dependency-free: this runs on every page carrying the block,
 * so it stays small and does not pull in the editor bundle.
 */

const SELECTOR = '.wp-block-notifuse-signup';

/**
 * Read the per-outcome copy embedded by render.php.
 *
 * @param {HTMLElement} block Block wrapper.
 * @return {Object} Outcome-keyed messages.
 */
function readMessages( block ) {
	const node = block.querySelector( '.wp-block-notifuse-signup__messages' );

	if ( ! node ) {
		return {};
	}

	try {
		return JSON.parse( node.textContent );
	} catch ( e ) {
		return {};
	}
}

/**
 * @param {HTMLElement} block   Block wrapper.
 * @param {string}      outcome One of pending, active, already, error.
 * @param {string}      fallback Message to use when no copy is configured.
 */
function showMessage( block, outcome, fallback ) {
	const region = block.querySelector( '.wp-block-notifuse-signup__message' );
	const form = block.querySelector( '.wp-block-notifuse-signup__form' );
	const messages = readMessages( block );

	region.innerHTML = messages[ outcome ] || fallback || '';
	region.hidden = false;

	// Success replaces the form; an error leaves it in place to retry.
	if ( outcome !== 'error' ) {
		form.hidden = true;
	}
}

function handleSubmit( block, form, event ) {
	event.preventDefault();

	if ( form.classList.contains( 'is-busy' ) ) {
		return;
	}

	form.classList.add( 'is-busy' );

	const data = new FormData( form );

	const body = {
		connection_id: block.dataset.connection,
		list_id: block.dataset.list,
		post_id: parseInt( block.dataset.post, 10 ) || 0,
		email: data.get( 'email' ) || '',
		first_name: data.get( 'first_name' ) || '',
		last_name: data.get( 'last_name' ) || '',
		notifuse_hp: data.get( 'notifuse_hp' ) || '',
		notifuse_ts: parseInt( data.get( 'notifuse_ts' ), 10 ) || 0,
	};

	fetch( block.dataset.endpoint, {
		method: 'POST',
		headers: { 'Content-Type': 'application/json' },
		body: JSON.stringify( body ),
	} )
		.then( ( response ) => response.json() )
		.then( ( result ) => {
			showMessage( block, result.outcome || 'error', result.message );
		} )
		.catch( () => {
			showMessage( block, 'error', '' );
		} )
		.finally( () => {
			form.classList.remove( 'is-busy' );
		} );
}

function init() {
	document.querySelectorAll( SELECTOR ).forEach( ( block ) => {
		const form = block.querySelector( '.wp-block-notifuse-signup__form' );

		if ( ! form || form.dataset.notifuseBound ) {
			return;
		}

		form.dataset.notifuseBound = '1';
		form.addEventListener( 'submit', ( event ) =>
			handleSubmit( block, form, event )
		);

		// Stamp dwell-time client-side. render.php's server value freezes under
		// full-page caching, which would silently disable the time-trap; the
		// browser's clock reflects when THIS visitor actually loaded the page.
		const stamp = form.querySelector( 'input[name="notifuse_ts"]' );
		if ( stamp ) {
			stamp.value = String( Math.floor( Date.now() / 1000 ) );
		}
	} );
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', init );
} else {
	init();
}
