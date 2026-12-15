import { createRoot } from '@wordpress/element';
import EditForm from './editform/EditForm';
import './editform/edit-form.css';

const mount = document.getElementById( 'nf-edit-form-root' );
if ( mount ) {
	const { type, id } = mount.dataset;
	createRoot( mount ).render(
		<EditForm type={ type } id={ Number( id ) } />
	);
}
