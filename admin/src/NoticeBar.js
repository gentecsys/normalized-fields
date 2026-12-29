import { Icon, caution, error, info, published } from '@wordpress/icons';

const ICONS = { info, success: published, warning: caution, error };

/**
 * A full-width message bar under the NF header nav.
 *
 * Every screen-level message to the user uses this bar: why a feature is not
 * available, a state the site is in, a result. Form validation stays next to
 * the form. `id` lets a control point at the message with
 * `aria-describedby`; `action` is an optional `{ label, href }` link.
 *
 * @param {Object}                     props
 * @param {string}                     props.id       Element id.
 * @param {string}                     [props.status] info, success, warning or error.
 * @param {Object}                     props.children Message.
 * @param {{label:string,href:string}} [props.action] Link after the message.
 * @return {Element} The bar.
 */
export default function NoticeBar( { id, status = 'info', children, action } ) {
	return (
		<div
			id={ id }
			className={ `nfields-notice-bar is-${ status }` }
			role={ status === 'error' ? 'alert' : undefined }
		>
			<Icon
				className="nfields-notice-bar__icon"
				icon={ ICONS[ status ] ?? info }
				size={ 20 }
			/>
			<p className="nfields-notice-bar__text">
				{ children }
				{ action && (
					<>
						{ ' ' }
						<a
							className="nfields-notice-bar__action"
							href={ action.href }
						>
							{ action.label }
						</a>
					</>
				) }
			</p>
		</div>
	);
}
