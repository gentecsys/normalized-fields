import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { Button, CheckboxControl, Modal } from '@wordpress/components';
import { notify } from '../toasts/store';
import { formatDate } from './formatDate';
import AiSettingsCard from '../ai/AiSettingsCard';

const CUSTOM = '__custom';

const GROUPS = [
	{
		kind: 'date',
		title: __( 'Date', 'normalized-fields' ),
		presets: [ 'd/m/Y', 'm/d/Y', 'Y-m-d', 'F j, Y', 'j F Y', 'D, M j' ],
		wpKey: 'date',
	},
	{
		kind: 'time',
		title: __( 'Time', 'normalized-fields' ),
		presets: [ 'g:i a', 'H:i', 'h:i A', 'H:i:s' ],
		wpKey: 'time',
	},
	{
		kind: 'date_time',
		title: __( 'Date and time', 'normalized-fields' ),
		presets: [ 'd/m/Y g:i a', 'Y-m-d H:i', 'm/d/Y g:i a', 'F j, Y g:i a' ],
		wpKey: null,
	},
];

const PURPOSES = [
	{
		name: 'display',
		title: __( 'Display format', 'normalized-fields' ),
		help: __( 'Shown in the edit form.', 'normalized-fields' ),
	},
	{
		name: 'return',
		title: __( 'Return format', 'normalized-fields' ),
		help: __( 'Returned by get_field().', 'normalized-fields' ),
	},
];

function FormatControl( { group, purpose, value, defaults, wp, onChange } ) {
	const id = `nfields-format-${ group.kind }-${ purpose.name }`;
	const now = useMemo( () => new Date(), [] );
	const presets = useMemo( () => {
		const list = [ ...group.presets ];
		if ( group.wpKey && wp[ group.wpKey ] ) {
			list.unshift( wp[ group.wpKey ] );
		}
		return [ ...new Set( list ) ];
	}, [ group, wp ] );
	const effective = value || defaults;
	const isPreset = value === '' || presets.includes( value );
	const [ custom, setCustom ] = useState( ! isPreset );
	const selected = custom ? CUSTOM : value;

	return (
		<div className="nfields-settings__control">
			<label htmlFor={ id }>{ purpose.title }</label>
			<select
				id={ id }
				value={ selected }
				aria-describedby={ `${ id }-help ${ id }-preview` }
				onChange={ ( event ) => {
					if ( event.target.value === CUSTOM ) {
						setCustom( true );
						return;
					}
					setCustom( false );
					onChange( event.target.value );
				} }
			>
				<option value="">
					{ __( 'Default', 'normalized-fields' ) }
					{ ' (' + formatDate( defaults, now ) + ')' }
				</option>
				{ presets.map( ( preset ) => (
					<option key={ preset } value={ preset }>
						{ formatDate( preset, now ) + ' — ' + preset }
					</option>
				) ) }
				<option value={ CUSTOM }>
					{ __( 'Custom…', 'normalized-fields' ) }
				</option>
			</select>
			{ custom && (
				<>
					<label
						className="nfields-settings__sub"
						htmlFor={ id + '-custom' }
					>
						{ __( 'Custom format', 'normalized-fields' ) }
					</label>
					<input
						id={ id + '-custom' }
						type="text"
						className="nfields-settings__input"
						value={ value }
						maxLength={ 40 }
						spellCheck={ false }
						onChange={ ( event ) => onChange( event.target.value ) }
					/>
				</>
			) }
			<p id={ id + '-help' } className="nfields-muted">
				{ purpose.help }
			</p>
			<p
				id={ id + '-preview' }
				className="nfields-settings__preview"
				aria-live="polite"
			>
				{ __( 'Preview:', 'normalized-fields' ) }{ ' ' }
				<strong>{ formatDate( effective, now ) }</strong>
			</p>
		</div>
	);
}

