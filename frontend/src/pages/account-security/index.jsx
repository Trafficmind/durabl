import { AccountSecurity } from './AccountSecurity';
import { mountAccountApp } from 'lib/mountAccountApp';
import '../../global.css';
import 'assets/reset.css';
import 'assets/tokens.css';
// After global.css: the host page's type and text colour, not the admin's.
import './host.css';

mountAccountApp( ( section ) => <AccountSecurity section={ section } />, {
	cssUrl: window.durabl?.accountSecurityCssUrl,
} );
