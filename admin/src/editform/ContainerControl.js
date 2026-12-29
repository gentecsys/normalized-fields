import { __, _n, sprintf } from '@wordpress/i18n';
import { speak } from '@wordpress/a11y';
import { useEffect, useRef, useState } from '@wordpress/element';
import {
	Button,
	DropdownMenu,
	MenuGroup,
	MenuItem,
} from '@wordpress/components';
import {
	arrowDown,
	arrowUp,
	chevronDown,
	chevronRight,
	copy,
	Icon,
	moreVertical,
	plus,
	trash,
} from '@wordpress/icons';
import FieldText from './FieldText';
import FieldControl from './FieldControl';
import { errorFor, startValue } from './formHelpers';
import {
	OPEN_LIMIT,
	PAGE_SIZE,
	ROW_ID,
	blankRow,
	canAdd,
	canRemove,
	copyRow,
	insertRow,
	limits,
	moveRow,
	pageBounds,
	removeRow,
	rowSummary,
	setCell,
} from './seriesHelpers';

const LAYOUTS = [ 'block', 'table', 'row' ];
const COMPACT_WIDTH = 360;

/**
 * Whether an element is narrow (a sidebar box), measured on the element itself, not the viewport.
 *
 * @param {{current: Element|null}} ref Element ref.
 * @return {boolean} True when narrower than the compact width.
 */
function useCompact( ref ) {
	const [ compact, setCompact ] = useState( false );
	useEffect( () => {
		const el = ref.current;
		if ( ! el || typeof window.ResizeObserver === 'undefined' ) {
			return undefined;
		}
		const watch = new window.ResizeObserver( ( [ entry ] ) =>
			setCompact( entry.contentRect.width < COMPACT_WIDTH )
		);
		watch.observe( el );
		return () => watch.disconnect();
	}, [ ref ] );
	return compact;
}

/**
 * Label with the required marker.
 *
 * @param {Object} field Field definition.
 * @return {string} Label.
 */
function labelOf( field ) {
	return field.required
		? `${ field.label } ${ __( '(required)', 'normalized-fields' ) }`
		: field.label;
}

/**
 * Sub-field controls of one row (or of a Group).
 *
 * @param {Object}                                props          Props.
 * @param {Object}                                props.field    Series or Group definition.
 * @param {Object}                                props.row      Row value.
 * @param {(key: string, value: unknown) => void} props.onChange Called with a sub-field key and its new value.
 * @param {Object}                                props.errors   Errors by path.
 * @param {string}                                props.path     Path of the row (`field_s.2`, or the Group key).
 * @param {string}                                props.idBase   Prefix for element ids.
 * @return {Element} Controls.
 */
function SubFields( { field, row, onChange, errors, path, idBase } ) {
	const layout = LAYOUTS.includes( field.layout ) ? field.layout : 'block';
	return (
		<div className={ `nfields-subfields nfields-subfields--${ layout }` }>
			{ ( field.sub_fields ?? [] ).map( ( sub ) => (
				<FieldControl
					key={ sub.key }
					field={ sub }
					value={ row?.[ sub.key ] }
					onChange={ ( next ) => onChange( sub.key, next ) }
					errors={ errors }
					path={ `${ path }.${ sub.key }` }
					idBase={ idBase }
				/>
			) ) }
		</div>
	);
}

/**
 * A Group: one set of sub-fields.
 *
 * @param {Object}                  props          Props.
 * @param {Object}                  props.field    Group definition.
 * @param {Object}                  props.value    Group value.
 * @param {(value: Object) => void} props.onChange Called with the new value.
 * @param {Object}                  props.errors   Errors by path.
 * @param {string}                  props.path     Path of the Group.
 * @param {string}                  props.idBase   Prefix for element ids.
 * @return {Element} The Group.
 */
export function GroupControl( {
	field,
	value,
	onChange,
	errors,
	path,
	idBase,
} ) {
	const row = value && typeof value === 'object' ? value : {};
	return (
		<fieldset className="nfields-group">
			<legend className="nfields-edit-field__label">
				{ labelOf( field ) }
			</legend>
			{ field.instructions && (
				<p className="description">
					<FieldText text={ field.instructions } />
				</p>
			) }
			<SubFields
				field={ field }
				row={ row }
				onChange={ ( key, next ) =>
					onChange( { ...row, [ key ]: next } )
				}
				errors={ errors }
				path={ path }
				idBase={ `${ idBase }-${ field.key }` }
			/>
		</fieldset>
	);
}

