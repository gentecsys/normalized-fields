/**
 * One submit hold per form, shared by every edit form mounted in it (a menu and each of its items).
 *
 * The form's submit is cancelled once, every registered save runs, and the submit is sent again when all of them
 * succeeded. A save that fails returns false and its `reveal` callback runs so the errors can be seen.
 */

const holds = new WeakMap();

/**
 * Open the menu item panel around an element when it is closed (Appearance > Menus), so a refused field can be seen.
 *
 * @param {?Element} el Element inside the panel.
 */
export function openMenuItem( el ) {
	el?.closest( 'li.menu-item-edit-inactive' )
		?.querySelector( '.item-edit' )
		?.click();
}

/**
 * @param {HTMLFormElement} form Form to hold.
 * @return {{saves: Set<{save: () => Promise<boolean>, reveal: ?() => void}>, off: () => void}} The hold of the form.
 */
function holdFor( form ) {
	let hold = holds.get( form );
	if ( hold ) {
		return hold;
	}
	let done = false;
	const saves = new Set();
	const onSubmit = async ( event ) => {
		if ( done ) {
			return;
		}
		event.preventDefault();
		const submitter = event.submitter;
		const entries = [ ...saves ];
		const results = await Promise.all( entries.map( ( e ) => e.save() ) );
		if ( ! results.every( Boolean ) ) {
			entries.forEach( ( e, i ) => ! results[ i ] && e.reveal?.() );
			return;
		}
		done = true;
		// With nothing to send, the saves settle while the submit event is still being dispatched, and the browser
		// ignores a submit requested then. Wait for the event to end.
		await new Promise( ( next ) => setTimeout( next, 0 ) );
		if ( submitter ) {
			form.requestSubmit( submitter );
		} else {
			form.submit();
		}
		// The submit event of the request above has been dispatched by now; a blocked submit must save again.
		done = false;
	};
	form.addEventListener( 'submit', onSubmit );
	hold = { saves, off: () => form.removeEventListener( 'submit', onSubmit ) };
	holds.set( form, hold );
	return hold;
}

/**
 * Hold the form's submit until `save()` has resolved true.
 *
 * @param {HTMLFormElement}        form   Form to hold.
 * @param {() => Promise<boolean>} save   Async save; resolves false when the fields were refused.
 * @param {?() => void}            reveal Called after a refused save, to show the errors.
 * @return {() => void} Removes the hold.
 */
export function holdSubmit( form, save, reveal = null ) {
	const hold = holdFor( form );
	const entry = { save, reveal };
	hold.saves.add( entry );
	return () => {
		hold.saves.delete( entry );
		if ( hold.saves.size === 0 ) {
			hold.off();
			holds.delete( form );
		}
	};
}
