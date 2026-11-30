import { Caching } from './Caching';
import { mountShadowApp } from 'lib/mountShadowApp';
import '../../global.css';
import 'assets/reset.css';
import 'assets/tokens.css';

mountShadowApp( <Caching />, {
	rootId: 'durabl-caching-root',
	cssUrl: window.durabl?.cachingCssUrl,
} );
