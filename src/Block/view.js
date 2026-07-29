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
		custom: Object.fromEntries(
			Array.from( data.entries() ).filter( ( [ key ] ) =>
				key.startsWith( 'custom_string_' )
			)
		),
		notifuse_fields: data.get( 'notifuse_fields' ) || '',
		notifuse_sig: data.get( 'notifuse_sig' ) || '',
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

/**
 * Stamp dwell-time client-side, at page load only.
 *
 * render.php's server value freezes under full-page caching, which would
 * silently disable the time-trap; the browser's clock reflects when THIS
 * visitor actually loaded the page.
 *
 * Only ever called from init(), i.e. when the form was already on screen.
 * Stamping a form at submit time would set elapsed dwell to zero, and
 * Honeypot::MIN_SECONDS rejects anything under two seconds — it would flag
 * every one of these submissions as a bot.
 *
 * @param {HTMLFormElement} form Signup form.
 */
function stamp( form ) {
	const field = form.querySelector( 'input[name="notifuse_ts"]' );

	if ( field ) {
		field.value = String( Math.floor( Date.now() / 1000 ) );
	}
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

		stamp( form );
	} );
}

/**
 * Catch submits from blocks that were not in the DOM at bind time.
 *
 * An unbound form has method="post" and no action, so submitting it does a
 * native full-page POST to the current URL: the page reloads, the block
 * re-renders empty, and the visitor sees the form again as though nothing
 * happened. The signup is gone with no error and no local row. Any
 * AJAX-inserted block -- popup builder, infinite scroll, load-more -- hits
 * this, so the last line of defence is delegated at the document.
 *
 * @param {Event} event Submit event.
 */
function handleDelegatedSubmit( event ) {
	const form = event.target;

	if (
		! ( form instanceof HTMLFormElement ) ||
		! form.classList.contains( 'wp-block-notifuse-signup__form' ) ||
		form.dataset.notifuseBound
	) {
		return;
	}

	const block = form.closest( SELECTOR );

	if ( ! block ) {
		return;
	}

	// Claim it, so init() running later never binds a second handler.
	form.dataset.notifuseBound = '1';

	// notifuse_ts is deliberately left as rendered. Bind time and submit time
	// are the same instant on this path, so re-stamping here would report zero
	// seconds of dwell and the time-trap would reject every AJAX-inserted
	// form as a bot. The server value is correct anyway: a block rendered on
	// demand carries its insert time, and a cached one carries a time safely
	// in the past.
	handleSubmit( block, form, event );
}

// Capture phase: a stopPropagation() from unrelated theme JS higher up the
// tree must not be able to turn this into a silent full-page POST.
document.addEventListener( 'submit', handleDelegatedSubmit, true );

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', init );
} else {
	init();
}
