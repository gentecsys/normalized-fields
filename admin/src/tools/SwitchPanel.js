import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { Button, SelectControl, Spinner } from '@wordpress/components';
import { speak } from '@wordpress/a11y';
import { notify } from '../toasts/store';
import {
	inOrderOf,
	nothingToDecide,
	pendingCount,
	sortCollections,
	splitPlace,
	switchStatus,
} from './switchHelpers';

const PATH = '/nfields/v1/admin/tools/switch';

const BADGES = {
	blocked: [ 'warning', __( 'Blocked', 'normalized-fields' ) ],
	ready: [ 'success', __( 'Can go standalone', 'normalized-fields' ) ],
	standalone: [ 'neutral', __( 'Standalone', 'normalized-fields' ) ],
};

/** A missing decision is told by the number of fields instead. */
const BLOCKERS = {
	flexible: __(
		'Holds flexible content, which Normalized Fields does not support.',
		'normalized-fields'
	),
	'no-mirror': __(
		'A field is set to mirror, but nothing keeps wp_postmeta current for standalone collections. Decide again, or run:',
		'normalized-fields'
	),
};

const REASONS = {
	type: __(
		'Normalized Fields does not know this field type',
		'normalized-fields'
	),
	sql: __(
		'Code on this site reads it from the database directly, and would miss new values',
		'normalized-fields'
	),
};

const CHOICES = [
	{ value: '', label: __( 'Choose…', 'normalized-fields' ), disabled: true },
	{
		value: 'mirror',
		label: __( 'Mirror: keep wp_postmeta current', 'normalized-fields' ),
	},
	{
		value: 'adapter',
		label: __( 'Adapter: other code covers it', 'normalized-fields' ),
	},
	{
		value: 'unsupported',
		label: __(
			'Unsupported: accept that it stops working',
			'normalized-fields'
		),
	},
];

function when( value ) {
	const time = Date.parse( String( value ) );
	return Number.isNaN( time )
		? String( value )
		: new Date( time ).toLocaleString();
}

function Field( { field, value, onDecide } ) {
	return (
		<li className="nfields-switch__field">
			<div className="nfields-tools__head">
				<h4 className="nfields-tools__subtitle">
					{ field.label || field.name } <code>{ field.name }</code>
				</h4>
				<span className="nfields-muted">{ field.type }</span>
			</div>
			<ul className="nfields-switch__reasons">
				{ ( field.reasons ?? [] ).map( ( reason ) => (
					<li key={ reason }>{ REASONS[ reason ] ?? reason }</li>
				) ) }
			</ul>
			{ ( field.places ?? [] ).length > 0 && (
				<ul className="nfields-switch__places">
					{ field.places.map( ( place ) => {
						const { file, line } = splitPlace( place );
						return (
							<li key={ place }>
								<code>{ file }</code>
								{ line &&
									' ' +
										sprintf(
											/* translators: %s: line number. */
											__(
												'line %s',
												'normalized-fields'
											),
											line
										) }
							</li>
						);
					} ) }
				</ul>
			) }
			<div className="nfields-tools__row">
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ sprintf(
						/* translators: %s: field label. */
						__( 'Decision for %s', 'normalized-fields' ),
						field.label || field.name
					) }
					value={ value }
					options={ CHOICES }
					onChange={ ( decision ) => onDecide( field, decision ) }
				/>
			</div>
			{ field.decision && field.decided_by && (
				<p className="nfields-muted">
					{ sprintf(
						/* translators: 1: person, 2: date and time. */
						__( 'Decided by %1$s on %2$s.', 'normalized-fields' ),
						field.decided_by,
						when( field.decided_at )
					) }
				</p>
			) }
		</li>
	);
}

function Collection( { item, chosen, onDecide } ) {
	const status = switchStatus( item );
	const [ tone, label ] = BADGES[ status ];
	const pending = pendingCount( item );
	const headingId = `nfields-switch-h-${ item.key }`;
	return (
		<li className="nfields-card nfields-tools__panel">
			<div className="nfields-tools__head">
				<h3 id={ headingId } className="nfields-tools__subtitle">
					{ item.title || item.key }
				</h3>
				<span className={ `nfields-badge nfields-badge--${ tone }` }>
					{ label }
				</span>
			</div>
			{ pending > 0 && (
				<p className="nfields-muted">
					{ sprintf(
						/* translators: %d: number of fields. */
						_n(
							'%d field still needs a decision.',
							'%d fields still need a decision.',
							pending,
							'normalized-fields'
						),
						pending
					) }
				</p>
			) }
			{ ( item.blockers ?? [] )
				.filter( ( blocker ) => BLOCKERS[ blocker ] )
				.map( ( blocker ) => (
					<p key={ blocker }>
						{ BLOCKERS[ blocker ] }
						{ blocker === 'no-mirror' && (
							<>
								{ ' ' }
								<code>
									wp option update nfields_write_both owned
								</code>
							</>
						) }
					</p>
				) ) }
			{ status === 'ready' && (
				<p className="nfields-muted">
					{ __( 'Move it with:', 'normalized-fields' ) }{ ' ' }
					<code>{ `wp nfields stage ${ item.key } standalone` }</code>
				</p>
			) }
			{ ( item.fields ?? [] ).length > 0 && (
				<ul
					className="nfields-switch__fields"
					aria-labelledby={ headingId }
				>
					{ item.fields.map( ( field ) => (
						<Field
							key={ field.key }
							field={ field }
							value={ chosen[ field.key ] ?? field.decision }
							onDecide={ onDecide }
						/>
					) ) }
				</ul>
			) }
		</li>
	);
}

