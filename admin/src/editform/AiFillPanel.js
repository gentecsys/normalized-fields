import { useId, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	Notice,
	Spinner,
	TextareaControl,
} from '@wordpress/components';
import { speak } from '@wordpress/a11y';
import { __, _n, sprintf } from '@wordpress/i18n';
import { describeError } from '../ai/aiHelpers';
import { MAX_FILL_TEXT, fillTextOk } from './fillHelpers';

/**
 * Fill the form from pasted text. This sits inside the post's own form, so it is a plain div with a button, never a nested form. The route returns values for this form's fields; they are placed in the form and
 * marked, and nothing is saved until the editor saves the post.
 *
 * @param {Object}                   props          Props.
 * @param {string}                   props.base     Route base of the object (`/nf/v1/admin/objects/post/<id>`).
 * @param {(result: Object) => void} props.onResult Gets the route response.
 * @return {Element} The panel.
 */
export default function AiFillPanel( { base, onResult } ) {
	const [ text, setText ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );
	const [ notice, setNotice ] = useState( '' );
	const [ dropped, setDropped ] = useState( [] );
	const errorId = useId();

	// The edit screen says whether this user may fill this post type with AI (AI on, post type allowed, provider
	// connected, administrator); without that word the panel stays hidden.
	if ( true !== window.nfAdmin?.aiFill ) {
		return null;
	}

	const send = async () => {
		if ( busy || ! fillTextOk( text ) ) {
			return;
		}
		setBusy( true );
		setError( null );
		setNotice( '' );
		setDropped( [] );
		try {
			const result = await apiFetch( {
				path: `${ base }/ai-fill`,
				method: 'POST',
				data: { text: text.trim() },
			} );
			const count = Object.keys( result?.values ?? {} ).length;
			const message = count
				? sprintf(
						/* translators: %d: number of fields filled. */
						_n(
							'%d field was filled. Check it, then save the post.',
							'%d fields were filled. Check them, then save the post.',
							count,
							'normalized-fields'
						),
						count
					)
				: __(
						'No field could be filled from this text.',
						'normalized-fields'
					);
			setNotice( message );
			setDropped(
				Array.isArray( result?.dropped ) ? result.dropped : []
			);
			speak( message, 'polite' );
			onResult( result );
		} catch ( err ) {
			setError( describeError( err ) );
		}
		setBusy( false );
	};

	let errorText = '';
	if ( error ) {
		if ( 'nf_ai_off' === error.code ) {
			errorText = __(
				'AI features are off. An administrator can turn them on in the plugin settings.',
				'normalized-fields'
			);
		} else if ( 'nf_ai_unavailable' === error.code ) {
			errorText = __(
				'No AI provider is connected. Connect one under Settings, Connectors in WordPress.',
				'normalized-fields'
			);
		} else {
			errorText =
				error.message ||
				__(
					'The AI could not fill the fields. Try again.',
					'normalized-fields'
				);
		}
	}

	return (
		<details className="nf-ai-fill">
			<summary>
				{ __( 'Fill fields with AI', 'normalized-fields' ) }
			</summary>
			<div className="nf-ai__form">
				<TextareaControl
					__nextHasNoMarginBottom
					label={ __( 'Text to read', 'normalized-fields' ) }
					help={ __(
						'Paste text such as an announcement or a datasheet. The AI fills this form from it; nothing is saved until you save the post.',
						'normalized-fields'
					) }
					value={ text }
					rows={ 5 }
					maxLength={ MAX_FILL_TEXT }
					onChange={ setText }
					aria-describedby={ error ? errorId : undefined }
				/>
				<div className="nf-ai__actions">
					<Button
						type="button"
						variant="secondary"
						onClick={ send }
						disabled={ busy || ! fillTextOk( text ) }
						accessibleWhenDisabled
					>
						{ busy ? <Spinner /> : null }
						{ busy
							? __( 'Working…', 'normalized-fields' )
							: __( 'Fill the fields', 'normalized-fields' ) }
					</Button>
				</div>
			</div>
			{ errorText && (
				<Notice
					status="error"
					isDismissible={ false }
					className="nf-ai-fill__notice"
				>
					<span id={ errorId }>{ errorText }</span>
				</Notice>
			) }
			{ notice && <p className="nf-ai__note">{ notice }</p> }
			{ dropped.length > 0 && (
				<Notice status="warning" isDismissible={ false }>
					{ sprintf(
						/* translators: %s: comma separated field names. */
						__(
							'These values did not pass the form checks and were left out: %s.',
							'normalized-fields'
						),
						dropped.join( ', ' )
					) }
				</Notice>
			) }
		</details>
	);
}
