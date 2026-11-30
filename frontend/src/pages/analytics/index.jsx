import { Analytics } from './Analytics';
import { mountShadowApp } from 'lib/mountShadowApp';
import '../../global.css';
import 'assets/reset.css';
import 'assets/tokens.css';

mountShadowApp( <Analytics />, {
	rootId: 'durabl-analytics-root',
	cssUrl: window.durabl?.analyticsCssUrl,
} );