export default function SettingsScreen() {
	const [ data, setData ] = useState( null );
	const [ values, setValues ] = useState( {} );
	const [ saving, setSaving ] = useState( false );
	const [ failed, setFailed ] = useState( false );
	const [ asking, setAsking ] = useState( false );
	const [ deleting, setDeleting ] = useState( false );

	useEffect( () => {
		apiFetch( { path: '/nfields/v1/admin/settings' } )
			.then( ( response ) => {
				setData( response );
				setValues( response.settings );
			} )
			.catch( () => setFailed( true ) );
	}, [] );

	if ( failed ) {
		return (
			<section className="nfields-admin__panel">
				<div className="nfields-card nfields-empty" role="alert">
					<p className="nfields-empty__text">
						{ __(
							'The settings could not be loaded.',
							'normalized-fields'
						) }
					</p>
				</div>
			</section>
		);
	}
	if ( ! data ) {
		return (
			<section className="nfields-admin__panel" aria-busy="true">
				<div className="nfields-card nfields-empty">
					<p className="nfields-empty__text">
						{ __( 'Loading…', 'normalized-fields' ) }
					</p>
				</div>
			</section>
		);
	}

	const save = async ( event ) => {
		event.preventDefault();
		if ( saving ) {
			return;
		}
		setSaving( true );
		try {
			const response = await apiFetch( {
				path: '/nfields/v1/admin/settings',
				method: 'PUT',
				// The AI agents' switch is saved with the AI settings; leave it out so this save cannot undo it.
				data: Object.fromEntries(
					Object.entries( values ).filter(
						( [ key ] ) =>
							key !== 'ai_writes' && key !== 'ai_schema_writes'
					)
				),
			} );
			setData( response );
			setValues( response.settings );
			notify( 'success', __( 'Settings saved.', 'normalized-fields' ) );
		} catch ( error ) {
			notify(
				'error',
				error?.message ||
					__(
						'The settings could not be saved.',
						'normalized-fields'
					)
			);
		}
		setSaving( false );
	};

	const deleteHistory = async () => {
		setDeleting( true );
		try {
			await apiFetch( {
				path: '/nfields/v1/admin/settings/options-history',
				method: 'DELETE',
			} );
			setData( ( prev ) => ( { ...prev, history_saves: 0 } ) );
			notify(
				'success',
				__( 'The history was deleted.', 'normalized-fields' )
			);
		} catch ( error ) {
			notify(
				'error',
				error?.message ||
					__(
						'The history could not be deleted.',
						'normalized-fields'
					)
			);
		}
		setDeleting( false );
		setAsking( false );
	};

	return (
		<section className="nfields-admin__panel">
			<form onSubmit={ save }>
				<div className="nfields-card nfields-settings">
					<h2 className="nfields-settings__title">
						{ __( 'Date and time formats', 'normalized-fields' ) }
					</h2>
					<p className="nfields-muted">
						{ __(
							'Date fields use these formats unless a field sets its own. Formats follow the PHP date() syntax.',
							'normalized-fields'
						) }
					</p>
					{ GROUPS.map( ( group ) => (
						<fieldset
							key={ group.kind }
							className="nfields-settings__group"
						>
							<legend>{ group.title }</legend>
							<div className="nfields-settings__row">
								{ PURPOSES.map( ( purpose ) => {
									const key = `${ group.kind }_${ purpose.name }_format`;
									return (
										<FormatControl
											key={ key }
											group={ group }
											purpose={ purpose }
											value={ values[ key ] ?? '' }
											defaults={
												data.defaults[ group.kind ]
											}
											wp={ data.wp }
											onChange={ ( next ) =>
												setValues( ( prev ) => ( {
													...prev,
													[ key ]: next,
												} ) )
											}
										/>
									);
								} ) }
							</div>
						</fieldset>
					) ) }
				</div>
				{ window.nfieldsAdmin?.collectionsEditable && (
					<div className="nfields-card nfields-settings">
						<h2 className="nfields-settings__title">
							{ __(
								'Options pages history',
								'normalized-fields'
							) }
						</h2>
						<p className="nfields-muted">
							{ __(
								'Records who changed which field and when, with the value before and after, so earlier values can be put back. Passwords are never recorded.',
								'normalized-fields'
							) }
						</p>
						<div className="nfields-settings__group nfields-settings__history">
							<CheckboxControl
								__nextHasNoMarginBottom
								label={ __(
									'Keep a history of options page changes',
									'normalized-fields'
								) }
								checked={ values.options_history === '1' }
								onChange={ ( on ) =>
									setValues( ( prev ) => ( {
										...prev,
										options_history: on ? '1' : '0',
									} ) )
								}
							/>
							{ values.options_history === '1' && (
								<div className="nfields-settings__control">
									<label htmlFor="nfields-options-history-keep">
										{ __(
											'Saves to keep per options page',
											'normalized-fields'
										) }
									</label>
									<input
										id="nfields-options-history-keep"
										type="number"
										min="1"
										max="1000"
										required
										className="nfields-settings__input nfields-settings__input--short"
										value={ values.options_history_keep }
										aria-describedby="nfields-options-history-keep-help"
										onChange={ ( event ) =>
											setValues( ( prev ) => ( {
												...prev,
												options_history_keep:
													event.target.value,
											} ) )
										}
									/>
									<p
										id="nfields-options-history-keep-help"
										className="nfields-muted"
									>
										{ __(
											'From 1 to 1000. Older saves are deleted when the page is saved next.',
											'normalized-fields'
										) }
									</p>
								</div>
							) }
							{ data.settings.options_history === '0' &&
								data.history_saves > 0 && (
									<div>
										<p className="nfields-muted">
											{ sprintf(
												/* translators: %d: number of saves. */
												_n(
													'The history is off. %d save is still stored.',
													'The history is off. %d saves are still stored.',
													data.history_saves,
													'normalized-fields'
												),
												data.history_saves
											) }
										</p>
										<Button
											variant="secondary"
											isDestructive
											onClick={ () => setAsking( true ) }
										>
											{ __(
												'Delete the history',
												'normalized-fields'
											) }
										</Button>
									</div>
								) }
						</div>
					</div>
				) }
				<div className="nfields-card nfields-settings">
					<h2 className="nfields-settings__title">
						{ __(
							'Definitions in production',
							'normalized-fields'
						) }
					</h2>
					<p className="nfields-muted">
						{ __(
							'On a site whose environment type is production, post types, taxonomies and options pages are read-only in the admin and for AI agents. Import and WP-CLI still work.',
							'normalized-fields'
						) }
					</p>
					<div className="nfields-settings__group">
						<CheckboxControl
							__nextHasNoMarginBottom
							label={ __(
								'Allow editing post types, taxonomies and options pages in production',
								'normalized-fields'
							) }
							checked={ values.allow_definition_edits === '1' }
							onChange={ ( on ) =>
								setValues( ( prev ) => ( {
									...prev,
									allow_definition_edits: on ? '1' : '0',
								} ) )
							}
						/>
					</div>
				</div>
				<div className="nfields-card nfields-settings">
					<h2 className="nfields-settings__title">
						{ __( 'Guest forms', 'normalized-fields' ) }
					</h2>
					<p className="nfields-muted">
						{ __(
							'Front-end forms (acf_form) are for logged-in users. When this is on, visitors who are not logged in can also send a form that creates a new post. Their posts wait for review and never publish on their own.',
							'normalized-fields'
						) }
					</p>
					<div className="nfields-settings__group">
						<CheckboxControl
							__nextHasNoMarginBottom
							label={ __(
								'Let visitors who are not logged in submit front-end forms',
								'normalized-fields'
							) }
							checked={ values.allow_guest_forms === '1' }
							onChange={ ( on ) =>
								setValues( ( prev ) => ( {
									...prev,
									allow_guest_forms: on ? '1' : '0',
								} ) )
							}
						/>
						<p className="nfields-muted">
							{ data.guest_counter
								? __(
										'Each visitor address can send 5 forms every 10 minutes.',
										'normalized-fields'
									)
								: __(
										'This site has no object cache or APCu to count submissions, so guest forms are refused until one is set up.',
										'normalized-fields'
									) }
						</p>
					</div>
				</div>
				<div className="nfields-settings__actions">
					<button
						type="submit"
						className="button button-primary"
						aria-disabled={ saving }
					>
						{ saving
							? __( 'Saving…', 'normalized-fields' )
							: __( 'Save settings', 'normalized-fields' ) }
					</button>
				</div>
			</form>
			<AiSettingsCard />
			{ asking && (
				<Modal
					title={ __( 'Delete the history', 'normalized-fields' ) }
					onRequestClose={ () => setAsking( false ) }
					size="medium"
				>
					<div className="nfields-confirm">
						<p className="nfields-confirm__text">
							{ __(
								'Delete every recorded options page save? The current values stay. This cannot be undone.',
								'normalized-fields'
							) }
						</p>
						<div className="nfields-confirm__actions">
							<Button
								variant="tertiary"
								onClick={ () => setAsking( false ) }
							>
								{ __( 'Cancel', 'normalized-fields' ) }
							</Button>
							<Button
								variant="primary"
								isDestructive
								onClick={ deleteHistory }
								isBusy={ deleting }
								disabled={ deleting }
								accessibleWhenDisabled
							>
								{ __( 'Delete', 'normalized-fields' ) }
							</Button>
						</div>
					</div>
				</Modal>
			) }
		</section>
	);
}
