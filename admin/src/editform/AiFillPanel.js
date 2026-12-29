import { useEffect, useId, useRef, useState } from '@wordpress/element';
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
import {
	MAX_FILL_TEXT,
	fillBody,
	fillSourceOk,
	pickedPdf,
} from './fillHelpers';

/**
 * Fill the form from pasted text. This sits inside the post's own form, so it is a plain div with a button, never a nested form. The route returns values for this form's fields; they are placed in the form and
 * marked, and nothing is saved until the editor saves the post.
 *
 * @param {Object}                   props          Props.
 * @param {string}                   props.base     Route base of the object (`/nfields/v1/admin/objects/post/<id>`).
 * @param {(result: Object) => void} props.onResult Gets the route response.
 * @return {Element} The panel.
 */
export default function AiFillPanel( { base, onResult } ) {
	const [ text, setText ] = useState( '' );
	const [ pdf, setPdf ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );
	const [ notice, setNotice ] = useState( '' );
	const [ dropped, setDropped ] = useState( [] );
	const errorId = useId();
	// Picking or removing a PDF swaps one button for the other; focus follows to the button that is now shown, so
	// a keyboard user is not left on the page body.
	const pickRef = useRef( null );
	const removeRef = useRef( null );
	const moveFocus = useRef( false );
	// One media frame for the panel, opened again on each pick, so the page never holds two copies of the dialog.
	const frameRef = useRef( null );
	useEffect( () => {
		if ( ! moveFocus.current ) {
			return;
		}
		moveFocus.current = false;
		( pdf ? removeRef : pickRef ).current?.focus();
	}, [ pdf ] );

	// The edit screen says whether this user may fill this post type with AI (AI on, post type allowed, provider
	// connected, administrator); without that word the panel stays hidden.
	if ( true !== window.nfieldsAdmin?.aiFill ) {
		return null;
	}

	const pick = () => {
		const media = window.wp?.media;
		if ( ! media ) {
			return;
		}
		if ( frameRef.current ) {
			frameRef.current.open();
			return;
		}
		const frame = media( {
			title: __( 'Select a PDF', 'normalized-fields' ),
			multiple: false,
			library: { type: 'application/pdf' },
		} );
		frameRef.current = frame;
		frame.on( 'select', () => {
			const chosen = pickedPdf(
				frame.state().get( 'selection' ).first()?.toJSON()
			);
			if ( ! chosen ) {
				speak(
					__(
						'Only a PDF can be used. Nothing was chosen.',
						'normalized-fields'
					),
					'assertive'
				);
				return;
			}
			moveFocus.current = true;
			setPdf( chosen );
			speak(
				sprintf(
					/* translators: %s: file name. */
					__( 'PDF chosen: %s', 'normalized-fields' ),
					chosen.name
				),
				'polite'
			);
		} );
		frame.open();
	};

	const send = async () => {
		if ( busy || ! fillSourceOk( text, pdf?.id ) ) {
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
				data: fillBody( text, pdf?.id ),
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
						'No field could be filled from this source.',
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
		if ( 'nfields_ai_off' === error.code ) {
			errorText = __(
				'AI features are off. An administrator can turn them on in the plugin settings.',
				'normalized-fields'
			);
		} else if ( 'nfields_ai_unavailable' === error.code ) {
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
		<details className="nfields-ai-fill">
			<summary>
				{ __( 'Fill fields with AI', 'normalized-fields' ) }
			</summary>
			<div className="nfields-ai__form">
				<TextareaControl
					__nextHasNoMarginBottom
					label={ __( 'Text to read', 'normalized-fields' ) }
					help={ __(
						'Paste text such as an announcement, or pick a PDF. The AI fills this form from it; nothing is saved until you save the post.',
						'normalized-fields'
					) }
					value={ text }
					rows={ 5 }
					maxLength={ MAX_FILL_TEXT }
					onChange={ setText }
					aria-describedby={ error ? errorId : undefined }
					disabled={ !! pdf }
				/>
				<div className="nfields-ai__actions">
					{ pdf ? (
						<>
							<span className="nfields-ai-fill__file">
								{ sprintf(
									/* translators: %s: PDF file name. */
									__( 'PDF: %s', 'normalized-fields' ),
									pdf.name
								) }
							</span>
							<Button
								type="button"
								variant="tertiary"
								ref={ removeRef }
								onClick={ () => {
									moveFocus.current = true;
									setPdf( null );
									speak(
										__(
											'PDF removed',
											'normalized-fields'
										),
										'polite'
									);
								} }
							>
								{ __( 'Remove the PDF', 'normalized-fields' ) }
							</Button>
						</>
					) : (
						<Button
							type="button"
							variant="tertiary"
							ref={ pickRef }
							onClick={ pick }
							disabled={ ! window.wp?.media }
							accessibleWhenDisabled
						>
							{ __( 'Pick a PDF', 'normalized-fields' ) }
						</Button>
					) }
					<Button
						type="button"
						variant="secondary"
						onClick={ send }
						disabled={ busy || ! fillSourceOk( text, pdf?.id ) }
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
					className="nfields-ai-fill__notice"
				>
					<span id={ errorId }>{ errorText }</span>
				</Notice>
			) }
			{ notice && <p className="nfields-ai__note">{ notice }</p> }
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
