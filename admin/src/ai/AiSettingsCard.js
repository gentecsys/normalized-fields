import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { CheckboxControl, TextareaControl } from '@wordpress/components';
import { notify } from '../toasts/store';
import { parseNames, toggleIn } from './aiSettingsHelpers';
import AgentGuideCard from './AgentGuideCard';

const PATH = '/nfields/v1/admin/ai/settings';

/**
 * One card for everything AI: the admin's AI features (on or off, post types, field names kept out), whether AI agents
 * may change field values, and the call log. It saves on its own, so the rest of the Settings form is not touched.
 */
export default function AiSettingsCard() {
	const [ data, setData ] = useState( null );
	const [ values, setValues ] = useState( null );
	const [ exclude, setExclude ] = useState( '' );
	const [ writes, setWrites ] = useState( false );
	const [ schemaWrites, setSchemaWrites ] = useState( false );
	const [ saving, setSaving ] = useState( false );
	const [ failed, setFailed ] = useState( false );

	useEffect( () => {
		apiFetch( { path: PATH } )
			.then( ( response ) => {
				setData( response );
				setValues( response.settings );
				setExclude( response.settings.exclude.join( '\n' ) );
				setWrites( response.ai_writes === '1' );
				setSchemaWrites( response.ai_schema_writes === '1' );
			} )
			.catch( () => setFailed( true ) );
	}, [] );

	if ( failed ) {
		return (
			<div className="nfields-card nfields-settings">
				<h2 className="nfields-settings__title">
					{ __( 'AI', 'normalized-fields' ) }
				</h2>
				<p role="alert">
					{ __(
						'The AI settings could not be loaded.',
						'normalized-fields'
					) }
				</p>
			</div>
		);
	}
	if ( ! data || ! values ) {
		return (
			<div className="nfields-card nfields-settings" aria-busy="true">
				<h2 className="nfields-settings__title">
					{ __( 'AI', 'normalized-fields' ) }
				</h2>
				<p className="nfields-muted">
					{ __( 'Loading…', 'normalized-fields' ) }
				</p>
			</div>
		);
	}

	const save = async () => {
		setSaving( true );
		try {
			const response = await apiFetch( {
				path: PATH,
				method: 'PUT',
				data: {
					...values,
					exclude: parseNames( exclude ),
					ai_writes: writes ? '1' : '0',
					ai_schema_writes: schemaWrites ? '1' : '0',
				},
			} );
			setData( response );
			setValues( response.settings );
			setExclude( response.settings.exclude.join( '\n' ) );
			setWrites( response.ai_writes === '1' );
			notify(
				'success',
				__( 'AI settings saved.', 'normalized-fields' )
			);
		} catch ( error ) {
			notify(
				'error',
				error?.message ||
					__( 'The AI settings were not saved.', 'normalized-fields' )
			);
		}
		setSaving( false );
	};

	const enabled = values.enabled === '1';
	const formatter = new Intl.DateTimeFormat( undefined, {
		dateStyle: 'medium',
		timeStyle: 'short',
	} );

	return (
		<div className="nfields-card nfields-settings" id="nfields-ai-settings">
			<h2 className="nfields-settings__title">
				{ __( 'AI', 'normalized-fields' ) }
			</h2>
			<h3 className="nfields-settings__sub">
				{ __( 'AI features in this admin', 'normalized-fields' ) }
			</h3>
			<p className="nfields-muted">
				{ __(
					'AI features use the AI provider connected in WordPress; NF stores no keys. They run only from this admin and WP-CLI, never for visitors. Passwords, users and emails are never sent.',
					'normalized-fields'
				) }
			</p>
			{ ! data.provider && (
				<p
					className="nfields-ai__banner nfields-ai__banner--settings"
					role="note"
				>
					{ __(
						'No AI provider is connected. Connect one under Settings, Connectors in WordPress; until then AI features cannot run, even when turned on here.',
						'normalized-fields'
					) }
				</p>
			) }
			<div className="nfields-settings__group">
				<CheckboxControl
					__nextHasNoMarginBottom
					label={ __( 'Turn on AI features', 'normalized-fields' ) }
					checked={ enabled }
					onChange={ ( on ) =>
						setValues( ( prev ) => ( {
							...prev,
							enabled: on ? '1' : '0',
						} ) )
					}
				/>
			</div>
			<fieldset className="nfields-settings__group nfields-ai__types">
				<legend className="nfields-settings__sub">
					{ __(
						'Post types AI may read and fill',
						'normalized-fields'
					) }
				</legend>
				{ data.post_types.map( ( type ) => (
					<CheckboxControl
						key={ type.name }
						__nextHasNoMarginBottom
						label={ type.label }
						checked={ values.post_types.includes( type.name ) }
						onChange={ ( on ) =>
							setValues( ( prev ) => ( {
								...prev,
								post_types: toggleIn(
									prev.post_types,
									type.name,
									on
								),
							} ) )
						}
					/>
				) ) }
			</fieldset>
			<div className="nfields-settings__group">
				<TextareaControl
					__nextHasNoMarginBottom
					label={ __(
						'Field names kept from AI',
						'normalized-fields'
					) }
					help={ __(
						'One field name per line. A field can also be kept out in the collection builder, under REST.',
						'normalized-fields'
					) }
					value={ exclude }
					rows={ 4 }
					onChange={ setExclude }
				/>
			</div>
			<div className="nfields-settings__group">
				<h3 className="nfields-settings__sub">
					{ __( 'AI agents', 'normalized-fields' ) }
				</h3>
				<p className="nfields-muted">
					{ __(
						'Logged-in AI agents that use the WordPress Abilities API can always read fields and run queries, within what their user may see. Changing values is off until you allow it here.',
						'normalized-fields'
					) }
				</p>
				<CheckboxControl
					__nextHasNoMarginBottom
					label={ __(
						'Let AI agents change field values',
						'normalized-fields'
					) }
					checked={ writes }
					onChange={ setWrites }
				/>
				<p className="nfields-muted">
					{ __(
						'When this is on, agents can save field values only where their user may edit, and every value is checked as in the editor. Each save fires the nfields/abilities/write action, so an activity log plugin can record it.',
						'normalized-fields'
					) }
				</p>
				<CheckboxControl
					__nextHasNoMarginBottom
					label={ __(
						'Let AI agents change post types and taxonomies',
						'normalized-fields'
					) }
					checked={ schemaWrites }
					onChange={ setSchemaWrites }
				/>
				<p className="nfields-muted">
					{ __(
						"When this is on, administrators' agents can create, change and delete post types and taxonomies. Deleting keeps the posts and terms. Each change fires the nfields/abilities/write action.",
						'normalized-fields'
					) }
				</p>
			</div>
			<div className="nfields-settings__actions">
				<button
					type="button"
					className="button button-primary"
					aria-disabled={ saving }
					onClick={ () => ! saving && save() }
				>
					{ saving
						? __( 'Saving…', 'normalized-fields' )
						: __( 'Save AI settings', 'normalized-fields' ) }
				</button>
			</div>
			<AgentGuideCard />
			<div className="nfields-settings__group">
				<h3 className="nfields-settings__sub">
					{ __( 'Recent AI calls', 'normalized-fields' ) }
				</h3>
				{ data.log.length === 0 ? (
					<p className="nfields-muted">
						{ __(
							'No AI call has been made yet.',
							'normalized-fields'
						) }
					</p>
				) : (
					<div
						className="nfields-settings__scroll"
						style={ { overflowX: 'auto' } }
						tabIndex={ 0 }
						role="region"
						aria-label={ __(
							'Recent AI calls',
							'normalized-fields'
						) }
					>
						<table className="nfields-rest">
							<caption className="nfields-muted">
								{ sprintf(
									/* translators: %d: number of log entries shown. */
									__(
										'The latest %d calls, newest first. Prompts and values are not recorded.',
										'normalized-fields'
									),
									data.log.length
								) }
							</caption>
							<thead>
								<tr>
									<th scope="col">
										{ __( 'When', 'normalized-fields' ) }
									</th>
									<th scope="col">
										{ __( 'Feature', 'normalized-fields' ) }
									</th>
									<th scope="col">
										{ __( 'User', 'normalized-fields' ) }
									</th>
									<th scope="col">
										{ __( 'Object', 'normalized-fields' ) }
									</th>
									<th scope="col">
										{ __( 'Tokens', 'normalized-fields' ) }
									</th>
									<th scope="col">
										{ __( 'Result', 'normalized-fields' ) }
									</th>
								</tr>
							</thead>
							<tbody>
								{ data.log.map( ( row, i ) => (
									<tr key={ i }>
										<td>
											{ formatter.format(
												row.time * 1000
											) }
										</td>
										<td>{ row.feature }</td>
										<td>
											{ row.user_name ||
												__(
													'WP-CLI or a job',
													'normalized-fields'
												) }
										</td>
										<td>{ row.object }</td>
										<td>{ row.tokens ?? '—' }</td>
										<td>
											{ row.status === 'ok'
												? __(
														'Done',
														'normalized-fields'
													)
												: sprintf(
														/* translators: %s: error code. */
														__(
															'Refused or failed (%s)',
															'normalized-fields'
														),
														row.status
													) }
										</td>
									</tr>
								) ) }
							</tbody>
						</table>
					</div>
				) }
			</div>
		</div>
	);
}
