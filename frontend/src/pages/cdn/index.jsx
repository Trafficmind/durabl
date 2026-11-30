import { Cdn } from './Cdn';
import { mountShadowApp } from 'lib/mountShadowApp';
import '../../global.css';
import 'assets/reset.css';
import 'assets/tokens.css';

mountShadowApp( <Cdn />, {
	rootId: 'durabl-cdn-root',
	cssUrl: window.durabl?.cdnCssUrl,
} );
