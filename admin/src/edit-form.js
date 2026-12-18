import { createRoot } from '@wordpress/element';
import EditForm from './editform/EditForm';
import './editform/edit-form.css';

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
