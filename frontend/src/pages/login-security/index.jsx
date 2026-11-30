import { LoginSecurity } from './LoginSecurity';
import { mountShadowApp } from 'lib/mountShadowApp';
import '../../global.css';
import 'assets/reset.css';
import 'assets/tokens.css';

mountShadowApp( <LoginSecurity />, {
	rootId: 'durabl-login-security-root',
	cssUrl: window.durabl?.loginSecurityCssUrl,
} );
