import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { Button, SelectControl, Spinner } from '@wordpress/components';
import { speak } from '@wordpress/a11y';
import { notify } from '../toasts/store';
import {
	applyReport,
	pendingCount,
	sortCollections,
	splitPlace,
	switchStatus,
} from './switchHelpers';

const PATH = '/nf/v1/admin/tools/switch';

const BADGES = {
	blocked: [ 'warning', __( 'Blocked', 'normalized-fields' ) ],
	ready: [ 'success', __( 'Can go standalone', 'normalized-fields' ) ],
	standalone: [ 'neutral', __( 'Standalone', 'normalized-fields' ) ],
};

const BLOCKERS = {
	flexible: __(
		'Holds flexible content, which Normalized Fields does not support.',
		'normalized-fields'
	),
	undecided: __(
		'Some flagged fields have no decision yet.',
		'normalized-fields'
	),
	'no-mirror': __(
		'A field is set to mirror, but ACF values are not written to both stores. Turn on writing to both first.',
		'normalized-fields'
	),
};

const REASONS = {
	type: __( 'NF does not know this field type', 'normalized-fields' ),
	sql: __(
		'Code on this site reads its value with raw SQL',
		'normalized-fields'
	),
};

const CHOICES = [
	{ value: '', label: __( 'Choose…', 'normalized-fields' ), disabled: true },
	{
		value: 'mirror',
		label: __( 'Mirror to wp_postmeta', 'normalized-fields' ),
	},
	{
		value: 'adapter',
		label: __( 'The code uses an adapter', 'normalized-fields' ),
	},
	{
		value: 'unsupported',
		label: __( 'Accept that it is unsupported', 'normalized-fields' ),
	},
];

function when( value ) {
	const time = Date.parse( String( value ) );
	return Number.isNaN( time )
		? String( value )
		: new Date( time ).toLocaleString();
}

function Field( { field, busy, onDecide } ) {
	const id = `nf-switch-${ field.key }`;
	return (
		<li className="nf-switch__field">
			<div className="nf-tools__head">
				<h4 className="nf-tools__subtitle">
					{ field.label || field.name } <code>{ field.name }</code>
				</h4>
				<span className="nf-muted">{ field.type }</span>
			</div>
			<ul className="nf-switch__reasons">
				{ ( field.reasons ?? [] ).map( ( reason ) => (
					<li key={ reason }>{ REASONS[ reason ] ?? reason }</li>
				) ) }
			</ul>
			{ ( field.places ?? [] ).length > 0 && (
				<ul className="nf-switch__places">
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
			<div className="nf-tools__row">
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					id={ id }
					label={ __( 'Decision', 'normalized-fields' ) }
					value={ field.decision || '' }
					options={ CHOICES }
					disabled={ busy === field.key }
					onChange={ ( value ) => onDecide( field, value ) }
				/>
			</div>
			{ field.decision && field.decided_by && (
				<p className="nf-muted">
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

function Collection( { item, busy, onDecide } ) {
	const status = switchStatus( item );
	const [ tone, label ] = BADGES[ status ];
	const pending = pendingCount( item );
	const headingId = `nf-switch-h-${ item.key }`;
	return (
		<li className="nf-card nf-tools__panel">
			<div className="nf-tools__head">
				<h3 id={ headingId } className="nf-tools__subtitle">
					{ item.title || item.key }
				</h3>
				<span className={ `nf-badge nf-badge--${ tone }` }>
					{ label }
				</span>
			</div>
			{ pending > 0 && (
				<p className="nf-muted">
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
			{ status === 'blocked' && (
				<ul className="nf-switch__blockers">
					{ item.blockers.map( ( blocker ) => (
						<li key={ blocker }>
							{ BLOCKERS[ blocker ] ?? blocker }
						</li>
					) ) }
				</ul>
			) }
			{ ( item.fields ?? [] ).length > 0 && (
				<ul className="nf-switch__fields" aria-labelledby={ headingId }>
					{ item.fields.map( ( field ) => (
						<Field
							key={ field.key }
							field={ field }
							busy={ busy }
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
 * It only shows and stores decisions. Moving a stage stays with `wp nf stage`,
 * which asks the same report.
 *
 * @return {Object} Panel.
 */
export default function SwitchPanel() {
	const [ report, setReport ] = useState( null );
	const [ error, setError ] = useState( false );
	const [ busy, setBusy ] = useState( '' );

	const load = ( fresh = false ) => {
		setError( false );
		return apiFetch( { path: fresh ? `${ PATH }?fresh=1` : PATH } )
			.then( ( data ) =>
				setReport( ( prev ) => applyReport( prev, data ) )
			)
			.catch( () => {
				setError( true );
				notify(
					'error',
					__( 'The check could not be loaded.', 'normalized-fields' )
				);
			} );
	};

	useEffect( () => {
		load();
	}, [] );

	const decide = async ( field, decision ) => {
		setBusy( field.key );
		try {
			const next = await apiFetch( {
				path: PATH,
				method: 'POST',
				data: { field_key: field.key, decision },
			} );
			setReport( ( prev ) => applyReport( prev, next ) );
			speak(
				sprintf(
					/* translators: %s: field name. */
					__( 'Decision saved for %s.', 'normalized-fields' ),
					field.name
				)
			);
		} catch {
			notify(
				'error',
				__( 'The decision could not be saved.', 'normalized-fields' )
			);
		}
		setBusy( '' );
	};

	if ( error && ! report ) {
		return (
			<section
				className="nf-card nf-tools__panel"
				aria-labelledby="nf-tools-switch"
			>
				<h2 id="nf-tools-switch" className="nf-settings__title">
					{ __( 'Before going standalone', 'normalized-fields' ) }
				</h2>
				<p className="nf-muted" role="alert">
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

	const collections = sortCollections( report.collections );
	const other = report.other ?? [];
	return (
		<section aria-labelledby="nf-tools-switch">
			<h2 id="nf-tools-switch" className="nf-settings__title">
				{ __( 'Before going standalone', 'normalized-fields' ) }
			</h2>
			<p className="nf-muted">
				{ __(
					'A collection can leave ACF only when every flagged field has a decision. Moving it is done with wp nf stage, which checks the same list.',
					'normalized-fields'
				) }
			</p>
			<div className="nf-tools__row">
				<Button
					variant="secondary"
					disabled={ busy !== '' }
					onClick={ () => load( true ) }
				>
					{ __( 'Search the code again', 'normalized-fields' ) }
				</Button>
			</div>
			{ collections.length === 0 ? (
				<p className="nf-muted">
					{ __( 'No collections to check.', 'normalized-fields' ) }
				</p>
			) : (
				<ul className="nf-tools__cards nf-switch__list">
					{ collections.map( ( item ) => (
						<Collection
							key={ item.key }
							item={ item }
							busy={ busy }
							onDecide={ decide }
						/>
					) ) }
				</ul>
			) }
			{ other.length > 0 && (
				<div className="nf-card nf-tools__panel">
					<h3 className="nf-tools__subtitle">
						{ __(
							'Code that queries postmeta directly',
							'normalized-fields'
						) }
					</h3>
					<p className="nf-muted">
						{ __(
							'These files use raw SQL on postmeta but name no field Normalized Fields could match. Check them by hand.',
							'normalized-fields'
						) }
					</p>
					<ul className="nf-switch__places">
						{ other.map( ( file ) => (
							<li key={ file }>
								<code>{ file }</code>
							</li>
						) ) }
					</ul>
					{ report.other_total > other.length && (
						<p className="nf-muted">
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
