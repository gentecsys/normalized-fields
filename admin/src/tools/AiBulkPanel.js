import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	CheckboxControl,
	SelectControl,
	Spinner,
	TextControl,
	TextareaControl,
} from '@wordpress/components';
import { speak } from '@wordpress/a11y';
import { notify } from '../toasts/store';
import {
	actionsFor,
	addPlaceholder,
	canSend,
	isOpen,
	isRunView,
	isWorking,
	POLL_MS,
	progressText,
	runBody,
	valueText,
} from './aiBulkHelpers';

const PATH = '/nfields/v1/admin/tools/ai-bulk';

/** The last run, so that a reload finds it again. */
const REMEMBER = 'nfields-ai-bulk-run';

const remembered = () => {
	try {
		return window.localStorage.getItem( REMEMBER ) || '';
	} catch {
		return '';
	}
};

const remember = ( id ) => {
	try {
		if ( id ) {
			window.localStorage.setItem( REMEMBER, id );
		} else {
			window.localStorage.removeItem( REMEMBER );
		}
	} catch {}
};

const EMPTY = {
	postType: '',
	fields: [],
	template: '',
	limit: '',
	budget: '',
	overwrite: false,
};

function DryRun( { rows } ) {
	return (
		<div className="nfields-tools__job">
			<p className="nfields-tools__status">
				{ __(
					'Preview: nothing has been saved.',
					'normalized-fields'
				) }
			</p>
			{ rows.length === 0 && (
				<p className="nfields-muted">
					{ __(
						'There are no posts of this type.',
						'normalized-fields'
					) }
				</p>
			) }
			<ul>
				{ rows.map( ( row ) => (
					<li key={ row.post_id }>
						<strong>
							{ row.title ||
								sprintf(
									/* translators: %d: post ID. */
									__( 'Post %d', 'normalized-fields' ),
									row.post_id
								) }
						</strong>
						{ row.error ? (
							<p className="nfields-muted">{ row.error }</p>
						) : (
							<dl>
								{ Object.entries( row.values ?? {} ).map(
									( [ key, value ] ) => (
										<div key={ key }>
											<dt>
												<code>{ key }</code>
											</dt>
											<dd>{ valueText( value ) }</dd>
										</div>
									)
								) }
							</dl>
						) }
						{ row.skipped?.length > 0 && ! row.error && (
							<p className="nfields-muted">
								{ sprintf(
									/* translators: %s: field names. */
									__(
										'Kept as they are: %s',
										'normalized-fields'
									),
									row.skipped.join( ', ' )
								) }
							</p>
						) }
					</li>
				) ) }
			</ul>
		</div>
	);
}

function Run( { view, busy, onAct } ) {
	const actions = actionsFor( view );
	let tone = 'success';
	if ( view.message && view.stopped.startsWith( 'nfields_ai_' ) ) {
		tone = 'warning';
	}
	return (
		<div className={ `nfields-tools__job nfields-tools__job--${ tone }` }>
			<p className="nfields-tools__status">
				{ isWorking( view ) && <Spinner /> }
				{ progressText( view.progress ) }
			</p>
			{ view.message && <p role="status">{ view.message }</p> }
			<div className="nfields-tools__row">
				{ actions.pause && (
					<Button
						variant="secondary"
						disabled={ busy }
						accessibleWhenDisabled
						onClick={ () => onAct( 'pause' ) }
					>
						{ __( 'Pause', 'normalized-fields' ) }
					</Button>
				) }
				{ actions.resume && (
					<Button
						variant="primary"
						disabled={ busy }
						accessibleWhenDisabled
						onClick={ () => onAct( 'resume' ) }
					>
						{ __( 'Resume', 'normalized-fields' ) }
					</Button>
				) }
				{ actions.undo && (
					<Button
						variant="tertiary"
						isDestructive
						disabled={ busy }
						accessibleWhenDisabled
						onClick={ () => {
							if (
								// eslint-disable-next-line no-alert
								window.confirm(
									__(
										'Put back the values this run replaced? Edits made to those fields since the run will be lost.',
										'normalized-fields'
									)
								)
							) {
								onAct( 'undo' );
							}
						} }
					>
						{ __( 'Undo this run', 'normalized-fields' ) }
					</Button>
				) }
			</div>
		</div>
	);
}