/**
 * Switch panel: flagged fields per collection, with the decision for each.
 * It only shows and stores decisions. Moving a stage stays with `wp nfields stage`,
 * which asks the same report.
 *
 * @return {Object} Panel.
 */
export default function SwitchPanel() {
	const [ report, setReport ] = useState( null );
	const [ error, setError ] = useState( false );
	const [ searching, setSearching ] = useState( false );
	// Choices on their way to the server; the last one of a field wins.
	const [ chosen, setChosen ] = useState( {} );
	const queue = useRef( Promise.resolve() );

	const load = async ( fresh = false ) => {
		setError( false );
		setSearching( true );
		try {
			const next = await apiFetch( {
				path: fresh ? `${ PATH }?fresh=1` : PATH,
			} );
			setReport( {
				...next,
				collections: sortCollections( next.collections ),
			} );
			if ( fresh ) {
				speak(
					__( 'The code was searched again.', 'normalized-fields' )
				);
			}
		} catch {
			setError( true );
			if ( fresh ) {
				notify(
					'error',
					__( 'The code could not be searched.', 'normalized-fields' )
				);
			}
		}
		setSearching( false );
	};

	useEffect( () => {
		load();
	}, [] );

	const save = async ( field, decision ) => {
		try {
			const next = await apiFetch( {
				path: PATH,
				method: 'POST',
				data: { field_key: field.key, decision },
			} );
			setReport( ( prev ) => ( {
				...next,
				collections: inOrderOf( prev.collections, next.collections ),
			} ) );
			speak(
				sprintf(
					/* translators: %s: field name. */
					__( 'Decision saved for %s.', 'normalized-fields' ),
					field.label || field.name
				)
			);
		} catch {
			notify(
				'error',
				__( 'The decision could not be saved.', 'normalized-fields' )
			);
		}
		setChosen( ( prev ) =>
			prev[ field.key ] === decision
				? { ...prev, [ field.key ]: undefined }
				: prev
		);
	};

	// One after the other: the server keeps all decisions in one list.
	const decide = ( field, decision ) => {
		setChosen( ( prev ) => ( { ...prev, [ field.key ]: decision } ) );
		queue.current = queue.current.then( () => save( field, decision ) );
	};

	if ( error && ! report ) {
		return (
			<section
				className="nfields-card nfields-tools__panel"
				aria-labelledby="nfields-tools-switch"
			>
				<h2
					id="nfields-tools-switch"
					className="nfields-settings__title"
				>
					{ __( 'Before going standalone', 'normalized-fields' ) }
				</h2>
				<p className="nfields-muted" role="alert">
					{ __(
						'The check could not be loaded.',
						'normalized-fields'
					) }
				</p>
				<Button variant="secondary" onClick={ () => load() }>
					{ __( 'Try again', 'normalized-fields' ) }
				</Button>
			</section>
		);
	}

	if ( ! report ) {
		return (
			<section aria-busy="true">
				<Spinner />
				<span className="screen-reader-text">
					{ __( 'Checking the collections…', 'normalized-fields' ) }
				</span>
			</section>
		);
	}

	const clear = report.collections.filter( nothingToDecide );
	const collections = report.collections.filter(
		( item ) => ! nothingToDecide( item )
	);
	const other = report.other ?? [];
	return (
		<section
			aria-labelledby="nfields-tools-switch"
			className="nfields-switch"
		>
			<h2 id="nfields-tools-switch" className="nfields-settings__title">
				{ __( 'Before going standalone', 'normalized-fields' ) }
			</h2>
			<p className="nfields-muted">
				{ __(
					'Once a collection is standalone, Normalized Fields no longer writes its values to wp_postmeta. Fields that would be affected are listed here and need a decision first.',
					'normalized-fields'
				) }
			</p>
			<div className="nfields-tools__row">
				<Button
					variant="secondary"
					isBusy={ searching }
					disabled={ searching }
					accessibleWhenDisabled
					__next40pxDefaultSize
					onClick={ () => load( true ) }
				>
					{ __( 'Search the code again', 'normalized-fields' ) }
				</Button>
			</div>
			{ collections.length > 0 && (
				<ul className="nfields-tools__cards nfields-switch__list">
					{ collections.map( ( item ) => (
						<Collection
							key={ item.key }
							item={ item }
							chosen={ chosen }
							onDecide={ decide }
						/>
					) ) }
				</ul>
			) }
			{ clear.length > 0 && (
				<p className="nfields-switch__clear">
					{ __( 'Nothing to decide for:', 'normalized-fields' ) }{ ' ' }
					{ clear
						.map( ( item ) => item.title || item.key )
						.join( ', ' ) }
				</p>
			) }
			{ other.length > 0 && (
				<div className="nfields-card nfields-tools__panel nfields-switch__other">
					<h3 className="nfields-tools__subtitle">
						{ __(
							'Other code that reads the database directly',
							'normalized-fields'
						) }
					</h3>
					<p className="nfields-muted">
						{ __(
							'These files query the postmeta table without naming a field. Check by hand whether they need values of a collection you want to move.',
							'normalized-fields'
						) }
					</p>
					<ul className="nfields-switch__places">
						{ other.map( ( file ) => (
							<li key={ file }>
								<code>{ file }</code>
							</li>
						) ) }
					</ul>
					{ report.other_total > other.length && (
						<p className="nfields-muted">
							{ sprintf(
								/* translators: 1: files shown, 2: total. */
								__(
									'Showing %1$d of %2$d.',
									'normalized-fields'
								),
								other.length,
								report.other_total
							) }
						</p>
					) }
				</div>
			) }
		</section>
	);
}
