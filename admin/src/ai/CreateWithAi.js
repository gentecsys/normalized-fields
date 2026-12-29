import { __ } from '@wordpress/i18n';
import AiPromptForm from './AiPromptForm';
import { setPendingDraft } from './aiHelpers';

/**
 * "Create with AI" card on the collection list. The result opens in the builder as an unsaved new collection.
 *
 * @param {Object}                props        Props.
 * @param {(key: string) => void} props.onOpen Opens a collection in the builder by key.
 * @return {Element} The card.
 */
export default function CreateWithAi( { onOpen } ) {
	return (
		<section
			className="nfields-card nfields-ai"
			aria-labelledby="nfields-ai-create-title"
		>
			<h2 id="nfields-ai-create-title" className="nfields-ai__title">
				{ __( 'Create with AI', 'normalized-fields' ) }
			</h2>
			<AiPromptForm
				label={ __( 'Describe the collection', 'normalized-fields' ) }
				help={ __(
					'For example: an event with sessions, venue, price and a gallery. You see the result in the builder first. Nothing is saved until you save it.',
					'normalized-fields'
				) }
				button={ __( 'Create with AI', 'normalized-fields' ) }
				buildBody={ ( prompt ) => ( { prompt } ) }
				onResult={ ( result ) => {
					setPendingDraft( result );
					onOpen( 'new' );
				} }
			/>
		</section>
	);
}
