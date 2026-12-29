import { createRoot } from '@wordpress/element';
import EditForm from './editform/EditForm';
import OptionsHistory from './optionspages/OptionsHistory';
import { openMenuItem } from './editform/submitHold';
import './editform/edit-form.css';

// Core has no hook inside the menu form, so the menu's fields are printed in the page footer and moved above the form's
// save bar here. Inside the form, they hold its submit until they are saved.
const menuFields = document.getElementById( 'nfields-menu-fields' );
const saveBar = document.querySelector( '#update-nav-menu #nav-menu-footer' );
if ( menuFields ) {
	saveBar?.before( menuFields );
	menuFields.hidden = false;
}
// Core scrolls a focused control clear of this sticky bar, the bar's own buttons included: pressing Save Menu moved the
// button from under the pointer, and the click was lost unless the page was at its end.
saveBar?.addEventListener( 'focus', ( e ) => e.stopPropagation(), true );

const roots = new Map();

// An options page with its history on prints a mount below the form.
const historyMount = document.getElementById( 'nfields-options-history' );
if ( historyMount ) {
	createRoot( historyMount ).render(
		<OptionsHistory id={ historyMount.dataset.id } />
	);
}

/**
 * Draw one edit form for the objects whose mounts are not drawn yet. One form drives every collection box of an object
 * (one save), drawing each collection into its own box; a menu and each of its items are separate objects.
 *
 * @param {Element[]} found Mount elements.
 */
function mountForms( found ) {
	const groups = new Map();
	for ( const el of found ) {
		if ( el.dataset.nfieldsMounted ) {
			continue;
		}
		el.dataset.nfieldsMounted = '1';
		const key = `${ el.dataset.type }:${ el.dataset.id }`;
		groups.set( key, [ ...( groups.get( key ) ?? [] ), el ] );
	}
	// Printed when WordPress refused a new user: what was typed, and the field errors.
	const refused = document.getElementById( 'nfields-refused-values' );
	for ( const [ key, els ] of groups ) {
		const { type, id } = els[ 0 ].dataset;
		const host = document.createElement( 'div' );
		host.className = 'nfields-edit-form-host';
		document.body.appendChild( host );
		const root = createRoot( host );
		roots.set( key, { root, host, els } );
		root.render(
			<EditForm
				type={ type }
				id={
					'options' === type || id.startsWith( 'new' )
						? id
						: Number( id )
				}
				mounts={ els.map( ( el ) => ( {
					el,
					collection: el.dataset.collection,
					label: el.dataset.label,
					instructions: el.dataset.instructions,
				} ) ) }
				menu={ Number(
					els[ 0 ].closest( '.nfields-menu-item-fields' )?.dataset
						.menu ?? 0
				) }
				refused={ refused ? JSON.parse( refused.dataset.state ) : null }
			/>
		);
	}
}

// A menu can hold a hundred items: an item's form loads when its panel is first opened.
mountForms(
	[ ...document.querySelectorAll( '.nfields-edit-form-mount' ) ].filter(
		( el ) => ! el.closest( 'li.menu-item-edit-inactive' )
	)
);

// Items added without a reload get their form at once, so their required fields are asked for; items removed take
// their form down.
const menuItems = document.getElementById( 'menu-to-edit' );
if ( menuItems ) {
	new window.MutationObserver( ( records ) => {
		for ( const record of records ) {
			for ( const node of record.removedNodes ) {
				if ( node.nodeType !== 1 || node.isConnected ) {
					continue;
				}
				for ( const el of node.querySelectorAll(
					'.nfields-edit-form-mount'
				) ) {
					const key = `${ el.dataset.type }:${ el.dataset.id }`;
					const entry = roots.get( key );
					if ( entry ) {
						entry.root.unmount();
						entry.host.remove();
						roots.delete( key );
					}
				}
			}
		}
		const added = records
			.flatMap( ( record ) => [ ...record.addedNodes ] )
			.filter( ( node ) => node.nodeType === 1 && node.isConnected );
		const opened = records
			.map( ( record ) => record.target )
			.filter( ( el ) => el.matches( 'li.menu-item-edit-active' ) );
		mountForms(
			[ ...new Set( [ ...opened, ...added ] ) ].flatMap( ( el ) => [
				...el.querySelectorAll( '.nfields-edit-form-mount' ),
			] )
		);
	} ).observe( menuItems, {
		childList: true,
		subtree: true,
		attributeFilter: [ 'class' ],
	} );
	// The browser cannot show its message on a field in a closed panel, and the save would stop without a word.
	menuItems.addEventListener(
		'invalid',
		( e ) => openMenuItem( e.target ),
		true
	);
}
