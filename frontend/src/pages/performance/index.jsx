import { Performance } from './Performance';
import { mountShadowApp } from 'lib/mountShadowApp';
import '../../global.css';
import 'assets/reset.css';
import 'assets/tokens.css';

mountShadowApp( <Performance />, {
	rootId: 'durabl-performance-root',
	cssUrl: window.durabl?.performanceCssUrl,
} );
