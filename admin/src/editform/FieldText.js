import { hasTags } from './formHelpers';

/**
 * Instructions or a message of a field. Text with tags is drawn as HTML; the form route has already removed what a
 * post may not hold. Other text is shown as typed.
 *
 * @param {Object} props      Props.
 * @param {string} props.text Text or HTML.
 * @return {?Element} The text, or null when there is none.
 */
export default function FieldText( { text } ) {
	if ( ! text ) {
		return null;
	}
	return hasTags( text ) ? (
		<span dangerouslySetInnerHTML={ { __html: text } } />
	) : (
		<>{ text }</>
	);
}
