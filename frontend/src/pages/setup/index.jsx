import { createRoot } from '@wordpress/element';
import { Setup } from './Setup';
import '../../global.css';
import 'assets/reset.css';
import 'assets/tokens.css';

const container = document.getElementById( 'durabl-setup-root' );

if ( container ) {
	container.classList.add( 'tmRoot' );
	createRoot( container ).render( <Setup /> );
}
