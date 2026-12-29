import { useId, useRef, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	Notice,
	Spinner,
	TextareaControl,
} from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { MAX_PROMPT, describeError, promptOk } from './aiHelpers';

/**
 * What a user sees when AI is off, or core has no AI Client.
 *
 * @param {Object} props      Props.
 * @param {string} props.code Error code, `nfields_ai_off` or `nfields_ai_unavailable`.
 * @return {Element} Explanation.
 */
function Unavailable( { code } ) {
	const off = code === 'nfields_ai_off';
	return (
		<p className="nfields-ai__note">
			{ off
				? __(
						'AI features are off. An administrator can turn them on in the plugin settings, and an AI provider must be connected under Settings, Connectors in WordPress.',
						'normalized-fields'
					)
				: __(
						'No AI provider is connected. Connect one under Settings, Connectors in WordPress, then try again.',
						'normalized-fields'
					) }
		</p>
	);
}

/**
 * A prompt box that sends to the collection generator and hands back the result. Nothing is saved here.
 *
 * @param {Object}                     props               Props.
 * @param {string}                     props.label         Label of the text area.
 * @param {string}                     props.help          Help text under the text area.
 * @param {string}                     props.button        Label of the send button.
 * @param {(prompt: string) => Object} props.buildBody     Gets the prompt, returns the request body (adds `current` for a follow-up).
 * @param {(result: Object) => void}   props.onResult      Gets the route response.
 * @param {boolean}                    props.clearOnResult Whether to empty the box after a result.
 * @return {Element} The form.
 */
export default function AiPromptForm( {
	label,
	help,
	button,
	buildBody,
	onResult,
	clearOnResult = true,
} ) {
	const [ prompt, setPrompt ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );
	const errorId = useId();
	const field = useRef( null );

	const send = async ( event ) => {
		event.preventDefault();
		if ( busy || ! promptOk( prompt ) ) {
			return;
		}
		setBusy( true );
		setError( null );
		try {
			const result = await apiFetch( {
				path: '/nfields/v1/admin/ai/collection',
				method: 'POST',
				data: buildBody( prompt.trim() ),
			} );
			if ( result?.ok === false ) {
				const errors = ( result.errors ?? [] )
					.map( ( e ) =>
						typeof e === 'string' ? e : String( e?.message ?? '' )
					)
					.filter( Boolean );
				setError( {
					code: 'nfields_ai_invalid_output',
					message:
						errors.join( ' ' ) ||
						__(
							'The collection did not pass the schema check, so it was not used.',
							'normalized-fields'
						),
				} );
				setBusy( false );
				return;
			}
			if ( clearOnResult ) {
				setPrompt( '' );
			}
			onResult( result );
		} catch ( err ) {
			setError( describeError( err ) );
		}
		setBusy( false );
	};

	// Known before anything is sent: AI is off in Settings, or core has no AI Client.
	const known = window.nfieldsAdmin?.ai;
	if ( known && ! known.enabled ) {
		return <Unavailable code="nfields_ai_off" />;
	}
	if ( known && ! known.client ) {
		return <Unavailable code="nfields_ai_unavailable" />;
	}

	const unavailable =
		error &&
		[ 'nfields_ai_off', 'nfields_ai_unavailable' ].includes( error.code );

	return (
		<form className="nfields-ai__form" onSubmit={ send } noValidate>
			<TextareaControl
				ref={ field }
				__nextHasNoMarginBottom
				label={ label }
				help={ help }
				value={ prompt }
				rows={ 3 }
				maxLength={ MAX_PROMPT }
				onChange={ setPrompt }
				aria-describedby={ error ? errorId : undefined }
			/>
			<div className="nfields-ai__actions">
				<Button
					type="submit"
					variant="primary"
					disabled={ busy || ! promptOk( prompt ) }
					accessibleWhenDisabled
				>
					{ busy ? <Spinner /> : null }
					{ busy ? __( 'Working…', 'normalized-fields' ) : button }
				</Button>
				<span className="nfields-ai__count">
					{ sprintf(
						/* translators: 1: characters typed, 2: the limit. */
						__( '%1$d of %2$d characters', 'normalized-fields' ),
						prompt.length,
						MAX_PROMPT
					) }
				</span>
			</div>
			<div id={ errorId } role="status" aria-live="polite">
				{ unavailable && <Unavailable code={ error.code } /> }
				{ error && ! unavailable && (
					<Notice status="error" isDismissible={ false }>
						{ error.message ||
							__(
								'The AI request failed. Nothing was changed. Try again, or describe the collection differently.',
								'normalized-fields'
							) }
					</Notice>
				) }
			</div>
		</form>
	);
}
