import { Dns } from './Dns';
import { mountShadowApp } from 'lib/mountShadowApp';
import '../../global.css';
import 'assets/reset.css';
import 'assets/tokens.css';

mountShadowApp( <Dns />, {
	rootId: 'durabl-dns-root',
	cssUrl: window.durabl?.dnsCssUrl,
} );
