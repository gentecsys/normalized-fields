import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import AiPromptForm from './AiPromptForm';
import { changeGroups } from './aiHelpers';

const KIND = {
	added: __( 'Added', 'normalized-fields' ),
	changed: __( 'Changed', 'normalized-fields' ),
	removed: __( 'Removed', 'normalized-fields' ),
};

/**
 * Follow-up prompts in the builder. A result replaces the draft only, never the saved collection.
 *
 * @param {Object}                   props          Props.
 * @param {() => Object}             props.getDraft Returns the collection as it is on screen, in the shape the route accepts.
 * @param {(result: Object) => void} props.onResult Gets the route response; the builder applies `collection`.
 * @param {(text: string) => void}   props.speak    Announces text to screen readers.
 * @return {Element} The card.
 */
export default function RefineWithAi( { getDraft, onResult, speak } ) {
	const [ changes, setChanges ] = useState( [] );
	const [ warnings, setWarnings ] = useState( [] );

	return (
		<section
			className="nfields-card nfields-ai"
			aria-labelledby="nfields-ai-refine-title"
		>
			<h2 id="nfields-ai-refine-title" className="nfields-ai__title">
				{ __( 'Refine with AI', 'normalized-fields' ) }
			</h2>
			<AiPromptForm
				label={ __( 'What should change?', 'normalized-fields' ) }
				help={ __(
					'For example: make price required, or add a speaker Series. The builder shows the result as unsaved changes.',
					'normalized-fields'
				) }
				button={ __( 'Apply to the draft', 'normalized-fields' ) }
				buildBody={ ( prompt ) => ( { prompt, current: getDraft() } ) }
				onResult={ ( result ) => {
					const groups = changeGroups( result.changes );
					setChanges( groups );
					setWarnings(
						Array.isArray( result.warnings ) ? result.warnings : []
					);
					onResult( result );
					speak(
						groups.length
							? __(
									'The draft was changed. Review the changes, then save.',
									'normalized-fields'
								)
							: __(
									'The AI made no change to the fields.',
									'normalized-fields'
								)
					);
				} }
			/>
			{ changes.length > 0 && (
				<div className="nfields-ai__changes">
					<h3 className="nfields-ai__subtitle">
						{ __( 'Changes in the draft', 'normalized-fields' ) }
					</h3>
					<ul>
						{ changes.map( ( group ) => (
							<li key={ group.kind }>
								{ sprintf(
									/* translators: 1: Added, Changed or Removed, 2: field paths. */
									__( '%1$s: %2$s', 'normalized-fields' ),
									KIND[ group.kind ],
									group.paths.join( ', ' )
								) }
							</li>
						) ) }
					</ul>
				</div>
			) }
			{ warnings.length > 0 && (
				<ul className="nfields-ai__warnings">
					{ warnings.map( ( warning, i ) => (
						<li key={ i }>
							{ typeof warning === 'string'
								? warning
								: JSON.stringify( warning ) }
						</li>
					) ) }
				</ul>
			) }
		</section>
	);
}
