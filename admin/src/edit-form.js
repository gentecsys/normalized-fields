import { createRoot } from '@wordpress/element';
import EditForm from './editform/EditForm';
import './editform/edit-form.css';

// Core has no hook inside the menu form, so the menu's fields are printed in the page footer and moved above the form's
// save bar here. Inside the form, they hold its submit until they are saved.
const menuFields = document.getElementById( 'nf-menu-fields' );
if ( menuFields ) {
	const saveBar = document.querySelector(
		'#update-nav-menu #nav-menu-footer'
	);
	saveBar?.before( menuFields );
	// Core scrolls a focused control clear of this sticky bar, the bar's own buttons included: pressing Save Menu moved
	// the button from under the pointer, and the click was lost unless the page was at its end.
	saveBar?.addEventListener( 'focus', ( e ) => e.stopPropagation(), true );
	menuFields.hidden = false;
}

// One form drives every collection box on the screen (one save), drawing each collection into its own box.
const mounts = [ ...document.querySelectorAll( '.nf-edit-form-mount' ) ];
if ( mounts.length > 0 ) {
	const { type, id } = mounts[ 0 ].dataset;
	// Printed when WordPress refused a new user: what was typed, and the field errors.
	const refused = document.getElementById( 'nf-refused-values' );
	const host = document.createElement( 'div' );
	host.className = 'nf-edit-form-host';
	document.body.appendChild( host );
	createRoot( host ).render(
		<EditForm
			type={ type }
			id={
				'options' === type || id.startsWith( 'new' ) ? id : Number( id )
			}
			mounts={ mounts.map( ( el ) => ( {
				el,
				collection: el.dataset.collection,
				label: el.dataset.label,
				instructions: el.dataset.instructions,
			} ) ) }
			refused={ refused ? JSON.parse( refused.dataset.state ) : null }
		/>
	);
}
