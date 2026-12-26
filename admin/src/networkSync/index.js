import { createRoot } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import NetworkSyncScreen from './NetworkSyncScreen';
import '../style.css';

const config = window.nfNetworkSync ?? {};
// The network admin has no REST root of its own: the main site answers.
if ( config.root ) {
	apiFetch.use( apiFetch.createRootURLMiddleware( config.root ) );
}
if ( config.nonce ) {
	apiFetch.use( apiFetch.createNonceMiddleware( config.nonce ) );
}

const mount = document.getElementById( 'nf-network-sync-root' );
if ( mount ) {
	createRoot( mount ).render( <NetworkSyncScreen /> );
}
