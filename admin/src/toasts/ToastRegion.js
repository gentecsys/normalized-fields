import { useEffect, useRef, useState } from '@wordpress/element';
import { useDispatch, useSelect } from '@wordpress/data';
import { __ } from '@wordpress/i18n';
import { Icon, caution, close, info, published } from '@wordpress/icons';
import { STORE } from './store';
import { dismissDelay } from './toastHelpers';

const ICONS = { success: published, info, error: caution };

function Toast( { toast, onClose } ) {
	const [ paused, setPaused ] = useState( false );
	const delay = dismissDelay( toast.kind );
	const left = useRef( delay );
	const started = useRef( 0 );

	useEffect( () => {
		if ( ! delay || paused ) {
			return undefined;
		}
		started.current = Date.now();
		const timer = setTimeout( onClose, left.current );
		return () => {
			clearTimeout( timer );
			left.current = Math.max(
				500,
				left.current - ( Date.now() - started.current )
			);
		};
	}, [ delay, paused, onClose ] );

	return (
		<li
			className={ `nfields-toast is-${ toast.kind }` }
			onMouseEnter={ () => setPaused( true ) }
			onMouseLeave={ () => setPaused( false ) }
			onFocus={ () => setPaused( true ) }
			onBlur={ () => setPaused( false ) }
		>
			<Icon
				className="nfields-toast__icon"
				icon={ ICONS[ toast.kind ] }
				size={ 22 }
			/>
			<p className="nfields-toast__text">{ toast.text }</p>
			<button
				type="button"
				className="nfields-toast__close"
				onClick={ onClose }
				aria-label={ __( 'Dismiss notification', 'normalized-fields' ) }
			>
				<Icon icon={ close } size={ 18 } />
			</button>
		</li>
	);
}

/**
 * The top-right toast stack. Announcements go through `@wordpress/a11y`
 * (see `notify()`), so the list itself carries no live region.
 *
 * @return {Element|null} The stack, or nothing when empty.
 */
export default function ToastRegion() {
	const toasts = useSelect( ( select ) => select( STORE ).getToasts(), [] );
	const { remove } = useDispatch( STORE );
	if ( toasts.length === 0 ) {
		return null;
	}
	return (
		<ul
			className="nfields-toasts"
			aria-label={ __( 'Notifications', 'normalized-fields' ) }
		>
			{ toasts.map( ( toast ) => (
				<Toast
					key={ toast.id }
					toast={ toast }
					onClose={ () => remove( toast.id ) }
				/>
			) ) }
		</ul>
	);
}