/**
 * A Series: rows of sub-fields that can be added, moved, copied, removed and collapsed. Long Series page, and
 * collapsed rows render no controls, so posts with many rows stay quick.
 *
 * @param {Object}                    props          Props.
 * @param {Object}                    props.field    Series definition.
 * @param {Object[]}                  props.value    Rows (with client row ids).
 * @param {(value: Object[]) => void} props.onChange Called with the new rows.
 * @param {Object}                    props.errors   Errors by path.
 * @param {string}                    props.path     Path of the Series.
 * @param {string}                    props.idBase   Prefix for element ids.
 * @return {Element} The Series.
 */
export function SeriesControl( {
	field,
	value,
	onChange,
	errors,
	path,
	idBase,
} ) {
	const rows = Array.isArray( value ) ? value : [];
	const base = `${ idBase }-${ field.key }`;
	const { min, max } = limits( field );
	const [ page, setPage ] = useState( 0 );
	const [ open, setOpen ] = useState(
		() =>
			new Set(
				rows.length <= OPEN_LIMIT
					? rows.map( ( r ) => r[ ROW_ID ] )
					: []
			)
	);
	const toggles = useRef( new Map() );
	const addButton = useRef( null );
	const root = useRef( null );
	const compact = useCompact( root );
	const focusNext = useRef( null );
	const bounds = pageBounds( rows.length, page );

	useEffect( () => {
		const target = focusNext.current;
		if ( target === null ) {
			return;
		}
		focusNext.current = null;
		const el =
			target === 'add'
				? addButton.current
				: toggles.current.get( target );
		el?.focus();
	} );

	const errorRows = rows
		.map( ( _, i ) => i )
		.filter( ( i ) =>
			Object.keys( errors ?? {} ).some( ( k ) =>
				k.startsWith( `${ path }.${ i }.` )
			)
		);
	const ownError = errorFor( errors, path );

	const openRow = ( id, on ) =>
		setOpen( ( old ) => {
			const next = new Set( old );
			if ( on ) {
				next.add( id );
			} else {
				next.delete( id );
			}
			return next;
		} );

	const add = () => {
		const row = blankRow( field, startValue );
		const next = insertRow( rows, row );
		onChange( next );
		openRow( row[ ROW_ID ], true );
		setPage( pageBounds( next.length, Infinity ).page );
		focusNext.current = row[ ROW_ID ];
		speak(
			sprintf(
				/* translators: %d: row number. */
				__( 'Row %d added.', 'normalized-fields' ),
				next.length
			)
		);
	};

	const duplicate = ( i ) => {
		const row = copyRow( rows[ i ] );
		const next = insertRow( rows, row, i + 1 );
		onChange( next );
		openRow( row[ ROW_ID ], true );
		setPage(
			pageBounds( next.length, Math.floor( ( i + 1 ) / PAGE_SIZE ) ).page
		);
		focusNext.current = row[ ROW_ID ];
		speak(
			sprintf(
				/* translators: %d: row number. */
				__( 'Row copied as row %d.', 'normalized-fields' ),
				i + 2
			)
		);
	};

	const remove = ( i ) => {
		const next = removeRow( rows, i );
		onChange( next );
		const neighbour = next[ i ] ?? next[ i - 1 ];
		focusNext.current = neighbour ? neighbour[ ROW_ID ] : 'add';
		setPage(
			pageBounds(
				next.length,
				Math.floor( Math.max( i - 1, 0 ) / PAGE_SIZE )
			).page
		);
		speak(
			sprintf(
				/* translators: %d: row number. */
				__( 'Row %d removed.', 'normalized-fields' ),
				i + 1
			)
		);
	};

	const move = ( i, by ) => {
		const next = moveRow( rows, i, by );
		if ( next === rows ) {
			return;
		}
		onChange( next );
		focusNext.current = rows[ i ][ ROW_ID ];
		setPage(
			pageBounds( next.length, Math.floor( ( i + by ) / PAGE_SIZE ) ).page
		);
		speak(
			sprintf(
				/* translators: %d: row number. */
				__( 'Moved to row %d.', 'normalized-fields' ),
				i + by + 1
			)
		);
	};

	const setAll = ( on ) =>
		setOpen( on ? new Set( rows.map( ( r ) => r[ ROW_ID ] ) ) : new Set() );

	const countText =
		max > 0
			? sprintf(
					/* translators: 1: rows, 2: maximum rows. */
					__( '%1$d of %2$d rows', 'normalized-fields' ),
					rows.length,
					max
				)
			: sprintf(
					/* translators: %d: rows. */
					_n( '%d row', '%d rows', rows.length, 'normalized-fields' ),
					rows.length
				);

	let hint = '';
	if ( ! canAdd( field, rows.length ) ) {
		hint = sprintf(
			/* translators: %d: maximum rows. */
			_n(
				'The maximum of %d row is reached.',
				'The maximum of %d rows is reached.',
				max,
				'normalized-fields'
			),
			max
		);
	} else if ( rows.length < min ) {
		hint = sprintf(
			/* translators: %d: minimum rows. */
			_n(
				'Add at least %d row.',
				'Add at least %d rows.',
				min,
				'normalized-fields'
			),
			min
		);
	}

	return (
		<div
			ref={ root }
			className={ `nfields-series${ compact ? ' is-compact' : '' }` }
			role="group"
			aria-labelledby={ `${ base }-label` }
		>
			<div className="nfields-series__head">
				<span
					id={ `${ base }-label` }
					className="nfields-edit-field__label"
				>
					{ labelOf( field ) }
				</span>
				<span className="nfields-series__count">{ countText }</span>
				{ rows.length > 1 && (
					<span className="nfields-series__bulk">
						<Button variant="link" onClick={ () => setAll( true ) }>
							{ __( 'Expand all', 'normalized-fields' ) }
						</Button>
						<Button
							variant="link"
							onClick={ () => setAll( false ) }
						>
							{ __( 'Collapse all', 'normalized-fields' ) }
						</Button>
					</span>
				) }
			</div>
			{ field.instructions && (
				<p className="description">
					<FieldText text={ field.instructions } />
				</p>
			) }
			{ ( ownError || errorRows.length > 0 ) && (
				<p className="nfields-edit-field__error" role="alert">
					{ [
						ownError,
						errorRows.length > 0
							? sprintf(
									/* translators: %s: row numbers. */
									__( 'Check rows %s.', 'normalized-fields' ),
									errorRows.map( ( i ) => i + 1 ).join( ', ' )
								)
							: '',
					]
						.filter( Boolean )
						.join( ' ' ) }
				</p>
			) }
			{ rows.length === 0 ? (
				<p className="nfields-series__empty">
					{ __( 'No rows yet.', 'normalized-fields' ) }
				</p>
			) : (
				// Not ol and li: Appearance > Menus counts every li inside a menu as a menu item.
				<div className="nfields-series__rows" role="list">
					{ rows
						.slice( bounds.start, bounds.end )
						.map( ( row, j ) => {
							const i = bounds.start + j;
							const id = row[ ROW_ID ];
							const isOpen =
								open.has( id ) || errorRows.includes( i );
							const summary = rowSummary( field, row );
							const rowLabel = sprintf(
								/* translators: %d: row number. */
								__( 'Row %d', 'normalized-fields' ),
								i + 1
							);
							return (
								<div
									role="listitem"
									key={ id }
									className={ `nfields-series__row${
										isOpen ? ' is-open' : ''
									}${ errorRows.includes( i ) ? ' has-error' : '' }` }
								>
									<div className="nfields-series__row-head">
										<Button
											ref={ ( el ) =>
												el
													? toggles.current.set(
															id,
															el
														)
													: toggles.current.delete(
															id
														)
											}
											className="nfields-series__toggle"
											aria-expanded={ isOpen }
											aria-controls={ `${ base }-${ id }` }
											onClick={ () =>
												openRow( id, ! isOpen )
											}
										>
											<Icon
												icon={
													isOpen
														? chevronDown
														: chevronRight
												}
												size={ 20 }
											/>
											<span className="nfields-series__num">
												{ i + 1 }
											</span>
											<span className="nfields-series__summary">
												{ summary || rowLabel }
											</span>
											{ summary && (
												<span className="screen-reader-text">
													{ `, ${ rowLabel }` }
												</span>
											) }
										</Button>
										{ compact ? (
											<DropdownMenu
												className="nfields-series__row-menu"
												icon={ moreVertical }
												label={ sprintf(
													/* translators: %d: row number. */
													__(
														'Actions for row %d',
														'normalized-fields'
													),
													i + 1
												) }
											>
												{ ( { onClose } ) => (
													<MenuGroup>
														<MenuItem
															icon={ arrowUp }
															disabled={ i === 0 }
															accessibleWhenDisabled
															onClick={ () => {
																move( i, -1 );
																onClose();
															} }
														>
															{ __(
																'Move up',
																'normalized-fields'
															) }
														</MenuItem>
														<MenuItem
															icon={ arrowDown }
															disabled={
																i ===
																rows.length - 1
															}
															accessibleWhenDisabled
															onClick={ () => {
																move( i, 1 );
																onClose();
															} }
														>
															{ __(
																'Move down',
																'normalized-fields'
															) }
														</MenuItem>
														<MenuItem
															icon={ copy }
															disabled={
																! canAdd(
																	field,
																	rows.length
																)
															}
															accessibleWhenDisabled
															onClick={ () => {
																duplicate( i );
																onClose();
															} }
														>
															{ __(
																'Duplicate row',
																'normalized-fields'
															) }
														</MenuItem>
														<MenuItem
															icon={ trash }
															isDestructive
															disabled={
																! canRemove(
																	field,
																	rows.length
																)
															}
															accessibleWhenDisabled
															onClick={ () => {
																remove( i );
																onClose();
															} }
														>
															{ __(
																'Remove row',
																'normalized-fields'
															) }
														</MenuItem>
													</MenuGroup>
												) }
											</DropdownMenu>
										) : (
											<div
												className="nfields-series__row-actions"
												role="group"
												aria-label={ sprintf(
													/* translators: %d: row number. */
													__(
														'Actions for row %d',
														'normalized-fields'
													),
													i + 1
												) }
											>
												<Button
													size="small"
													icon={ arrowUp }
													label={ __(
														'Move up',
														'normalized-fields'
													) }
													disabled={ i === 0 }
													accessibleWhenDisabled
													onClick={ () =>
														move( i, -1 )
													}
												/>
												<Button
													size="small"
													icon={ arrowDown }
													label={ __(
														'Move down',
														'normalized-fields'
													) }
													disabled={
														i === rows.length - 1
													}
													accessibleWhenDisabled
													onClick={ () =>
														move( i, 1 )
													}
												/>
												<Button
													size="small"
													icon={ copy }
													label={ __(
														'Duplicate row',
														'normalized-fields'
													) }
													disabled={
														! canAdd(
															field,
															rows.length
														)
													}
													accessibleWhenDisabled
													onClick={ () =>
														duplicate( i )
													}
												/>
												<Button
													size="small"
													icon={ trash }
													isDestructive
													label={ __(
														'Remove row',
														'normalized-fields'
													) }
													disabled={
														! canRemove(
															field,
															rows.length
														)
													}
													accessibleWhenDisabled
													onClick={ () =>
														remove( i )
													}
												/>
											</div>
										) }
									</div>
									{ isOpen && (
										<div
											id={ `${ base }-${ id }` }
											className="nfields-series__body"
										>
											<SubFields
												field={ field }
												row={ row }
												onChange={ ( key, next ) =>
													onChange(
														setCell(
															rows,
															i,
															key,
															next
														)
													)
												}
												errors={ errors }
												path={ `${ path }.${ i }` }
												idBase={ `${ base }-${ id }` }
											/>
										</div>
									) }
								</div>
							);
						} ) }
				</div>
			) }
			{ bounds.pages > 1 && (
				<nav
					className="nfields-series__pager"
					aria-label={ sprintf(
						/* translators: %s: field label. */
						__( '%s pages', 'normalized-fields' ),
						field.label
					) }
				>
					<Button
						variant="tertiary"
						size="compact"
						disabled={ bounds.page === 0 }
						accessibleWhenDisabled
						onClick={ () => setPage( bounds.page - 1 ) }
					>
						{ __( 'Previous', 'normalized-fields' ) }
					</Button>
					<span>
						{ sprintf(
							/* translators: 1: first row shown, 2: last row shown, 3: rows. */
							__( 'Rows %1$d–%2$d of %3$d', 'normalized-fields' ),
							bounds.start + 1,
							bounds.end,
							rows.length
						) }
					</span>
					<Button
						variant="tertiary"
						size="compact"
						disabled={ bounds.page === bounds.pages - 1 }
						accessibleWhenDisabled
						onClick={ () => setPage( bounds.page + 1 ) }
					>
						{ __( 'Next', 'normalized-fields' ) }
					</Button>
				</nav>
			) }
			<div className="nfields-series__foot">
				<Button
					ref={ addButton }
					variant="secondary"
					size="compact"
					icon={ plus }
					disabled={ ! canAdd( field, rows.length ) }
					accessibleWhenDisabled
					onClick={ add }
				>
					{ field.button_label ||
						__( 'Add row', 'normalized-fields' ) }
				</Button>
				{ hint && (
					<span className="nfields-series__hint">{ hint }</span>
				) }
			</div>
		</div>
	);
}