/**
 * Fill fields on many posts with AI: choose a post type, the fields and a template, preview five posts, then run.
 * Shown only on a standalone site.
 */
export default function AiBulkPanel() {
	const [ types, setTypes ] = useState( null );
	const [ available, setAvailable ] = useState( [] );
	const [ form, setForm ] = useState( EMPTY );
	const [ rows, setRows ] = useState( null );
	const [ view, setView ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ failed, setFailed ] = useState( false );
	// The routes exist only when NF runs standalone; with ACF active the panel stays hidden.
	const [ absent, setAbsent ] = useState( false );

	const set = ( change ) => setForm( ( f ) => ( { ...f, ...change } ) );

	useEffect( () => {
		apiFetch( { path: PATH } )
			.then( ( data ) =>
				Array.isArray( data?.post_types )
					? setTypes( data.post_types )
					: setFailed( true )
			)
			.catch( ( error ) =>
				error?.code === 'rest_no_route'
					? setAbsent( true )
					: setFailed( true )
			);
		const id = remembered();
		if ( id ) {
			apiFetch( { path: `${ PATH }/${ id }` } )
				.then( ( data ) => isRunView( data ) && setView( data ) )
				.catch( () => remember( '' ) );
		}
	}, [] );

	useEffect( () => {
		if ( ! form.postType ) {
			setAvailable( [] );
			return;
		}
		let current = true;
		apiFetch( { path: `${ PATH }/fields?post_type=${ form.postType }` } )
			.then( ( data ) => {
				if ( current && Array.isArray( data?.fields ) ) {
					setAvailable( data.fields );
				}
			} )
			.catch( () => current && setAvailable( [] ) );
		return () => {
			current = false;
		};
	}, [ form.postType ] );

	useEffect( () => {
		if ( ! isOpen( view ) ) {
			return undefined;
		}
		const timer = window.setTimeout( () => {
			apiFetch( { path: `${ PATH }/${ view.id }` } )
				.then( ( data ) => isRunView( data ) && setView( data ) )
				.catch( () => {} );
		}, POLL_MS );
		return () => window.clearTimeout( timer );
	}, [ view ] );

	const send = async ( path, method, data, then ) => {
		setBusy( true );
		try {
			const answer = await apiFetch( {
				path: `${ PATH }${ path }`,
				method,
				data,
			} );
			then( answer );
		} catch ( error ) {
			notify(
				'error',
				error?.message ||
					__( 'The request failed.', 'normalized-fields' )
			);
		} finally {
			setBusy( false );
		}
	};

	const preview = () => {
		setRows( null );
		send( '/dry-run', 'POST', runBody( form ), ( data ) => {
			setRows( Array.isArray( data?.rows ) ? data.rows : [] );
			speak( __( 'Preview ready.', 'normalized-fields' ) );
		} );
	};

	const start = () =>
		send( '/start', 'POST', runBody( form ), ( data ) => {
			if ( isRunView( data ) ) {
				remember( data.id );
				setView( data );
				setRows( null );
				speak( __( 'The run has started.', 'normalized-fields' ) );
			}
		} );

	const act = ( action ) =>
		send( `/${ view.id }/${ action }`, 'POST', undefined, ( data ) => {
			if ( action === 'undo' ) {
				const message = sprintf(
					/* translators: %d: number of posts put back. */
					__(
						'Put back the values of %d posts.',
						'normalized-fields'
					),
					data?.restored ?? 0
				);
				notify( 'success', message );
				speak( message );
				remember( '' );
				setView( null );
			} else if ( isRunView( data ) ) {
				setView( data );
			}
		} );

	if ( absent ) {
		return null;
	}

	let body;
	if ( failed ) {
		body = (
			<p className="nfields-muted" role="alert">
				{ __(
					'AI bulk fill could not be loaded. Reload the page to try again.',
					'normalized-fields'
				) }
			</p>
		);
	} else if ( ! types ) {
		body = <Spinner />;
	} else if ( types.length === 0 ) {
		body = (
			<p className="nfields-muted">
				{ __(
					'Turn on AI features and allow a post type in the AI settings first.',
					'normalized-fields'
				) }
			</p>
		);
	} else {
		body = (
			<>
				<SelectControl
					__next40pxDefaultSize
					label={ __( 'Post type', 'normalized-fields' ) }
					value={ form.postType }
					options={ [
						{
							value: '',
							label: __(
								'Choose a post type',
								'normalized-fields'
							),
						},
						...types.map( ( t ) => ( {
							value: t.name,
							label: t.label,
						} ) ),
					] }
					onChange={ ( postType ) => set( { postType, fields: [] } ) }
				/>
				{ form.postType && (
					<fieldset className="nfields-tools__fieldset">
						<legend>
							{ __( 'Fields to fill', 'normalized-fields' ) }
						</legend>
						{ available.length === 0 && (
							<p className="nfields-muted">
								{ __(
									'No fields can be filled for this post type (it needs a post with fields).',
									'normalized-fields'
								) }
							</p>
						) }
						{ available.map( ( field ) => (
							<CheckboxControl
								key={ field.name }
								label={ `${ field.label } (${ field.name })` }
								checked={ form.fields.includes( field.name ) }
								onChange={ ( on ) =>
									set( {
										fields: on
											? [ ...form.fields, field.name ]
											: form.fields.filter(
													( n ) => n !== field.name
												),
									} )
								}
							/>
						) ) }
					</fieldset>
				) }
				<TextareaControl
					maxLength={ 4000 }
					label={ __( 'Template', 'normalized-fields' ) }
					help={ __(
						'What to ask the model. Put {field_name} where a field’s value goes; {post_title} and {post_content} work too.',
						'normalized-fields'
					) }
					value={ form.template }
					rows={ 4 }
					onChange={ ( template ) => set( { template } ) }
				/>
				{ available.length > 0 && (
					<div className="nfields-tools__row">
						{ available.map( ( field ) => (
							<Button
								key={ field.name }
								variant="tertiary"
								size="small"
								onClick={ () =>
									set( {
										template: addPlaceholder(
											form.template,
											field.name
										),
									} )
								}
							>
								{ sprintf(
									/* translators: %s: field name. */
									__( 'Insert {%s}', 'normalized-fields' ),
									field.name
								) }
							</Button>
						) ) }
					</div>
				) }
				<div className="nfields-tools__row">
					<TextControl
						__next40pxDefaultSize
						type="number"
						min="0"
						label={ __(
							'Most posts (0 = all)',
							'normalized-fields'
						) }
						value={ form.limit }
						onChange={ ( limit ) => set( { limit } ) }
					/>
					<TextControl
						__next40pxDefaultSize
						type="number"
						min="0"
						label={ __(
							'Token budget (0 = none)',
							'normalized-fields'
						) }
						value={ form.budget }
						onChange={ ( budget ) => set( { budget } ) }
					/>
				</div>
				<CheckboxControl
					label={ __(
						'Replace values people have already entered',
						'normalized-fields'
					) }
					help={ __(
						'Off: a field that already has a value is left alone. You can undo a run either way.',
						'normalized-fields'
					) }
					checked={ form.overwrite }
					onChange={ ( overwrite ) => set( { overwrite } ) }
				/>
				<div className="nfields-tools__row">
					<Button
						variant="secondary"
						isBusy={ busy }
						disabled={ busy || ! canSend( form ) }
						accessibleWhenDisabled
						onClick={ preview }
					>
						{ __( 'Preview 5 posts', 'normalized-fields' ) }
					</Button>
					<Button
						variant="primary"
						disabled={
							busy || ! canSend( form ) || isWorking( view )
						}
						accessibleWhenDisabled
						onClick={ start }
					>
						{ __( 'Start the run', 'normalized-fields' ) }
					</Button>
				</div>
				<p className="nfields-muted">
					{ __(
						'A run sends post text to your AI provider and works in the background, so it moves as often as WordPress cron runs.',
						'normalized-fields'
					) }
				</p>
				{ rows && <DryRun rows={ rows } /> }
				{ view && <Run view={ view } busy={ busy } onAct={ act } /> }
			</>
		);
	}

	return (
		<section
			className="nfields-card nfields-tools__panel"
			aria-labelledby="nfields-tools-ai-bulk"
		>
			<h2 id="nfields-tools-ai-bulk" className="nfields-settings__title">
				{ __( 'Fill fields with AI', 'normalized-fields' ) }
			</h2>
			<p className="nfields-muted">
				{ __(
					'Fill chosen fields on many posts from a template. Preview five posts first; nothing is saved until you start the run.',
					'normalized-fields'
				) }
			</p>
			{ body }
		</section>
	);
}
