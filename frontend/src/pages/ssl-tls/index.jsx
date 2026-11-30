import { SslTls } from './SslTls';
import { mountShadowApp } from 'lib/mountShadowApp';
import '../../global.css';
import 'assets/reset.css';
import 'assets/tokens.css';

mountShadowApp( <SslTls />, {
	rootId: 'durabl-ssl-tls-root',
	cssUrl: window.durabl?.sslTlsCssUrl,
} );
