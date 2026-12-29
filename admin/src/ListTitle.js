/**
 * WordPress dependencies
 */
import { useLayoutEffect, useRef } from '@wordpress/element';

/**
 * Holds a list screen's title. The DataViews list layout puts the title inside a
 * `role="row"` without a cell of its own, and a link there is not an allowed child
 * of a row; the wrapper takes the grid cell role in that case only, so the table
 * and grid layouts keep their own cells.
 *
 * @param {Object}  props
 * @param {Element} props.children The title, plain text or a link.
 * @return {Element} The wrapped title.
 */
export default function ListTitle( { children } ) {
	const ref = useRef( null );
	useLayoutEffect( () => {
		const element = ref.current;
		const parent = element?.parentElement;
		if ( ! parent ) {
			return;
		}
		const row = parent.closest( '[role="row"]' );
		const cell = parent.closest(
			'[role="gridcell"], [role="cell"], [role="rowheader"], td, th'
		);
		if ( row && ! ( cell && row.contains( cell ) ) ) {
			element.setAttribute( 'role', 'gridcell' );
		} else {
			element.removeAttribute( 'role' );
		}
	} );
	return (
		<span ref={ ref } className="nfields-list-title">
			{ children }
		</span>
	);
}
